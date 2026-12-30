<?php

namespace StubTests\Unit\Validator\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StubTests\Framework\Model\PHPClass;
use StubTests\Framework\Model\PHPEnum;
use StubTests\Framework\Model\PHPInterface;
use StubTests\Framework\Validator\Services\ReturnTypeComparator;

/**
 * The return-type equivalence rules, extracted from ClassMethodsReturnTypesCheck so the
 * function variant cannot drift from it again.
 *
 * @see ReturnTypeComparator
 */
class ReturnTypeComparatorTest extends TestCase
{
    /** The classes `static` may stand for in the provider cases: the class and its ancestors. */
    private const TARGETS = ['DateTime', 'SimpleXMLElement', 'SplFileInfo'];

    #[DataProvider('equivalentTypes')]
    public function testEquivalentTypesAreAccepted(?string $refl, ?string $stub, string $why)
    {
        self::assertTrue(ReturnTypeComparator::areEquivalent($refl, $stub, self::TARGETS), $why);
    }

    public static function equivalentTypes(): array
    {
        return [
            'identical' => ['string', 'string', 'identical types match'],
            'both null' => [null, null, 'two absent types match'],
            // stub `static` vs a concrete reflection class name
            'static vs class name' => ['DateTime', 'static', 'covariant static matches a class name'],
            'static|null vs Class|null' => ['SimpleXMLElement|null', 'static|null', 'inherited static in a union'],
            'static on both sides' => ['static', 'static', 'directly equivalent'],
            'static with extra union part' => ['DateTime|false', 'static|false', 'non-static parts match exactly'],
            // stub narrowing bool (the TentativeType pattern)
            'true narrows bool' => ['bool', 'true', 'stub is intentionally more specific'],
            'false narrows bool' => ['bool', 'false', 'stub is intentionally more specific'],
        ];
    }

    #[DataProvider('divergentTypes')]
    public function testGenuineMismatchesAreStillReported(?string $refl, ?string $stub, string $why)
    {
        self::assertFalse(ReturnTypeComparator::areEquivalent($refl, $stub, self::TARGETS), $why);
    }

    public static function divergentTypes(): array
    {
        return [
            'plain mismatch' => ['string', 'int', 'unrelated scalars'],
            'null vs type' => [null, 'string', 'absent on one side only'],
            'type vs null' => ['string', null, 'absent on one side only'],
            // narrowing is allowed only from bool
            'true does not narrow int' => ['int', 'true', 'only bool may be narrowed'],
            'true does not narrow string|bool' => ['string|bool', 'true', 'the wider type is not plain bool'],
            'bool does not widen to true' => ['true', 'bool', 'the allowance is one-directional'],
            // static must still leave the remaining union matching
            'static with mismatched extra part' => ['DateTime|false', 'static|null', 'null vs false differ'],
            'static but reflection is primitive only' => ['int', 'static', 'no class-name component to consume'],
            'static vs a class outside the targets' => ['DateTimeZone', 'static', 'static stands only for the class or its ancestors'],
            // reflection `static` must not short-circuit the rest of the union
            'stub adds null to reflection static' => ['static', 'null|static', 'a `?` added to ?static'],
            'stub drops null from reflection ?static' => ['null|static', 'static', 'a `?` dropped from ?static'],
            'extra parts beside reflection static' => ['int|static', 'SplFileInfo|static|string', 'remaining union parts differ'],
            'reflection static but stub has no static' => ['static', 'self', 'self is not static'],
            'static vs nothing' => [null, 'static', 'absent on reflection side'],
        ];
    }

    /**
     * Guards the direction of the bool allowance specifically: reflection reports the wider
     * `bool` and the stub may be narrower, never the reverse.
     */
    public function testBoolNarrowingIsOneDirectional()
    {
        self::assertTrue(ReturnTypeComparator::areEquivalent('bool', 'true', []));
        self::assertFalse(ReturnTypeComparator::areEquivalent('true', 'bool', []));
    }

    // ── static stands only for the class or its ancestors ───────────────────────

    public function testStaticDoesNotMatchAClassOutsideTheTargets(): void
    {
        // A wrong stub: DateTime::getTimezone(): static|false where PHP returns DateTimeZone|false.
        self::assertFalse(ReturnTypeComparator::areEquivalent('DateTimeZone|false', 'static|false', ['DateTime', 'DateTimeInterface']));
        self::assertTrue(ReturnTypeComparator::areEquivalent('DateTime|false', 'static|false', ['DateTime', 'DateTimeInterface']));
    }

    public function testStaticOnAGlobalFunctionNeverMatchesAClass(): void
    {
        self::assertFalse(ReturnTypeComparator::areEquivalent('DateTime', 'static', []));
        self::assertTrue(ReturnTypeComparator::areEquivalent('static', 'static', []), 'identical types still match');
    }

    public function testTargetsMayCarryALeadingBackslashOnTheReflectionSide(): void
    {
        self::assertTrue(ReturnTypeComparator::areEquivalent('\\Dom\\Element', 'static', ['Dom\\Element']));
    }

    public function testLateStaticBindingTargetsOfAClassAreItselfItsParentsAndItsInterfaces(): void
    {
        $element = new PHPClass();
        $element->setId('\\SimpleXMLElement');
        $iterator = new PHPClass();
        $iterator->setId('\\SimpleXMLIterator');
        $iterator->setParentClass($element);
        $countable = new PHPInterface();
        $countable->setId('\\Countable');
        $iterator->setImplementedInterfaces([$countable]);

        self::assertSame(['SimpleXMLIterator', 'SimpleXMLElement', 'Countable'], ReturnTypeComparator::lateStaticBindingTargets($iterator));
    }

    public function testLateStaticBindingTargetsOfAnInterfaceIncludeItsParentInterfaces(): void
    {
        $traversable = new PHPInterface();
        $traversable->setId('\\Traversable');
        $iterator = new PHPInterface();
        $iterator->setId('\\Iterator');
        $iterator->setParentInterfaces([$traversable]);

        self::assertSame(['Iterator', 'Traversable'], ReturnTypeComparator::lateStaticBindingTargets($iterator));
    }

    public function testLateStaticBindingTargetsOfAnEnumIncludeItsInterfaces(): void
    {
        $unitEnum = new PHPInterface();
        $unitEnum->setId('\\UnitEnum');
        $enum = new PHPEnum();
        $enum->setId('\\Suit');
        $enum->setImplementedInterfaces([$unitEnum]);

        self::assertSame(['Suit', 'UnitEnum'], ReturnTypeComparator::lateStaticBindingTargets($enum));
    }
}
