<?php

namespace StubTests\Unit\Validator\Constants;

use StubTests\Framework\Runner\PhpVersionRange;
use StubTests\Framework\Runner\PhpVersions;
use StubTests\Framework\Validator\Constants\ConstantExistsCheck;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider;
use StubTests\Framework\Validator\KnownProblems\ProblemDefinition;
use StubTests\Framework\Validator\KnownProblems\ProblemType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Unit\Validator\CheckTestCase;

class ConstantExistsCheckTest extends CheckTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        KnownProblemsRegistry::reset();
    }

    protected function tearDown(): void
    {
        KnownProblemsRegistry::reset();
        parent::tearDown();
    }

    // ── supports() ────────────────────────────────────────────────────────────

    public function testSupportsAllVersions(): void
    {
        $check = new ConstantExistsCheck();
        $this->assertTrue($check->supports(PhpVersions::PHP_5_6->value));
        $this->assertTrue($check->supports(PhpVersions::LATEST->value));
    }

    // ── Constant found in stubs ───────────────────────────────────────────────

    public function testConstantFoundInStubsPasses(): void
    {
        $constantId = '\\PHP_INT_MAX';
        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([$this->makeGlobalConstant($constantId)]);

        $result = (new ConstantExistsCheck())->run($stubs, $constantId, PhpVersions::LATEST->value);

        $this->assertFalse($result->hasFailures());
    }

    // ── Constant not found in stubs ───────────────────────────────────────────

    public function testConstantNotFoundInStubsFails(): void
    {
        $constantId = '\\SOME_MISSING_CONSTANT';
        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([]);

        $result = (new ConstantExistsCheck())->run($stubs, $constantId, PhpVersions::LATEST->value);

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey($constantId, $failures);
        $this->assertStringContainsString('not in stubs', $failures[$constantId]);
    }

    public function testConstantNotFoundInStubsFailsOnTheEarliestVersionToo(): void
    {
        // Only the version differs from testConstantNotFoundInStubsFails: absence is version-independent.
        $constantId = '\\PHP_EOL';
        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([]);

        $result = (new ConstantExistsCheck())->run($stubs, $constantId, PhpVersions::PHP_5_6->value);

        $this->assertTrue($result->hasFailures());
    }

    // ── Multiple constants in stubs ───────────────────────────────────────────

    public function testCorrectConstantAmongMultiplePasses(): void
    {
        $constantId = '\\PHP_MAJOR_VERSION';
        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([
            $this->makeGlobalConstant('\\PHP_MINOR_VERSION'),
            $this->makeGlobalConstant($constantId),
            $this->makeGlobalConstant('\\PHP_RELEASE_VERSION'),
        ]);

        $result = (new ConstantExistsCheck())->run($stubs, $constantId, PhpVersions::LATEST->value);

        $this->assertFalse($result->hasFailures());
    }

    // ── Known problem skip ────────────────────────────────────────────────────

    public function testKnownProblemSkipsCheck(): void
    {
        $constantId = '\\TRUE';

        $knownProblemsProvider = $this->createStub(KnownProblemsProvider::class);
        $knownProblemsProvider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::GLOBAL_CONSTANT,
                entityId: $constantId,
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::CONSTANT_EXISTS],
                versionRange: new PhpVersionRange(PhpVersions::EARLIEST, PhpVersions::LATEST),
                reason: 'PHP language keyword reported as constant by reflection'
            ),
        ]);

        KnownProblemsRegistry::reset();
        $registry = KnownProblemsRegistry::getInstance($knownProblemsProvider);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([]);

        $result = (new ConstantExistsCheck(knownProblemsRegistry: $registry))->run($stubs, $constantId, PhpVersions::LATEST->value);

        $this->assertFalse($result->hasFailures());
        $this->assertStringContainsString('skipped', $result->getSuccesses()[0]);
        $this->assertStringContainsString('PHP language keyword', $result->getSuccesses()[0]);
    }

    public function testKnownProblemOnlySkipsForVersionRange(): void
    {
        $constantId = '\\SOME_VERSIONED_CONSTANT';

        $knownProblemsProvider = $this->createStub(KnownProblemsProvider::class);
        $knownProblemsProvider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::GLOBAL_CONSTANT,
                entityId: $constantId,
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::CONSTANT_EXISTS],
                versionRange: new PhpVersionRange(PhpVersions::PHP_8_0, PhpVersions::PHP_8_3),
                reason: 'Only present in 8.0-8.3'
            ),
        ]);

        KnownProblemsRegistry::reset();
        $registry = KnownProblemsRegistry::getInstance($knownProblemsProvider);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn([]);

        // Within the version range — skipped
        $result = (new ConstantExistsCheck(knownProblemsRegistry: $registry))->run($stubs, $constantId, PhpVersions::PHP_8_1->value);
        $this->assertFalse($result->hasFailures());

        // Outside the version range (8.4) — NOT skipped, still missing → fails
        $result = (new ConstantExistsCheck(knownProblemsRegistry: $registry))->run($stubs, $constantId, PhpVersions::PHP_8_4->value);
        $this->assertTrue($result->hasFailures());
    }

    // ── Version borders ───────────────────────────────────────────────────────

    private function boundedConstant(string $id, ?string $since = null, ?string $removed = null): \StubTests\Framework\Model\PHPConstant
    {
        $constant = $this->makeGlobalConstant($id);
        $constant->initStubsMetadata()->setSinceVersion($since);
        $constant->initStubsMetadata()->setRemovedVersion($removed);

        return $constant;
    }

    /**
     * @param list<\StubTests\Framework\Model\PHPConstant> $declarations
     */
    private function runOn(array $declarations, string $phpVersion): \StubTests\Framework\Validator\Contracts\CheckResultSet
    {
        $stubs = $this->createMockStorageManager();
        $stubs->method('getConstants')->willReturn($declarations);

        return (new ConstantExistsCheck())->run($stubs, '\\FOO', $phpVersion);
    }

    public function testSinceLaterThanTheVersionFails(): void
    {
        $result = $this->runOn([$this->boundedConstant('\\FOO', since: '8.0')], '7.4');

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('exists in PHP 7.4 but its stubs declare it unavailable there (@since 8.0)', $result->getFailures()['\\FOO']);
    }

    public function testSinceEqualToTheVersionPasses(): void
    {
        $this->assertFalse($this->runOn([$this->boundedConstant('\\FOO', since: '8.0')], '8.0')->hasFailures());
    }

    public function testRemovedEqualToTheVersionFails(): void
    {
        $result = $this->runOn([$this->boundedConstant('\\FOO', removed: '8.0')], '8.0');

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('(@removed 8.0)', $result->getFailures()['\\FOO']);
    }

    public function testVersionBelowRemovedPasses(): void
    {
        $this->assertFalse($this->runOn([$this->boundedConstant('\\FOO', removed: '8.0')], '7.4')->hasFailures());
    }

    public function testGapBetweenSplitDeclarationsFails(): void
    {
        $declarations = [$this->boundedConstant('\\FOO', removed: '8.0'), $this->boundedConstant('\\FOO', since: '8.1')];

        $result = $this->runOn($declarations, '8.0');

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('(@removed 8.0; @since 8.1)', $result->getFailures()['\\FOO']);
        $this->assertFalse($this->runOn($declarations, '7.4')->hasFailures());
        $this->assertFalse($this->runOn($declarations, '8.1')->hasFailures());
    }

    public function testConstantWithoutVersionBoundsPassesEverywhere(): void
    {
        $declarations = [$this->makeGlobalConstant('\\FOO')];

        $this->assertFalse($this->runOn($declarations, PhpVersions::EARLIEST->value)->hasFailures());
        $this->assertFalse($this->runOn($declarations, PhpVersions::LATEST->value)->hasFailures());
    }
}
