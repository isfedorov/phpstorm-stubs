<?php

namespace StubTests\Unit\Validator\Classes;

use StubTests\Framework\Model\PHPInterface;
use StubTests\Framework\Validator\Classes\ClassInterfacesCheck;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Services\EntityLookupService;
use StubTests\Unit\Validator\CheckTestCase;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\ProblemDefinition;
use StubTests\Framework\Validator\KnownProblems\ProblemType;
use StubTests\Framework\Runner\PhpVersionRange;
use StubTests\Framework\Runner\PhpVersions;

class ClassInterfacesCheckTest extends CheckTestCase
{
    private ClassInterfacesCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        KnownProblemsRegistry::reset();
        EntityLookupService::clearIndexCache();
        $this->check = new ClassInterfacesCheck();
    }

    protected function tearDown(): void
    {
        KnownProblemsRegistry::reset();
        parent::tearDown();
    }

    /**
     * Build a linked PHPInterface with the given id (e.g. '\Throwable').
     * getName() returns the short name extracted from the id.
     */
    private function makeLinkedInterface(string $id): PHPInterface
    {
        $parts = explode('\\', ltrim($id, '\\'));
        $shortName = array_pop($parts);
        $ns = empty($parts) ? '\\' : '\\' . implode('\\', $parts);

        $iface = new PHPInterface();
        $iface->setId($id);
        $iface->setName($shortName);
        $iface->setNamespace($ns);
        return $iface;
    }

    public function testSupportsAllPhpVersions(): void
    {
        $this->assertTrue($this->check->supports(PhpVersions::EARLIEST->value));
        $this->assertTrue($this->check->supports(PhpVersions::PHP_7_0->value));
        $this->assertTrue($this->check->supports(PhpVersions::PHP_8_0->value));
        $this->assertTrue($this->check->supports(PhpVersions::LATEST->value));
    }

    public function testClassWithNoInterfacesOnBothSides(): void
    {
        $className = '\MyClass';

        $reflectionClass = $this->createMockClassWithProperties($className);
        $stubClass = $this->createMockClassWithProperties($className);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    public function testClassWithMatchingInterfaces(): void
    {
        $className = '\Exception';
        $throwable = $this->makeLinkedInterface('\Throwable');

        // Reflection: Exception implements Throwable (all interfaces, no parent)
        $reflectionClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [$throwable]);

        // Stubs: Exception declares implements Throwable
        $stubThrowable = $this->makeLinkedInterface('\Throwable');
        $stubClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [$stubThrowable]);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '7.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    public function testStubsDeclareSpuriousInterface(): void
    {
        // Stubs declare an interface that reflection does not report at all
        $className = '\MyClass';
        $reflectionClass = $this->createMockClassWithProperties($className);

        $stubFakeIface = $this->makeLinkedInterface('\FakeInterface');
        $stubClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [$stubFakeIface]);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey($className, $failures);
        $this->assertStringContainsString('stubs declare interface(s) not in reflection', $failures[$className]);
        $this->assertStringContainsString('FakeInterface', $failures[$className]);
    }

    public function testTransitiveInterfaceFromReflectionDoesNotCauseFalsePositive(): void
    {
        // PHP reflection getInterfaces() returns ALL interfaces including transitive ones.
        // Generator declares `implements Iterator`, and Iterator extends Traversable in the stubs,
        // so reflection's [Iterator, Traversable] is matched: Traversable is reachable, and the
        // stub does not have to repeat it in its own `implements` clause.
        $className = '\Generator';
        $reflectionClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [
            $this->makeLinkedInterface('\Iterator'),
            $this->makeLinkedInterface('\Traversable'),
        ]);

        $stubTraversable = $this->makeLinkedInterface('\Traversable');
        $stubIterator = $this->makeInterface('\Iterator', parentInterfaces: [$stubTraversable]);
        $stubClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [$stubIterator]);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);
        $stubsManager->method('getInterfaces')->willReturn([$stubIterator, $stubTraversable]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    // ── Reflection → stubs ────────────────────────────────────────────────────

    /**
     * @param array<string, list<string>> $reflectionInterfaces class id => every interface reflection reports
     * @param list<\StubTests\Framework\Model\BasePHPElement> $stubClasses
     * @param list<PHPInterface> $stubInterfaces
     */
    private function runBothWays(array $reflectionInterfaces, array $stubClasses, array $stubInterfaces, string $classId, string $phpVersion): \StubTests\Framework\Validator\Contracts\CheckResultSet
    {
        $reflectionClasses = [];
        foreach ($reflectionInterfaces as $id => $interfaceIds) {
            $reflectionClasses[] = $this->makeClass($id, interfaces: array_map(fn (string $i) => $this->makeLinkedInterface($i), $interfaceIds));
        }
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn($stubClasses);
        $stubsManager->method('getInterfaces')->willReturn($stubInterfaces);

        return (new ClassInterfacesCheck($this->createMockReflectionProvider([], $reflectionClasses)))->run($stubsManager, $classId, $phpVersion);
    }

    public function testInterfaceAddedByANewPhpVersionButMissingFromStubIsFailure(): void
    {
        // The realistic case: PHP 8.0 made DatePeriod implement IteratorAggregate; a stub that
        // still declares only Traversable must fail, which the stubs→reflection direction misses.
        $traversable = $this->makeLinkedInterface('\Traversable');
        $stub = $this->makeClass('\DatePeriod', interfaces: [$traversable]);

        $result = $this->runBothWays(['\DatePeriod' => ['\IteratorAggregate', '\Traversable']], [$stub], [$traversable], '\DatePeriod', '8.0');

        $this->assertSame(1, $result->getFailureCount());
        $message = $result->getFailures()['\DatePeriod'];
        $this->assertStringContainsString('the stubs do not declare, directly or through a parent class or interface: IteratorAggregate', $message);
        $this->assertStringNotContainsString('not in reflection', $message);
    }

    public function testInterfacesInheritedFromParentClassesAreReachable(): void
    {
        // RuntimeException → Exception implements Throwable (Throwable extends Stringable).
        $stringable = $this->makeLinkedInterface('\Stringable');
        $throwable = $this->makeInterface('\Throwable', parentInterfaces: [$stringable]);
        $exception = $this->makeClass('\Exception', interfaces: [$throwable]);
        $runtime = $this->makeClass('\RuntimeException', parentClass: $exception);
        $stubClasses = [$runtime, $exception];

        $passes = $this->runBothWays(['\RuntimeException' => ['\Throwable', '\Stringable']], $stubClasses, [$throwable, $stringable], '\RuntimeException', '8.0');
        $this->assertFalse($passes->hasFailures());

        // Without the parent class in the stubs, nothing is inherited.
        $orphan = $this->runBothWays(['\RuntimeException' => ['\Throwable', '\Stringable']], [$runtime], [$throwable, $stringable], '\RuntimeException', '8.0');
        $this->assertStringContainsString('do not declare, directly or through a parent class or interface: Stringable, Throwable', $orphan->getFailures()['\RuntimeException']);
    }

    public function testAncestorsAreFollowedWhateverTheirVersionRange(): void
    {
        // ParseError extends CompileError (@since 7.3) extends Error implements Throwable. In 7.0
        // reflection still reports Throwable for ParseError, and the stubs cannot say otherwise.
        $throwable = $this->makeLinkedInterface('\Throwable');
        $error = $this->makeClass('\Error', interfaces: [$throwable]);
        $compileError = $this->makeClass('\CompileError', parentClass: $error);
        $compileError->initStubsMetadata()->setSinceVersion('7.3');
        $parseError = $this->makeClass('\ParseError', parentClass: $compileError);

        $result = $this->runBothWays(['\ParseError' => ['\Throwable']], [$parseError, $compileError, $error], [$throwable], '\ParseError', '7.0');

        $this->assertFalse($result->hasFailures());
    }

    public function testOnlyTheOwnDeclarationAvailableInTheVersionIsFollowed(): void
    {
        $countable = $this->makeLinkedInterface('\Countable');
        $before = $this->makeClass('\Foo');
        $before->initStubsMetadata()->setRemovedVersion('8.0');
        $after = $this->makeClass('\Foo', interfaces: [$countable]);
        $after->initStubsMetadata()->setSinceVersion('8.0');

        // 7.4: only the declaration without Countable is valid, so reflection's Countable is missing.
        $result = $this->runBothWays(['\Foo' => ['\Countable']], [$before, $after], [$countable], '\Foo', '7.4');
        $this->assertStringContainsString('do not declare, directly or through a parent class or interface: Countable', $result->getFailures()['\Foo']);

        $this->assertFalse($this->runBothWays(['\Foo' => ['\Countable']], [$before, $after], [$countable], '\Foo', '8.0')->hasFailures());
    }

    public function testOwnDeclarationsOutsideTheVersionAreStillJudged(): void
    {
        // A @since that is too late is EntityExistsCheck's failure to report. This check still
        // follows the declaration, rather than reporting every interface as missing.
        $countable = $this->makeLinkedInterface('\Countable');
        $stub = $this->makeClass('\Foo', interfaces: [$countable]);
        $stub->initStubsMetadata()->setSinceVersion('8.0');

        $this->assertFalse($this->runBothWays(['\Foo' => ['\Countable']], [$stub], [$countable], '\Foo', '7.4')->hasFailures());
    }

    public function testDeclaredInterfacesAreTakenFromTheDeclarationAvailableInTheVersion(): void
    {
        // The lookup by id returns the last declaration; each fixture puts the declaration that
        // does not apply in 7.4 last, so judging that one gives the wrong answer.
        $countable = $this->makeLinkedInterface('\Countable');
        $before = $this->makeClass('\Foo');
        $before->initStubsMetadata()->setRemovedVersion('8.0');
        $after = $this->makeClass('\Foo', interfaces: [$countable]);
        $after->initStubsMetadata()->setSinceVersion('8.0');

        // No false failure: Countable is declared only from 8.0 on.
        $this->assertFalse($this->runBothWays(['\Foo' => []], [$before, $after], [$countable], '\Foo', '7.4')->hasFailures());

        // No missed error: the 7.4 declaration claims an interface reflection does not have.
        $fake = $this->makeLinkedInterface('\FakeInterface');
        $wrongBefore = $this->makeClass('\Foo', interfaces: [$fake]);
        $wrongBefore->initStubsMetadata()->setRemovedVersion('8.0');
        $cleanAfter = $this->makeClass('\Foo');
        $cleanAfter->initStubsMetadata()->setSinceVersion('8.0');

        $result = $this->runBothWays(['\Foo' => []], [$wrongBefore, $cleanAfter], [], '\Foo', '7.4');
        $this->assertStringContainsString('stubs declare interface(s) not in reflection: FakeInterface', $result->getFailures()['\Foo']);
        $this->assertFalse($this->runBothWays(['\Foo' => []], [$wrongBefore, $cleanAfter], [], '\Foo', '8.0')->hasFailures());
    }

    public function testBothDirectionsAreReportedTogether(): void
    {
        $fake = $this->makeLinkedInterface('\FakeInterface');
        $stub = $this->makeClass('\MyClass', interfaces: [$fake]);

        $result = $this->runBothWays(['\MyClass' => ['\Countable']], [$stub], [], '\MyClass', '8.0');

        $message = $result->getFailures()['\MyClass'];
        $this->assertStringContainsString('stubs declare interface(s) not in reflection: FakeInterface', $message);
        $this->assertStringContainsString('do not declare, directly or through a parent class or interface: Countable', $message);
    }

    public function testClassWithMultipleMatchingInterfaces(): void
    {
        $className = '\ArrayObject';
        $interfaces = [
            $this->makeLinkedInterface('\IteratorAggregate'),
            $this->makeLinkedInterface('\ArrayAccess'),
            $this->makeLinkedInterface('\Serializable'),
            $this->makeLinkedInterface('\Countable'),
        ];

        // Reflection reports same 4 interfaces (no parent class, so all are "direct")
        $reflectionClass = $this->createMockClassWithProperties($className, null, null, null, [], null, $interfaces);

        $stubInterfaces = [
            $this->makeLinkedInterface('\IteratorAggregate'),
            $this->makeLinkedInterface('\ArrayAccess'),
            $this->makeLinkedInterface('\Serializable'),
            $this->makeLinkedInterface('\Countable'),
        ];
        $stubClass = $this->createMockClassWithProperties($className, null, null, null, [], null, $stubInterfaces);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    public function testClassNotFoundInReflection(): void
    {
        $className = '\MissingClass';
        $stubClass = $this->createMockClassWithProperties($className);

        $reflectionProvider = $this->createMockReflectionProvider([], []);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey($className, $failures);
        $this->assertStringContainsString('not found in reflection data', $failures[$className]);
    }

    public function testClassNotFoundInStubs(): void
    {
        $className = '\MissingClass';
        $reflectionClass = $this->createMockClassWithProperties($className);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertArrayHasKey($className, $failures);
        $this->assertStringContainsString('not found in stubs', $failures[$className]);
    }

    public function testKnownProblemSkipsValidation(): void
    {
        $className = '\SpecialClass';
        $throwable = $this->makeLinkedInterface('\Throwable');

        $reflectionClass = $this->createMockClassWithProperties($className, null, null, null, [], null, [$throwable]);
        $stubClass = $this->createMockClassWithProperties($className); // missing Throwable, but skipped

        $knownProblemsProvider = $this->createStub(\StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider::class);
        $knownProblemsProvider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::CLASS_TYPE,
                entityId: $className,
                type: ProblemType::OVERLOADED_SIGNATURE,
                affectedChecks: [CheckType::CLASS_INTERFACES],
                versionRange: new PhpVersionRange(PhpVersions::EARLIEST, PhpVersions::LATEST),
                reason: 'Known interface issue'
            ),
        ]);

        KnownProblemsRegistry::reset();
        $registry = KnownProblemsRegistry::getInstance($knownProblemsProvider);

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider, $registry);
        $result = $check->run($stubsManager, $className, '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
        $successes = $result->getSuccesses();
        $this->assertStringContainsString('skipped', $successes[0]);
        $this->assertStringContainsString('Known interface issue', $successes[0]);
    }

    public function testLinkedInterfacesFqnsUsedForComparison(): void
    {
        // When ClassHierarchyResolver links interface objects, getId() returns the full FQN
        // with a leading backslash (e.g. '\Random\RandomEngine'). Both reflection and stubs
        // sides must normalize using ltrim(getId(), '\\') so they compare equal.
        $className = '\Random\Randomizer';

        $reflectionIface = new PHPInterface();
        $reflectionIface->setName('RandomEngine');          // short name (as getName() returns after linking)
        $reflectionIface->setId('\Random\RandomEngine');     // full id

        $reflectionClass = $this->createMockClassWithProperties(
            $className,
            null,
            null,
            null,
            [],
            null,
            [$reflectionIface]
        );

        $stubIface = new PHPInterface();
        $stubIface->setName('RandomEngine');
        $stubIface->setId('\Random\RandomEngine');

        $stubClass = $this->createMockClassWithProperties(
            $className,
            null,
            null,
            null,
            [],
            null,
            [$stubIface]
        );

        $reflectionProvider = $this->createMockReflectionProvider([], [$reflectionClass]);
        $stubsManager = $this->createMockStorageManager();
        $stubsManager->method('getClasses')->willReturn([$stubClass]);

        $check = new ClassInterfacesCheck($reflectionProvider);
        $result = $check->run($stubsManager, $className, '8.2');

        // Both sides normalize to 'Random\RandomEngine', so they match
        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }
}
