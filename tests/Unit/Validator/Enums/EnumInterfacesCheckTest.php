<?php

namespace StubTests\Unit\Validator\Enums;

use StubTests\Framework\Runner\PhpVersionRange;
use StubTests\Framework\Runner\PhpVersions;
use StubTests\Framework\Validator\Classes\ClassInterfacesCheck;
use StubTests\Framework\Validator\Contracts\EntityTypeConfig;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\ProblemDefinition;
use StubTests\Framework\Validator\KnownProblems\ProblemType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Services\EntityLookupService;
use StubTests\Unit\Validator\CheckTestCase;

/**
 * Exercises the enum variant of ClassInterfacesCheck (driven by EntityTypeConfig::forEnum()).
 * The dedicated EnumInterfacesCheck class was removed in favour of this config-driven reuse.
 */
class EnumInterfacesCheckTest extends CheckTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        KnownProblemsRegistry::reset();
        EntityLookupService::clearIndexCache();
    }

    protected function tearDown(): void
    {
        KnownProblemsRegistry::reset();
        parent::tearDown();
    }

    // ── supports() ────────────────────────────────────────────────────────────

    public function testSupportsAllPhpVersions(): void
    {
        $check = new ClassInterfacesCheck(entityTypeConfig: EntityTypeConfig::forEnum());
        $this->assertTrue($check->supports(PhpVersions::PHP_8_1->value));
        $this->assertTrue($check->supports(PhpVersions::LATEST->value));
    }

    // ── Enum not found ────────────────────────────────────────────────────────

    public function testEnumNotFoundInReflectionIsFailure(): void
    {
        $enumId = '\MissingEnum';
        $stubEnum = $this->makeEnum($enumId);

        $provider = $this->createMockReflectionProviderWithEnums([]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertTrue($result->hasFailures());
        $this->assertStringContainsString('not found in reflection data', $result->getFailures()[$enumId]);
    }

    public function testEnumNotFoundInStubsIsFailure(): void
    {
        $enumId = '\MissingEnum';
        $reflEnum = $this->makeEnum($enumId);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertTrue($result->hasFailures());
        $this->assertStringContainsString('not found in stubs', $result->getFailures()[$enumId]);
    }

    // ── Interface matching ────────────────────────────────────────────────────

    public function testMatchingInterfacesPasses(): void
    {
        $enumId = '\RoundingMode';
        $unitEnum = $this->makeInterface('\UnitEnum');

        $reflEnum = $this->makeEnum($enumId, interfaces: [$unitEnum]);
        $stubEnum = $this->makeEnum($enumId, interfaces: [$unitEnum]);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    public function testEnumWithNoInterfacesPasses(): void
    {
        $enumId = '\MyEnum';
        $reflEnum = $this->makeEnum($enumId);
        $stubEnum = $this->makeEnum($enumId);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertFalse($result->hasFailures());
    }

    public function testSpuriousInterfaceInStubsFails(): void
    {
        // Reflection says enum implements UnitEnum, stub also adds NonExistentIface (spurious)
        $enumId = '\RoundingMode';
        $unitEnum = $this->makeInterface('\UnitEnum');
        $spurious = $this->makeInterface('\NonExistentIface');

        $reflEnum = $this->makeEnum($enumId, interfaces: [$unitEnum]);
        $stubEnum = $this->makeEnum($enumId, interfaces: [$unitEnum, $spurious]);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey($enumId, $failures);
        $this->assertStringContainsString('NonExistentIface', $failures[$enumId]);
        $this->assertStringContainsString('not in reflection', $failures[$enumId]);
    }

    public function testInheritedInterfaceIsNotReportedAsMissing(): void
    {
        // Reflection reports UnitEnum and BackedEnum; the stub declares only BackedEnum, which
        // extends UnitEnum in the stubs, so UnitEnum is reachable and nothing is missing.
        $enumId = '\Dom\AdjacentPosition';
        $unitEnum = $this->makeInterface('\UnitEnum');
        $backedEnum = $this->makeInterface('\BackedEnum', parentInterfaces: [$unitEnum]);

        $reflEnum = $this->makeEnum($enumId, interfaces: [$this->makeInterface('\BackedEnum'), $this->makeInterface('\UnitEnum')]);
        $stubEnum = $this->makeEnum($enumId, interfaces: [$backedEnum]);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);
        $stubs->method('getInterfaces')->willReturn([$backedEnum, $unitEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertFalse($result->hasFailures());
    }

    public function testInterfaceReflectionReportsButStubsLackIsFailure(): void
    {
        // Same enum, but the stubs' BackedEnum does not extend UnitEnum: UnitEnum is unreachable.
        $enumId = '\Dom\AdjacentPosition';
        $backedEnum = $this->makeInterface('\BackedEnum');

        $reflEnum = $this->makeEnum($enumId, interfaces: [$this->makeInterface('\BackedEnum'), $this->makeInterface('\UnitEnum')]);
        $stubEnum = $this->makeEnum($enumId, interfaces: [$backedEnum]);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);
        $stubs->method('getInterfaces')->willReturn([$backedEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString(
            'reflection reports interface(s) the stubs do not declare, directly or through a parent class or interface: UnitEnum',
            $result->getFailures()[$enumId]
        );
    }

    // ── Known problems ────────────────────────────────────────────────────────

    public function testEnumLevelKnownProblemSkipsInterfaceCheck(): void
    {
        // The unified check reports 'ClassInterfacesCheck' for every entity type, so an
        // enum-level skip is keyed by (ENUM_TYPE, CheckType::CLASS_INTERFACES).
        $enumId = '\SpecialEnum';
        $spurious = $this->makeInterface('\SpuriousIface');

        $reflEnum = $this->makeEnum($enumId);
        $stubEnum = $this->makeEnum($enumId, interfaces: [$spurious]);

        $knownProblemsProvider = $this->createStub(\StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider::class);
        $knownProblemsProvider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::ENUM_TYPE,
                entityId: $enumId,
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::CLASS_INTERFACES],
                versionRange: new PhpVersionRange(PhpVersions::PHP_8_1, PhpVersions::LATEST),
                reason: 'Enum-level interface skip'
            ),
        ]);

        KnownProblemsRegistry::reset();
        $registry = KnownProblemsRegistry::getInstance($knownProblemsProvider);

        $provider = $this->createMockReflectionProviderWithEnums([$reflEnum]);
        $stubs = $this->createMockStorageManager();
        $stubs->method('getEnums')->willReturn([$stubEnum]);

        $result = (new ClassInterfacesCheck(reflectionProvider: $provider, knownProblemsRegistry: $registry, entityTypeConfig: EntityTypeConfig::forEnum()))->run($stubs, $enumId, '8.1');

        $this->assertFalse($result->hasFailures());
        $successes = $result->getSuccesses();
        $this->assertStringContainsString('skipped', $successes[0]);
        $this->assertStringContainsString('Enum-level interface skip', $successes[0]);
    }
}
