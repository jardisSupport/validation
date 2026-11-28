<?php

declare(strict_types=1);

namespace JardisSupport\Validation;

use JardisSupport\Contract\Data\Absent;
use JardisSupport\Contract\Validation\MissingValueValidatorInterface;
use JardisSupport\Contract\Validation\ValidatorInterface;
use JardisSupport\Contract\Validation\ValueValidatorInterface;
use JardisSupport\Contract\Validation\ValidationResult;
use JardisSupport\Validation\Internal\FieldBuilder;
use ReflectionObject;
use ReflectionException;

/**
 * Composite validator with fluent API and singleton validator instances.
 * Decouples validators from field names and ensures optimal performance.
 */
final class CompositeFieldValidator implements ValidatorInterface
{
    public const VALIDATE_NORMAL = 'normal';
    public const VALIDATE_BREAK = 'break';
    /** Validators applied to every element of a list field, errors keyed `{field}[{index}]`. */
    public const VALIDATE_EACH = 'each';

    /**
     * @var array<string, array<string, array<array{
     *     class: class-string<ValueValidatorInterface>,
     *     options: array<mixed>
     * }>>>
     */
    private array $fieldValidators = [
        self::VALIDATE_NORMAL => [],
        self::VALIDATE_BREAK => [],
        self::VALIDATE_EACH => [],
    ];

    /**
     * @var array<class-string<ValueValidatorInterface>, ValueValidatorInterface>
     */
    private array $validatorInstances = [];

    /**
     * @var array<string>
     */
    private array $excludeFields = [];

    private string $identityField = 'id';

    private ?FieldBuilder $currentBuilder = null;

    /**
     * Starts configuring validators for a field.
     *
     * @param string $fieldName
     * @return FieldBuilder
     */
    public function field(string $fieldName): FieldBuilder
    {
        // Finalize previous builder if exists
        if ($this->currentBuilder !== null) {
            $this->currentBuilder->end();
        }

        $this->currentBuilder = new FieldBuilder($fieldName, $this);
        return $this->currentBuilder;
    }

    /**
     * Internal method called by FieldBuilder to register validators.
     *
     * @internal
     * @param string $fieldName
     * @param class-string<ValueValidatorInterface> $validatorClass
     * @param array<mixed> $options
     * @param string $validateType
     * @return void
     */
    public function registerFieldValidator(
        string $fieldName,
        string $validatorClass,
        array $options = [],
        string $validateType = self::VALIDATE_NORMAL
    ): void {
        $types = [self::VALIDATE_NORMAL, self::VALIDATE_BREAK, self::VALIDATE_EACH];
        if (!in_array($validateType, $types, strict: true)) {
            throw new \InvalidArgumentException("Invalid validation type: {$validateType}");
        }

        $this->fieldValidators[$validateType][$fieldName][] = [
            'class' => $validatorClass,
            'options' => $options,
        ];
    }

    /**
     * Excludes specific fields from validation (useful for partial updates).
     *
     * @param array<string> $fields
     * @return self
     */
    public function excludeFields(array $fields): self
    {
        $this->excludeFields = array_unique([...$this->excludeFields, ...$fields]);
        return $this;
    }

    /**
     * Sets the identity field name used to distinguish create (null) from update (set).
     * Defaults to 'id'.
     *
     * @param string $fieldName
     * @return self
     */
    public function withIdentityField(string $fieldName): self
    {
        $this->identityField = $fieldName;
        return $this;
    }

    /**
     * Validates the given object.
     *
     * @param object $data
     * @return ValidationResult
     */
    public function validate(object $data): ValidationResult
    {
        return $this->run($data, $this->rules());
    }

    /**
     * Validates only the listed fields of the given object (since 1.9).
     *
     * Normal, break and element rules run for listed fields only: a break rule of a
     * field not listed stops nothing, an element rule of a field not listed reports
     * nothing. A listed field without a registered rule yields no finding. `[]` checks
     * no field. `excludeFields()` and `Absent` skipping apply as in `validate()`.
     *
     * @param object $data
     * @param array<string> $fields property names to check
     * @return ValidationResult
     */
    public function validateFields(object $data, array $fields): ValidationResult
    {
        $selected = array_flip($fields);
        $rules = [];
        foreach ($this->rules() as $validateType => $fieldRules) {
            $rules[$validateType] = array_intersect_key($fieldRules, $selected);
        }

        return $this->run($data, $rules);
    }

    /**
     * Finalizes a still open builder and returns all registered rules by validate type.
     *
     * @return array<string, array<string, array<array{
     *     class: class-string<ValueValidatorInterface>,
     *     options: array<mixed>
     * }>>>
     */
    private function rules(): array
    {
        if ($this->currentBuilder !== null) {
            $this->currentBuilder->end();
            $this->currentBuilder = null;
        }

        return $this->fieldValidators;
    }

