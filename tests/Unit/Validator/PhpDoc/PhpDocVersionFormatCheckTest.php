<?php

namespace StubTests\Unit\Validator\PhpDoc;

use PHPUnit\Framework\Attributes\DataProvider;
use StubTests\Framework\Runner\PhpVersionRange;
use StubTests\Framework\Runner\PhpVersions;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\ProblemDefinition;
use StubTests\Framework\Validator\KnownProblems\ProblemType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\PhpDoc\PhpDocVersionFormatCheck;

class PhpDocVersionFormatCheckTest extends PhpDocCheckTestCase
{
    private PhpDocVersionFormatCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        KnownProblemsRegistry::reset();
        $this->check = new PhpDocVersionFormatCheck();
    }

    protected function tearDown(): void
    {
        KnownProblemsRegistry::reset();
        parent::tearDown();
    }

    private function runCheck(
        \StubTests\Framework\Storage\StubDataQueryInterface $stubs,
        string $entityId
    ): \StubTests\Framework\Validator\Contracts\CheckResultSet {
        return $this->check->run($stubs, $entityId, PhpVersions::LATEST->value);
    }

    // ── supports() ────────────────────────────────────────────────────────────

    public function testSupportsAllVersions(): void
    {
        $this->assertTrue($this->check->supports(PhpVersions::EARLIEST->value), 'PHP 5.6 must be supported');
        $this->assertTrue($this->check->supports(PhpVersions::PHP_7_0->value), 'PHP 7.0 must be supported');
        $this->assertTrue($this->check->supports(PhpVersions::PHP_8_0->value), 'PHP 8.0 must be supported');
        $this->assertTrue($this->check->supports(PhpVersions::LATEST->value), 'PHP 8.4 must be supported');
    }

    // ── Entity not found ──────────────────────────────────────────────────────

    public function testEntityNotFoundSucceeds(): void
    {
        $stubs = $this->createMockStorageManager();
        $stubs->method('getClasses')->willReturn([]);
        $stubs->method('getInterfaces')->willReturn([]);
        $stubs->method('getEnums')->willReturn([]);
        $stubs->method('getFunctions')->willReturn([]);

        $result = $this->runCheck($stubs, '\\NonExistent');

        $this->assertFalse($result->hasFailures(), 'Missing entity should not be a failure');
    }

    // ── No phpDoc / empty phpDoc ───────────────────────────────────────────────

    public function testEntityWithNoPhpDocSucceeds(): void
    {
        $class = $this->makeClass('\\TestClass');
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertFalse($result->hasFailures());
    }

    public function testFunctionWithNoPhpDocSucceeds(): void
    {
        $function = $this->makePhpDocFunction('\\testFunc', null);
        $result = $this->runCheck($this->makeStubsWithFunction($function), '\\testFunc');
        $this->assertFalse($result->hasFailures());
    }

    // ── Valid (major.minor) version formats ───────────────────────────────────

    /**
     * @return array<string, array{string, string}>
     */
    public static function validVersionProvider(): array
    {
        return [
            '@since 5.6' => ['since',      '5.6'],
            '@since 7.0' => ['since',      '7.0'],
            '@since 8.0' => ['since',      '8.0'],
            '@since 8.4' => ['since',      '8.4'],
            '@since 0.4' => ['since',      '0.4'],
            '@since 1.2' => ['since',      '1.2'],
            '@deprecated 5.4' => ['deprecated', '5.4'],
            '@removed 8.0' => ['removed',    '8.0'],
        ];
    }

    #[DataProvider('validVersionProvider')]
    public function testValidVersionSucceeds(string $tag, string $version): void
    {
        $phpDoc = "/**\n * @{$tag} {$version}\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertFalse($result->hasFailures(), "@{$tag} {$version} should be valid (major.minor only)");
    }

    // ── Patch-level versions (invalid) ────────────────────────────────────────

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function patchVersionProvider(): array
    {
        return [
            '@since 5.1.2' => ['since',      '5.1.2',      '5.1'],
            '@since 7.0.7' => ['since',      '7.0.7',      '7.0'],
            '@since 8.0.1' => ['since',      '8.0.1',      '8.0'],
            '@since 5.6.1' => ['since',      '5.6.1',      '5.6'],
            '@deprecated 5.1.3' => ['deprecated', '5.1.3',      '5.1'],
            '@removed 8.1.2' => ['removed',    '8.1.2',      '8.1'],
            '@since 1.2.3' => ['since',      '1.2.3',      '1.2'],
            '@since 4.4.5.35' => ['since',      '4.4.5.35',   '4.4'],
        ];
    }

    #[DataProvider('patchVersionProvider')]
    public function testPatchVersionIsFailure(string $tag, string $version, string $expectedMajorMinor): void
    {
        $phpDoc = "/**\n * @{$tag} {$version}\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertTrue($result->hasFailures(), "@{$tag} {$version} should be flagged (use {$expectedMajorMinor} instead)");
        $this->assertStringContainsString($version, implode(' ', $result->getFailures()), "Failure message should mention the offending version");
    }

    // ── Non-numeric qualifiers are NOT flagged ────────────────────────────────

    public function testLibvirtStyleVersionNotFlagged(): void
    {
        // "0.4.1(-1)" has a non-numeric qualifier — should NOT be flagged
        $phpDoc = "/**\n * @since 0.4.1(-1)\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertFalse($result->hasFailures(), '0.4.1(-1) uses a non-numeric qualifier and should not be flagged');
    }

    public function testLibvirtStyleVersionWithDash2NotFlagged(): void
    {
        $phpDoc = "/**\n * @since 0.4.1(-2)\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertFalse($result->hasFailures(), '0.4.1(-2) uses a non-numeric qualifier and should not be flagged');
    }

    // ── Method phpDoc is also checked ─────────────────────────────────────────

    public function testPatchVersionInMethodPhpDocIsFailure(): void
    {
        $method = $this->makeMethodWithPhpDoc('doSomething', "/**\n * @since 7.0.7\n */");
        $class = $this->makeClass('\\TestClass', methods: [$method]);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey('\\TestClass::doSomething', $failures, 'Failure should identify the specific method');
    }

    public function testValidVersionInMethodPhpDocSucceeds(): void
    {
        $method = $this->makeMethodWithPhpDoc('doSomething', "/**\n * @since 7.0\n * @return void\n */");
        $class = $this->makeClass('\\TestClass', methods: [$method]);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertFalse($result->hasFailures());
    }

    // ── Multiple patch versions in one phpDoc ─────────────────────────────────

    public function testMultiplePatchVersionsAllReported(): void
    {
        $phpDoc = "/**\n * @since 5.1.2\n * @deprecated 7.0.7\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $result = $this->runCheck($this->makeStubsWithClass($class), '\\TestClass');
        $this->assertTrue($result->hasFailures());
        $message = implode(' ', $result->getFailures());
        $this->assertStringContainsString('5.1.2', $message);
        $this->assertStringContainsString('7.0.7', $message);
    }

    // ── Function entity ───────────────────────────────────────────────────────

    public function testFunctionWithValidVersionSucceeds(): void
    {
        $phpDoc = "/**\n * @since 5.6\n * @param string \$needle\n */";
        $function = $this->makePhpDocFunction('\\strpos', $phpDoc);
        $result = $this->runCheck($this->makeStubsWithFunction($function), '\\strpos');
        $this->assertFalse($result->hasFailures());
    }

    public function testFunctionWithPatchVersionIsFailure(): void
    {
        $phpDoc = "/**\n * @since 5.1.2\n * @param string \$needle\n */";
        $function = $this->makePhpDocFunction('\\strpos', $phpDoc);
        $result = $this->runCheck($this->makeStubsWithFunction($function), '\\strpos');
        $this->assertTrue($result->hasFailures());
    }

    public function testEveryDeclarationOfAVersionSplitFunctionIsChecked(): void
    {
        // findFunctionById() keeps only the last declaration; the patch version is on the other.
        $first = $this->makePhpDocFunction('\\foo', "/**\n * @since 8.0.3\n */");
        $second = $this->makePhpDocFunction('\\foo', "/**\n * @since 8.1\n */");

        $result = $this->runCheck($this->makeStubs([], [$first, $second]), '\\foo');

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('8.0.3', $result->getFailures()['\\foo']);
    }

    public function testEveryDeclarationOfAVersionSplitClassIsChecked(): void
    {
        $first = $this->makeClass('\\Foo', methods: [$this->makeMethodWithPhpDoc('bar', "/**\n * @since 7.0.7\n */")]);
        $second = $this->makeClass('\\Foo', phpDoc: "/**\n * @since 8.1\n */");
        $stubs = $this->createMockStorageManager();
        $stubs->method('getClasses')->willReturn([$first, $second]);

        $result = $this->runCheck($stubs, '\\Foo');

        $this->assertSame(['\\Foo::bar'], array_keys($result->getFailures()));
    }

    // ── Known problems ────────────────────────────────────────────────────────

    public function testKnownProblemAtEntityLevelSkipsCheck(): void
    {
        KnownProblemsRegistry::reset();
        $provider = $this->createStub(\StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider::class);
        $provider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::CLASS_TYPE,
                entityId: '\\TestClass',
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::PHPDOC_VERSION_FORMAT],
                versionRange: new PhpVersionRange(PhpVersions::EARLIEST, PhpVersions::LATEST),
                reason: 'Library uses its own versioning scheme with patch components'
            ),
        ]);
        KnownProblemsRegistry::getInstance($provider);
        $check = new PhpDocVersionFormatCheck();  // must be created AFTER the custom registry

        $phpDoc = "/**\n * @since 5.1.2\n */";
        $class = $this->makeClass('\\TestClass', phpDoc: $phpDoc);
        $stubs = $this->makeStubsWithClass($class);
        $result = $check->run($stubs, '\\TestClass', PhpVersions::LATEST->value);
        $this->assertFalse($result->hasFailures(), 'Known problem should suppress the failure');
    }

    // ── Global constants ──────────────────────────────────────────────────────

    private function makePhpDocConstant(string $id, ?string $phpDoc): \StubTests\Framework\Model\PHPConstant
    {
        $constant = $this->makeGlobalConstant($id);
        if ($phpDoc !== null) {
            $constant->initStubsMetadata()->setPhpDoc($phpDoc);
        }

        return $constant;
    }

    /**
     * @param list<\StubTests\Framework\Model\PHPConstant> $constants
     * @param list<\StubTests\Framework\Model\PHPFunction> $functions
     */
    private function makeStubs(array $constants, array $functions = []): \StubTests\Framework\Storage\StubDataQueryInterface
    {
        $stubs = $this->createMockStorageManager();
        $stubs->method('getClasses')->willReturn([]);
        $stubs->method('getInterfaces')->willReturn([]);
        $stubs->method('getEnums')->willReturn([]);
        $stubs->method('getFunctions')->willReturn($functions);
        $stubs->method('getConstants')->willReturn($constants);

        return $stubs;
    }

    public function testConstantWithPatchVersionIsFailure(): void
    {
        $constant = $this->makePhpDocConstant('\\SQLITE3_DETERMINISTIC', "/**\n * @since 7.1.4\n */");

        $result = PhpDocVersionFormatCheck::forGlobalConstants()
            ->run($this->makeStubs([$constant]), '\\SQLITE3_DETERMINISTIC', PhpVersions::LATEST->value);

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('7.1.4', $result->getFailures()['\\SQLITE3_DETERMINISTIC']);
    }

    #[DataProvider('validVersionProvider')]
    public function testConstantWithValidVersionSucceeds(string $tag, string $version): void
    {
        $constant = $this->makePhpDocConstant('\\FOO', "/**\n * @{$tag} {$version}\n */");

        $result = PhpDocVersionFormatCheck::forGlobalConstants()->run($this->makeStubs([$constant]), '\\FOO', PhpVersions::LATEST->value);

        $this->assertFalse($result->hasFailures());
    }

    public function testConstantWithoutPhpDocOrMissingSucceeds(): void
    {
        $stubs = $this->makeStubs([$this->makePhpDocConstant('\\FOO', null)]);
        $check = PhpDocVersionFormatCheck::forGlobalConstants();

        $this->assertFalse($check->run($stubs, '\\FOO', PhpVersions::LATEST->value)->hasFailures());
        $this->assertFalse($check->run($stubs, '\\MISSING', PhpVersions::LATEST->value)->hasFailures());
    }

    public function testEveryDeclarationOfAVersionSplitConstantIsChecked(): void
    {
        // findConstantById() keeps only one declaration; the patch version is on the other.
        $first = $this->makePhpDocConstant('\\FOO', "/**\n * @since 8.0.3\n */");
        $second = $this->makePhpDocConstant('\\FOO', "/**\n * @since 8.1\n */");

        $result = PhpDocVersionFormatCheck::forGlobalConstants()->run($this->makeStubs([$first, $second]), '\\FOO', PhpVersions::LATEST->value);

        $this->assertSame(1, $result->getFailureCount());
        $this->assertStringContainsString('8.0.3', $result->getFailures()['\\FOO']);
    }

    public function testConstantLookupDoesNotFallBackToAFunctionWithTheSameId(): void
    {
        // A clean constant and a function with the same id whose phpDoc is wrong: each instance
        // must judge only its own kind.
        $constant = $this->makePhpDocConstant('\\FOO', "/**\n * @since 8.0\n */");
        $function = $this->makePhpDocFunction('\\FOO', "/**\n * @since 8.0.1\n */");
        $stubs = $this->makeStubs([$constant], [$function]);

        $this->assertFalse(PhpDocVersionFormatCheck::forGlobalConstants()->run($stubs, '\\FOO', PhpVersions::LATEST->value)->hasFailures());
        $this->assertTrue((new PhpDocVersionFormatCheck())->run($stubs, '\\FOO', PhpVersions::LATEST->value)->hasFailures());
    }

    public function testDefaultInstanceDoesNotCheckConstants(): void
    {
        // Constants are checked only through forGlobalConstants(); the default lookup stays as it was.
        $constant = $this->makePhpDocConstant('\\FOO', "/**\n * @since 7.1.4\n */");

        $this->assertFalse((new PhpDocVersionFormatCheck())->run($this->makeStubs([$constant]), '\\FOO', PhpVersions::LATEST->value)->hasFailures());
    }

    public function testKnownProblemForGlobalConstantSkipsCheck(): void
    {
        KnownProblemsRegistry::reset();
        $provider = $this->createStub(\StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider::class);
        $provider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::GLOBAL_CONSTANT,
                entityId: '\\FOO',
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::PHPDOC_VERSION_FORMAT],
                versionRange: new PhpVersionRange(PhpVersions::EARLIEST, PhpVersions::LATEST),
                reason: 'test'
            ),
        ]);
        $registry = KnownProblemsRegistry::getInstance($provider);
        $constant = $this->makePhpDocConstant('\\FOO', "/**\n * @since 7.1.4\n */");

        $result = PhpDocVersionFormatCheck::forGlobalConstants($registry)->run($this->makeStubs([$constant]), '\\FOO', PhpVersions::LATEST->value);

        $this->assertFalse($result->hasFailures());
        $this->assertStringContainsString('skipped', $result->getSuccesses()[0]);
    }
}
