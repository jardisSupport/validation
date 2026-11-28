<?php

declare(strict_types=1);

namespace JardisSupport\Validation\Tests\Unit;

use JardisSupport\Contract\Data\Absent;
use JardisSupport\Contract\Validation\ValidationResult;
use JardisSupport\Contract\Validation\ValidatorInterface;
use JardisSupport\Validation\CompositeFieldValidator;
use JardisSupport\Validation\ObjectValidator;
use JardisSupport\Validation\Tests\Support\Draft;
use JardisSupport\Validation\Validator\Email;
use JardisSupport\Validation\Validator\Length;
use JardisSupport\Validation\Validator\NotBlank;
use JardisSupport\Validation\Validator\Uuid;
use JardisSupport\Validation\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Field selection: the caller answers per reached object with null (all fields),
 * a list of property names (only these) or [] (no field); the run always descends.
 *
 * Model: root draft → child (single) → child (single grandchild), root parts = list of three.
 */
final class ObjectValidatorSelectionTest extends TestCase
{
    private function draftValidator(): CompositeFieldValidator
    {
        $validator = new CompositeFieldValidator();
        $validator->field('name')->validates(NotBlank::class);
        $validator->field('email')->validates(Email::class);
        $validator->field('tags')->each(Length::class, Length::min(2));

        return $validator;
    }

    private function registry(?ValidatorInterface $validator = null): ValidatorRegistry
    {
        return (new ValidatorRegistry())->register(Draft::class, $validator ?? $this->draftValidator());
    }

    private function validator(?\Closure $selection, ?ValidatorInterface $draftValidator = null): ObjectValidator
    {
        return new ObjectValidator($this->registry($draftValidator), fieldPaths: true, selection: $selection);
    }

    /**
     * @param array<int, Draft> $parts
     */
    private function invalidDraft(mixed $child = null, array $parts = []): Draft
    {
        return new Draft(name: null, email: 'not-an-email', child: $child, tags: ['x'], parts: $parts);
    }

    /**
     * @return array{root: Draft, child: Draft, grandchild: Draft, parts: array<int, Draft>}
     */
    private function tree(): array
    {
        $grandchild = $this->invalidDraft();
        $child = $this->invalidDraft(child: $grandchild);
        $parts = [$this->invalidDraft(), $this->invalidDraft(), $this->invalidDraft()];
        $root = $this->invalidDraft(child: $child, parts: $parts);

        return ['root' => $root, 'child' => $child, 'grandchild' => $grandchild, 'parts' => $parts];
    }

    /**
     * @return list<string>
     */
    private function fieldNames(ValidationResult $result): array
    {
        return array_column($result->toFields('draft'), 'field');
    }

    // --- S1: everywhere "all" = the same findings as without selection ---

    public function testSelectionAllEverywhereYieldsSameFindingsAsWithoutSelection(): void
    {
        $tree = $this->tree();
        $without = (new ObjectValidator($this->registry(), fieldPaths: true))->validate($tree['root']);

        $with = $this->validator(static fn(object $object): ?array => null)->validate($tree['root']);

        $this->assertCount(18, $without->toFields('draft'), 'six drafts, three findings each');
        $this->assertSame($without->getErrors(), $with->getErrors());
        $this->assertSame($without->getKinds(), $with->getKinds());
    }

    // --- S2: everywhere [] = no finding despite invalid values ---

