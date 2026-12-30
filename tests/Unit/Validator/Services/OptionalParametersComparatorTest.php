<?php

namespace StubTests\Unit\Validator\Services;

use StubTests\Framework\Validator\Services\OptionalParametersComparator;
use StubTests\Unit\Validator\CheckTestCase;

/**
 * Both directions of the optional-parameter comparison, and the rules that keep the second one
 * (optional in stubs, required in reflection) from reporting correct stubs.
 *
 * @see OptionalParametersComparator
 */
class OptionalParametersComparatorTest extends CheckTestCase
{
    // ── Optional in reflection → must be optional in stubs ─────────────────────

    public function testOptionalInReflectionButRequiredInStubsIsReportedOnEveryVersion(): void
    {
        $refl = [$this->makeParam('flags', optional: true)];
        $stub = [$this->makeParam('flags')];

        self::assertSame(['$flags'], OptionalParametersComparator::findMismatches($refl, $stub, '5.6'));
        self::assertSame(['$flags'], OptionalParametersComparator::findMismatches($refl, $stub, '8.0'));
    }

    // ── Required in reflection → must not be optional in stubs ─────────────────

    public function testOptionalInStubsButRequiredInReflectionIsReportedFromPhp80(): void
    {
        // The report's example: str_repeat(string $string, int $times = 1) in a stub.
        $refl = [$this->makeParam('string'), $this->makeParam('times')];
        $stub = [$this->makeParam('string'), $this->makeParam('times', optional: true)];

        self::assertSame(['$times'], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.0'));
        self::assertSame(['$times'], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.6'));
    }

    public function testRequiredDirectionIsNotJudgedBeforePhp80(): void
    {
        $refl = [$this->makeParam('times')];
        $stub = [$this->makeParam('times', optional: true)];

        self::assertSame('8.0', OptionalParametersComparator::REQUIRED_DIRECTION_SINCE);
        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '7.4'));
    }

    public function testDefaultFollowedByARequiredParameterCountsAsRequired(): void
    {
        // pg_escape_string($connection = null, string $string): PHP treats $connection as required.
        $refl = [$this->makeParam('connection'), $this->makeParam('string')];
        $stub = [$this->makeParam('connection', optional: true), $this->makeParam('string')];

        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.0'));
    }

    public function testDefaultFollowedOnlyByOptionalOrVariadicParametersStaysOptional(): void
    {
        $refl = [$this->makeParam('a'), $this->makeParam('b', optional: true), $this->makeParam('rest', variadic: true)];
        // The variadic is not flagged optional here: a variadic must not count as a later required parameter.
        $stub = [$this->makeParam('a', optional: true), $this->makeParam('b', optional: true), $this->makeParam('rest', variadic: true)];

        self::assertSame(['$a'], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.0'));
    }

    public function testVariadicsAreSkippedOnEitherSide(): void
    {
        $reflVariadic = [$this->makeParam('values', variadic: true)];
        $stubVariadic = [$this->makeParam('values', optional: true, variadic: true)];
        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($reflVariadic, $stubVariadic, '8.0'));

        $reflRequired = [$this->makeParam('values')];
        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($reflRequired, $stubVariadic, '8.0'));

        // Variadic in reflection only: a variadic-shape mismatch, which is the variadic check's concern.
        $stubOptional = [$this->makeParam('values', optional: true)];
        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($reflVariadic, $stubOptional, '8.0'));
    }

    public function testStubParametersUnavailableInTheVersionAreIgnored(): void
    {
        // A required parameter split from an optional one by version, like the pgsql stubs do.
        $refl = [$this->makeParam('domain')];
        $stub = [
            $this->makeParam('domain', removedVersion: '8.4'),
            $this->makeParam('domain', sinceVersion: '8.4', optional: true),
        ];

        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.3'));
        self::assertSame(['$domain'], OptionalParametersComparator::findOptionalInStubsOnly($refl, $stub, '8.4'));
    }

    public function testParameterMissingOnOneSideIsNotThisComparisonsConcern(): void
    {
        self::assertSame([], OptionalParametersComparator::findOptionalInStubsOnly([$this->makeParam('a')], [$this->makeParam('b', optional: true)], '8.0'));
    }

    // ── Messages ────────────────────────────────────────────────────────────────

    public function testDescribeMismatchesReportsBothDirections(): void
    {
        $refl = [$this->makeParam('a', optional: true), $this->makeParam('b')];
        $stub = [$this->makeParam('a'), $this->makeParam('b', optional: true)];

        self::assertSame([
            'parameter(s) optional in PHP 8.0 but not in stubs: $a',
            'parameter(s) optional in stubs but required in PHP 8.0: $b',
        ], OptionalParametersComparator::describeMismatches($refl, $stub, '8.0'));
        self::assertSame([], OptionalParametersComparator::describeMismatches([$this->makeParam('a')], [$this->makeParam('a')], '8.0'));
    }
}
