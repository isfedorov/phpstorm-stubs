<?php

namespace StubTests\Unit\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use StubTests\Framework\Model\BasePHPElement;
use StubTests\Framework\Runner\PhpVersions;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\EntityTypeConfig;
use StubTests\Framework\Validator\EntityExistsCheck;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Services\EntityLookupService;

/**
 * Pins the version borders of EntityExistsCheck: an entity that reflection has in a version must
 * be claimed for that version by at least one of its stub declarations.
 *
 * Without this, a @since that is too late, a @removed that is too early, or a gap between
 * version-split declarations passed, because the check only asked whether the name existed.
 * StaleEntityCheck covers the opposite direction only. Every case runs for each entity kind.
 */
class EntityExistsCheckVersionTest extends CheckTestCase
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
        EntityLookupService::clearIndexCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kindProvider(): iterable
    {
        yield 'function' => ['function'];
        yield 'class' => ['class'];
        yield 'interface' => ['interface'];
        yield 'enum' => ['enum'];
    }

    private function declaration(string $kind, string $id, ?string $since = null, ?string $removed = null): BasePHPElement
    {
        $entity = match ($kind) {
            'function' => $this->makeFunction($id),
            'class' => $this->makeClass($id),
            'interface' => $this->makeInterface($id),
            'enum' => $this->makeEnum($id),
        };
        if ($since !== null || $removed !== null) {
            $metadata = $entity->initStubsMetadata();
            $metadata->setSinceVersion($since);
            $metadata->setRemovedVersion($removed);
        }

        return $entity;
    }

    /**
     * @param list<BasePHPElement> $declarations
     */
    private function runCheck(string $kind, array $declarations, string $phpVersion): CheckResultSet
    {
        $config = match ($kind) {
            'function' => EntityTypeConfig::forFunction(),
            'class' => EntityTypeConfig::forClass(),
            'interface' => EntityTypeConfig::forInterface(),
            'enum' => EntityTypeConfig::forEnum(),
        };
        $getter = match ($kind) {
            'function' => 'getFunctions',
            'class' => 'getClasses',
            'interface' => 'getInterfaces',
            'enum' => 'getEnums',
        };

        $stubs = $this->createMockStorageManager();
        $stubs->method($getter)->willReturn($declarations);

        return (new EntityExistsCheck(entityTypeConfig: $config))->run($stubs, '\\Foo', $phpVersion);
    }

    private function assertUnavailable(CheckResultSet $result, string $phpVersion, string $declaredRange): void
    {
        self::assertSame(1, $result->getFailureCount());
        $message = $result->getFailures()['\\Foo'];
        self::assertStringContainsString("exists in PHP {$phpVersion} but its stubs declare it unavailable there", $message);
        self::assertStringContainsString($declaredRange, $message);
    }

    // ── @since is inclusive ──────────────────────────────────────────────────

    #[DataProvider('kindProvider')]
    public function testSinceLaterThanTheVersionFails(string $kind): void
    {
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\Foo', since: '8.0')], '7.4');

        $this->assertUnavailable($result, '7.4', '(@since 8.0)');
    }

    #[DataProvider('kindProvider')]
    public function testSinceEqualToTheVersionPasses(string $kind): void
    {
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\Foo', since: '8.0')], '8.0');

        self::assertFalse($result->hasFailures());
        self::assertSame(1, $result->getSuccessCount());
    }

    // ── @removed is exclusive ────────────────────────────────────────────────

    #[DataProvider('kindProvider')]
    public function testRemovedEqualToTheVersionFails(string $kind): void
    {
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\Foo', removed: '8.0')], '8.0');

        $this->assertUnavailable($result, '8.0', '(@removed 8.0)');
    }

    #[DataProvider('kindProvider')]
    public function testVersionBelowRemovedPasses(string $kind): void
    {
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\Foo', removed: '8.0')], '7.4');

        self::assertFalse($result->hasFailures());
    }

    // ── Version-split declarations ───────────────────────────────────────────

    #[DataProvider('kindProvider')]
    public function testGapBetweenSplitDeclarationsFails(string $kind): void
    {
        $declarations = [
            $this->declaration($kind, '\\Foo', removed: '8.0'),
            $this->declaration($kind, '\\Foo', since: '8.1'),
        ];

        $this->assertUnavailable($this->runCheck($kind, $declarations, '8.0'), '8.0', '(@removed 8.0; @since 8.1)');
    }

    #[DataProvider('kindProvider')]
    public function testSplitDeclarationsAreJudgedTogether(string $kind): void
    {
        // Each declaration alone is unavailable in one of the two versions; together they cover both.
        $declarations = [
            $this->declaration($kind, '\\Foo', removed: '8.0'),
            $this->declaration($kind, '\\Foo', since: '8.0'),
        ];

        self::assertFalse($this->runCheck($kind, $declarations, '7.4')->hasFailures());
        self::assertFalse($this->runCheck($kind, $declarations, '8.0')->hasFailures());
    }

    // ── No metadata ──────────────────────────────────────────────────────────

    #[DataProvider('kindProvider')]
    public function testDeclarationWithoutVersionBoundsPassesEverywhere(string $kind): void
    {
        $declarations = [$this->declaration($kind, '\\Foo')];

        self::assertFalse($this->runCheck($kind, $declarations, PhpVersions::EARLIEST->value)->hasFailures());
        self::assertFalse($this->runCheck($kind, $declarations, PhpVersions::LATEST->value)->hasFailures());
    }

    // ── Absence is still reported as before ──────────────────────────────────

    #[DataProvider('kindProvider')]
    public function testMissingEntityStillReportsNotInStubs(string $kind): void
    {
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\Bar')], '8.0');

        self::assertSame(1, $result->getFailureCount());
        self::assertStringContainsString('exists in PHP 8.0 but not in stubs', $result->getFailures()['\\Foo']);
    }

    #[DataProvider('kindProvider')]
    public function testLookupIsCaseSensitiveLikeBefore(string $kind): void
    {
        // The check matched ids exactly before it became version-aware; it must not loosen that.
        $result = $this->runCheck($kind, [$this->declaration($kind, '\\FOO')], '8.0');

        self::assertStringContainsString('not in stubs', $result->getFailures()['\\Foo']);
    }
}