    public function testEmptySelectionEverywhereYieldsNoFinding(): void
    {
        $result = $this->validator(static fn(object $object): ?array => [])->validate($this->tree()['root']);

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getErrors());
        $this->assertSame([], $result->getKinds());
    }

    // --- S3: only one root field ---

    public function testOnlySelectedRootFieldIsChecked(): void
    {
        $tree = $this->tree();
        $root = $tree['root'];

        $result = $this->validator(
            static fn(object $object): ?array => $object === $root ? ['email'] : []
        )->validate($root);

        $this->assertSame(['email'], $this->fieldNames($result));
        $this->assertSame([ValidationResult::KIND_INVALID], $result->getKinds()['draft']['email']);
    }

    // --- S4: grandchild finding under the whole path while root and child carry [] ---

    public function testGrandchildFindingKeepsWholePathWhenAncestorsAreNotChecked(): void
    {
        $tree = $this->tree();
        $grandchild = $tree['grandchild'];

        $result = $this->validator(
            static fn(object $object): ?array => $object === $grandchild ? ['name'] : []
        )->validate($tree['root']);

        $this->assertSame(['child.child.name'], $this->fieldNames($result));
    }

    // --- S5: one list element "all", the others [] ---

    public function testOnlyTheSelectedListElementIsCheckedUnderItsIndex(): void
    {
        $tree = $this->tree();
        $third = $tree['parts'][2];

        $result = $this->validator(
            static fn(object $object): ?array => $object === $third ? null : []
        )->validate($tree['root']);

        $this->assertSame(['parts[2].name', 'parts[2].email', 'parts[2].tags[0]'], $this->fieldNames($result));
    }

    // --- S6: a selected field without a registered rule ---

    public function testSelectedFieldWithoutRuleYieldsNoFindingAndNoError(): void
    {
        $result = $this->validator(static fn(object $object): ?array => ['id', 'unknown'])
            ->validate($this->tree()['root']);

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getErrors());
    }

    // --- S7: a not selected break or element rule neither stops nor reports ---

    public function testNotSelectedBreakRuleDoesNotStopTheSelectedField(): void
    {
        $validator = new CompositeFieldValidator();
        $validator->field('id')->breaksOn(Uuid::class);
        $validator->field('name')->validates(NotBlank::class);
        $draft = new Draft(id: 'not-a-uuid', name: null);

        $without = (new ObjectValidator($this->registry($validator), fieldPaths: true))->validate($draft);
        $with = $this->validator(static fn(object $object): ?array => ['name'], $validator)->validate($draft);

        $this->assertSame([], $without->getErrors(), 'without selection the break rule empties the object');
        $this->assertSame(['name'], $this->fieldNames($with));
    }

    public function testSelectedBreakRuleStillStopsTheObject(): void
    {
        $validator = new CompositeFieldValidator();
        $validator->field('id')->breaksOn(Uuid::class);
        $validator->field('name')->validates(NotBlank::class);

        $result = $this->validator(static fn(object $object): ?array => ['id', 'name'], $validator)
            ->validate(new Draft(id: 'not-a-uuid', name: null));

        $this->assertSame([], $result->getErrors());
    }

    public function testNotSelectedElementRuleReportsNothing(): void
    {
        $draft = new Draft(name: null, email: 'not-an-email', tags: ['x', 'y']);

        $result = $this->validator(static fn(object $object): ?array => ['name'])->validate($draft);

        $this->assertSame(['name'], $this->fieldNames($result));
    }

    public function testSelectedElementRuleReportsUnderElementIndex(): void
    {
        $draft = new Draft(name: null, email: 'not-an-email', tags: ['ok', 'y']);

        $result = $this->validator(static fn(object $object): ?array => ['tags'])->validate($draft);

        $this->assertSame(['tags[1]'], $this->fieldNames($result));
    }

    // --- Absent and the visit guard keep working with a selection ---

    public function testAbsentStaysSkippedWithSelection(): void
    {
        $draft = new Draft(name: Absent::Value, email: Absent::Value, child: Absent::Value);

        $result = $this->validator(static fn(object $object): ?array => null)->validate($draft);

        $this->assertSame([], $result->getErrors());
    }

    public function testVisitGuardHoldsOnACycleWithSelection(): void
    {
        $first = $this->invalidDraft();
        $second = $this->invalidDraft(child: $first);
        $first->child = $second;
        $asked = [];

        $result = $this->validator(static function (object $object) use (&$asked): ?array {
            $asked[] = spl_object_id($object);
            return ['name'];
        })->validate($first);

        $this->assertSame(['name', 'child.name'], $this->fieldNames($result));
        $this->assertSame([spl_object_id($first), spl_object_id($second)], $asked, 'each object asked once');
    }

    // --- a registered validator that cannot check single fields ---

    public function testForeignValidatorIsSkippedOnEmptySelectionAndCalledWholeOtherwise(): void
    {
        $whole = new class implements ValidatorInterface {
            public int $calls = 0;

            public function validate(object $data): ValidationResult
            {
                $this->calls++;
                return new ValidationResult(['name' => ['whole']], ['name' => [ValidationResult::KIND_INVALID]]);
            }
        };
        $draft = new Draft(name: 'x');

        $skipped = $this->validator(static fn(object $object): ?array => [], $whole)->validate($draft);
        $called = $this->validator(static fn(object $object): ?array => ['email'], $whole)->validate($draft);

        $this->assertSame([], $skipped->getErrors());
        $this->assertSame(['name'], $this->fieldNames($called));
        $this->assertSame(1, $whole->calls);
    }

    // --- CompositeFieldValidator directly ---

    public function testValidateFieldsChecksOnlyTheListedFields(): void
    {
        $draft = new Draft(name: null, email: 'not-an-email', tags: ['x']);

        $result = $this->draftValidator()->validateFields($draft, ['email']);

        $this->assertSame(['email'], array_keys($result->getErrors()));
    }

    public function testValidateFieldsWithAllFieldsEqualsValidate(): void
    {
        $draft = new Draft(name: null, email: 'not-an-email', tags: ['x']);

        $all = $this->draftValidator()->validateFields($draft, ['name', 'email', 'tags']);
        $whole = $this->draftValidator()->validate($draft);

        $this->assertSame($whole->getErrors(), $all->getErrors());
        $this->assertSame($whole->getKinds(), $all->getKinds());
    }
}
