<?php

declare(strict_types=1);

namespace JardisSupport\Validation;

use JardisSupport\Contract\Data\Absent;
use JardisSupport\Validation\Internal\ValidationContext;
use JardisSupport\Contract\Validation\ValidationResult;
use JardisSupport\Contract\Validation\ValidatorInterface;
use ReflectionObject;
use ReflectionProperty;

/**
 * Orchestrates recursive validation of object graphs.
 * Automatically detects and validates nested objects and arrays.
 *
 * With `$indexedLists = true` (opt-in) every object found inside a list is keyed
 * `{shortName}[{index}]` in both the error tree and the kinds tree (nested lists
 * append further `[{index}]` segments). Siblings stay separate instead of being
 * merged. Default (`false`) keeps the historic merged `{shortName}` keys.
 *
 * With `$fieldPaths = true` (opt-in) every nested level is keyed by the name of
 * the property that holds it instead of the short class name, and every list
 * element by `{property}[{index}]` (nested lists append further `[{index}]`
 * segments), at any depth: `items[1].parts[0].name`. Two properties of the same
 * class therefore stay separate. The root object keeps its `lcfirst` short name
 * (strip it via `ValidationResult::toFields($root)`). Field path mode implies
 * indexed lists; `$indexedLists` has no additional effect then.
 *
 * With `$selection` (opt-in, since 1.9) the caller decides per reached object
 * which of its fields are checked. The closure `fn(object $object): ?array` is
 * asked once for every reached object with a registered validator and answers:
 *  - `null`  — all registered fields of this object (as without selection),
 *  - a list of property names — only these fields,
 *  - `[]`    — no field of this object.
 * Whatever the answer, the run still descends into child objects and lists and
 * asks the selection again there; paths, `Absent` skipping and the visit guard
 * stay as they are. A `CompositeFieldValidator` checks the listed fields only
 * (break and element rules of fields not listed do not run). Any other
 * registered validator cannot check single fields: it is skipped on `[]` and
 * called whole on any non-empty list. Without selection (`null`, the default)
 * the result is the same as without this parameter.
 */
final class ObjectValidator implements ValidatorInterface
{
    public function __construct(
        private readonly ValidatorRegistry $registry,
        private readonly ?ValidationContext $context = null,
        private readonly bool $indexedLists = false,
        private readonly bool $fieldPaths = false,
        /** @var (\Closure(object): ?list<string>)|null */
        private readonly ?\Closure $selection = null
    ) {
    }

    /**
     * Validates an object and its entire object graph.
     *
     * @param object $object
     * @return ValidationResult
     */
    public function validate(object $object): ValidationResult
    {
        $context = $this->context ?? new ValidationContext();
        [$errors, $kinds] = $this->validateRecursive($object, $context, $this->getShortClassName($object));

        return new ValidationResult($this->filterEmptyErrors($errors), $this->filterEmptyErrors($kinds));
    }

    /**
     * Recursively validates an object and its nested objects.
     *
     * @param object $object
     * @param ValidationContext $context
     * @param string $segment key of this object in the trees, e.g. "item", "item[1]" or "items[1]"
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [errors tree, kinds tree]
     */
    private function validateRecursive(object $object, ValidationContext $context, string $segment): array
    {
        // Prevent circular references
        if ($context->hasVisited($object)) {
            return [[], []];
        }

        $context->markVisited($object);
        $context->enterLevel();

        try {
            $errors = [];
            $kinds = [];

            // Execute registered validator for this object type
            if ($validator = $this->registry->getValidator($object)) {
                $result = $this->runValidator($validator, $object);
                $errors = $result->getErrors();
                $kinds = $result->getKinds();
            }

            // Traverse nested objects
            [$nestedErrors, $nestedKinds] = $this->traverseProperties($object, $context);
            $errors = $this->mergeErrors($errors, $nestedErrors);
            $kinds = $this->mergeErrors($kinds, $nestedKinds);

            return [[$segment => $errors], [$segment => $kinds]];
        } finally {
            $context->exitLevel();
        }
    }

    /**
     * Runs the registered validator of one object, narrowed to the caller's selection.
     *
     * @param ValidatorInterface $validator
     * @param object $object
     * @return ValidationResult
     */
    private function runValidator(ValidatorInterface $validator, object $object): ValidationResult
    {
        if ($this->selection === null) {
            return $validator->validate($object);
        }

        $fields = $this->selectFields($this->selection, $object);

        if ($fields === null) {
            return $validator->validate($object);
        }

        if ($validator instanceof CompositeFieldValidator) {
            return $validator->validateFields($object, $fields);
        }

        // A validator that cannot check single fields: nothing selected skips it, anything else runs it whole
        return $fields === [] ? new ValidationResult() : $validator->validate($object);
    }

    /**
     * Asks the selection for the fields of one object (the return type rejects any other answer).
     *
     * @param \Closure(object): ?list<string> $selection
     * @param object $object
     * @return list<string>|null
     */
    private function selectFields(\Closure $selection, object $object): ?array
    {
        return $selection($object);
    }