    /**
     * Runs the given rules against the object: break rules first, then normal, then element rules.
     *
     * @param object $data
     * @param array<string, array<string, array<array{
     *     class: class-string<ValueValidatorInterface>,
     *     options: array<mixed>
     * }>>> $rules
     * @return ValidationResult
     */
    private function run(object $data, array $rules): ValidationResult
    {
        $errors = [];
        $kinds = [];

        // Check break validators first
        if ($this->shouldBreak($data, $rules[self::VALIDATE_BREAK])) {
            return new ValidationResult($errors, $kinds);
        }

        // Execute normal validators
        foreach ($rules[self::VALIDATE_NORMAL] as $fieldName => $validatorConfigs) {
            // Skip excluded fields
            if ($this->shouldSkipField($data, $fieldName)) {
                continue;
            }

            $value = $this->extractFieldValue($data, $fieldName);

            // Update contract: a field the caller did not deliver is not checked
            if ($value === Absent::Value) {
                continue;
            }

            foreach ($validatorConfigs as $config) {
                $validator = $this->getValidatorInstance($config['class']);
                $error = $validator->validateValue($value, $config['options']);

                if ($error !== null) {
                    $errors[$fieldName][] = $error;
                    $kinds[$fieldName][] = $this->kindOf($validator);
                }
            }
        }

        // Execute element validators: every element of a list field, keyed "{field}[{index}]"
        foreach ($rules[self::VALIDATE_EACH] as $fieldName => $validatorConfigs) {
            if ($this->shouldSkipField($data, $fieldName)) {
                continue;
            }

            $list = $this->extractFieldValue($data, $fieldName);
            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $index => $element) {
                if ($element === Absent::Value) {
                    continue;
                }

                $key = $fieldName . '[' . $index . ']';
                foreach ($validatorConfigs as $config) {
                    $validator = $this->getValidatorInstance($config['class']);
                    $error = $validator->validateValue($element, $config['options']);

                    if ($error !== null) {
                        $errors[$key][] = $error;
                        $kinds[$key][] = $this->kindOf($validator);
                    }
                }
            }
        }

        return new ValidationResult($errors, $kinds);
    }

    /**
     * Kind of a finding: missing for presence validators, invalid otherwise.
     */
    private function kindOf(ValueValidatorInterface $validator): string
    {
        return $validator instanceof MissingValueValidatorInterface
            ? ValidationResult::KIND_MISSING
            : ValidationResult::KIND_INVALID;
    }

    /**
     * Checks if any break validator fails.
     *
     * @param object $data
     * @param array<string, array<array{
     *     class: class-string<ValueValidatorInterface>,
     *     options: array<mixed>
     * }>> $breakRules
     * @return bool
     */
    private function shouldBreak(object $data, array $breakRules): bool
    {
        foreach ($breakRules as $fieldName => $validatorConfigs) {
            if ($this->shouldSkipField($data, $fieldName)) {
                continue;
            }

            $value = $this->extractFieldValue($data, $fieldName);

            if ($value === Absent::Value) {
                continue;
            }

            foreach ($validatorConfigs as $config) {
                $validator = $this->getValidatorInstance($config['class']);
                if ($validator->validateValue($value, $config['options']) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Determines if a field should be skipped during validation.
     *
     * @param object $data
     * @param string $fieldName
     * @return bool
     */
    private function shouldSkipField(object $data, string $fieldName): bool
    {
        if (in_array($fieldName, $this->excludeFields, strict: true)) {
            $identity = $this->extractFieldValue($data, $this->identityField);
            // An identity the caller did not deliver counts as not given (create)
            return $identity === null || $identity === Absent::Value;
        }

        return false;
    }

    /**
     * Extracts a field value from an object using getter methods or public properties.
     *
     * Resolution order:
     *  1. get{Field}() — PSR standard (getEmail, getId)
     *  2. is{Field}()  — boolean getter (isActive, isPublished)
     *  3. has{Field}() — boolean existence getter (hasPermission)
     *  4. {Field}()    — ucfirst convention (Email, Id)
     *  5. Reflection   — direct property access (fallback)
     *
     * @param object $data
     * @param string $fieldName
     * @return mixed
     */
    private function extractFieldValue(object $data, string $fieldName): mixed
    {
        $ucField = ucfirst($fieldName);

        // 1. PSR getter: getEmail(), getId()
        $getter = 'get' . $ucField;
        if (method_exists($data, $getter)) {
            return $data->$getter();
        }

        // 2. Boolean getter: isActive(), isPublished()
        $isGetter = 'is' . $ucField;
        if (method_exists($data, $isGetter)) {
            return $data->$isGetter();
        }

        // 3. Boolean existence getter: hasPermission(), hasRole()
        $hasGetter = 'has' . $ucField;
        if (method_exists($data, $hasGetter)) {
            return $data->$hasGetter();
        }

        // 4. ucfirst convention: Email(), Id()
        if (method_exists($data, $ucField)) {
            return $data->$ucField();
        }

        // 5. Direct property access via reflection
        try {
            $reflection = new ReflectionObject($data);
            if ($reflection->hasProperty($fieldName)) {
                $property = $reflection->getProperty($fieldName);
                $property->setAccessible(true);
                return $property->getValue($data);
            }
        } catch (ReflectionException) {
            // Property not found
        }

        return null;
    }

    /**
     * Gets or creates a singleton instance of a validator.
     *
     * @param class-string<ValueValidatorInterface> $validatorClass
     * @return ValueValidatorInterface
     */
    private function getValidatorInstance(string $validatorClass): ValueValidatorInterface
    {
        if (!isset($this->validatorInstances[$validatorClass])) {
            $this->validatorInstances[$validatorClass] = new $validatorClass();
        }

        return $this->validatorInstances[$validatorClass];
    }
}