    /**
     * Traverses object properties to find nested objects and arrays.
     *
     * @param object $object
     * @param ValidationContext $context
     * @return array{0: array<int|string, mixed>, 1: array<int|string, mixed>} [errors tree, kinds tree]
     */
    private function traverseProperties(object $object, ValidationContext $context): array
    {
        $errors = [];
        $kinds = [];
        $reflection = new ReflectionObject($object);
        $properties = $reflection->getProperties(
            ReflectionProperty::IS_PROTECTED | ReflectionProperty::IS_PUBLIC
        );

        foreach ($properties as $property) {
            $property->setAccessible(true);
            $value = $property->getValue($object);

            $name = $property->getName();

            if ($value === Absent::Value) {
                // Not delivered: a state of the payload, not a child object (an enum case is an object)
                continue;
            }

            if (is_object($value)) {
                [$nestedErrors, $nestedKinds] = $this->validateRecursive(
                    $value,
                    $context,
                    $this->fieldPaths ? $name : $this->getShortClassName($value)
                );
                $errors = $this->mergeErrors($errors, $nestedErrors);
                $kinds = $this->mergeErrors($kinds, $nestedKinds);
            } elseif (is_array($value)) {
                [$arrayErrors, $arrayKinds] = $this->validateArray($value, $context, $name, '');
                $errors = $this->mergeErrors($errors, $arrayErrors);
                $kinds = $this->mergeErrors($kinds, $arrayKinds);
            }
        }

        return [$errors, $kinds];
    }

    /**
     * Validates an array of values, recursing into nested objects.
     *
     * @param array<mixed> $values
     * @param ValidationContext $context
     * @param string $propertyName name of the property holding the (outermost) list
     * @param string $indexSuffix index path of the enclosing list(s), e.g. "[1]" ('' for the property's list itself)
     * @return array{0: array<int|string, mixed>, 1: array<int|string, mixed>} [errors tree, kinds tree]
     */
    private function validateArray(
        array $values,
        ValidationContext $context,
        string $propertyName,
        string $indexSuffix
    ): array {
        $errors = [];
        $kinds = [];

        foreach ($values as $key => $value) {
            $elementSuffix = $this->indexedLists || $this->fieldPaths ? $indexSuffix . '[' . $key . ']' : '';

            if ($value === Absent::Value) {
                continue;
            }

            if (is_object($value)) {
                $segment = ($this->fieldPaths ? $propertyName : $this->getShortClassName($value)) . $elementSuffix;
                [$nestedErrors, $nestedKinds] = $this->validateRecursive($value, $context, $segment);
                $errors = $this->mergeErrors($errors, $nestedErrors);
                $kinds = $this->mergeErrors($kinds, $nestedKinds);
            } elseif (is_array($value)) {
                [$arrayErrors, $arrayKinds] = $this->validateArray($value, $context, $propertyName, $elementSuffix);
                $errors = $this->mergeErrors($errors, $arrayErrors);
                $kinds = $this->mergeErrors($kinds, $arrayKinds);
            }
        }

        return [$errors, $kinds];
    }

    /**
     * Merges error arrays without losing entries on string key collisions.
     *
     * array_merge() lets the second value win for identical string keys — a
     * field name colliding with the lcfirst short class name of a nested
     * object would silently overwrite the field error. Colliding arrays are
     * merged recursively, colliding scalars are collected side by side.
     *
     * @param array<int|string, mixed> $base
     * @param array<int|string, mixed> $additional
     * @return array<int|string, mixed>
     */
    private function mergeErrors(array $base, array $additional): array
    {
        foreach ($additional as $key => $value) {
            if (is_int($key)) {
                $base[] = $value;
                continue;
            }

            if (!array_key_exists($key, $base)) {
                $base[$key] = $value;
                continue;
            }

            $existing = is_array($base[$key]) ? $base[$key] : [$base[$key]];
            $incoming = is_array($value) ? $value : [$value];
            $base[$key] = $this->mergeErrors($existing, $incoming);
        }

        return $base;
    }

    /**
     * Extracts the short class name (without namespace).
     *
     * @param object $object
     * @return string
     */
    private function getShortClassName(object $object): string
    {
        $className = get_class($object);
        $pos = strrpos($className, '\\');
        $shortName = $pos !== false ? substr($className, $pos + 1) : $className;

        return lcfirst($shortName);
    }

    /**
     * Recursively filters out empty error arrays.
     *
     * Emptiness is decided AFTER the recursion: a node whose children all
     * collapse to nothing is itself empty (a valid graph yields no entries at any depth).
     *
     * @param array<string, mixed> $errors
     * @return array<string, mixed>
     */
    private function filterEmptyErrors(array $errors): array
    {
        $filtered = [];

        foreach ($errors as $key => $value) {
            if (is_array($value)) {
                $value = $this->filterEmptyErrors($value);
                if ($value !== []) {
                    $filtered[$key] = $value;
                }
            } else {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }
}
