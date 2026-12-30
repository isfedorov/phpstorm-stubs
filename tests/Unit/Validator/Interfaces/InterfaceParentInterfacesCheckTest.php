<?php

namespace StubTests\Unit\Validator\Interfaces;

use StubTests\Framework\Model\PHPInterface;
use StubTests\Framework\Runner\PhpVersionRange;
use StubTests\Framework\Runner\PhpVersions;
use StubTests\Framework\Validator\Interfaces\InterfaceParentInterfacesCheck;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\ProblemDefinition;
use StubTests\Framework\Validator\KnownProblems\ProblemType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Services\EntityLookupService;
use StubTests\Unit\Validator\CheckTestCase;

class InterfaceParentInterfacesCheckTest extends CheckTestCase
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
     * Build an unresolved parent placeholder (getName() and getId() both set, but the
     * object is intentionally absent from the stubs collection passed to the check).
     * This simulates what ClassHierarchyResolver leaves when it cannot find the parent:
     * the placeholder retains its tentative Id but is never added to the stubs list.
     */
    private function makeUnresolvedParent(string $name): PHPInterface
    {
        $iface = new PHPInterface();
        $iface->setName($name);
        $iface->setId('\\' . $name);
        return $iface;
    }

    /**
     * The check under test, with reflection reduced to the given interfaces. Each entry maps an
     * interface id to its transitive parent ids, as ReflectionClass::getInterfaces() reports them.
     *
     * @param array<string, list<string>> $reflectionParents
     */
    private function check(array $reflectionParents, ?KnownProblemsRegistry $registry = null): InterfaceParentInterfacesCheck
    {
        $interfaces = [];
        foreach ($reflectionParents as $id => $parentIds) {
            $interfaces[] = $this->makeInterface($id, parentInterfaces: array_map(fn (string $parentId) => $this->makeInterface($parentId), $parentIds));
        }

        return new InterfaceParentInterfacesCheck($this->createMockReflectionProviderWithInterfaces($interfaces), $registry);
    }

    private function withRange(PHPInterface $interface, ?string $since = null, ?string $removed = null): PHPInterface
    {
        $metadata = $interface->initStubsMetadata();
        $metadata->setSinceVersion($since);
        $metadata->setRemovedVersion($removed);

        return $interface;
    }

    /**
     * @param list<PHPInterface> $interfaces
     */
    private function stubs(array $interfaces): \StubTests\Framework\Storage\StubDataQueryInterface
    {
        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn($interfaces);

        return $stubs;
    }

    // ── supports() ────────────────────────────────────────────────────────────

    public function testSupportsAllPhpVersions(): void
    {
        $check = $this->check([]);
        $this->assertTrue($check->supports(PhpVersions::EARLIEST->value));
        $this->assertTrue($check->supports(PhpVersions::PHP_7_0->value));
        $this->assertTrue($check->supports(PhpVersions::PHP_8_0->value));
        $this->assertTrue($check->supports(PhpVersions::LATEST->value));
    }

    // ── Interface not found in stubs ──────────────────────────────────────────

    public function testInterfaceNotFoundInStubsIsFailure(): void
    {
        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([]);

        $result = $this->check([])->run($stubs, '\MissingInterface', '8.0');

        $this->assertTrue($result->hasFailures());
        $this->assertStringContainsString('not found in stubs', $result->getFailures()['\MissingInterface']);
    }

    // ── No parent interfaces ──────────────────────────────────────────────────

    public function testInterfaceWithNoParentsSucceeds(): void
    {
        $iface = $this->makeInterface('\Countable');

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$iface]);

        $result = $this->check(['\\Countable' => []])->run($stubs, '\Countable', '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    // ── Resolved parent interfaces ────────────────────────────────────────────

    public function testInterfaceWithResolvedParentSucceeds(): void
    {
        // OuterIterator extends Iterator. Both are in stubs → parent is resolved.
        $iteratorStub = $this->makeInterface('\Iterator');
        $outerIteratorStub = $this->makeInterface('\OuterIterator', parentInterfaces: [$iteratorStub]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$outerIteratorStub, $iteratorStub]);

        $result = $this->check(['\\OuterIterator' => ['\\Iterator']])->run($stubs, '\OuterIterator', '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertEquals(1, $result->getSuccessCount());
    }

    public function testInterfaceWithMultipleResolvedParentsSucceeds(): void
    {
        $unitEnumStub = $this->makeInterface('\UnitEnum');
        $stringableStub = $this->makeInterface('\Stringable');
        $backedEnumStub = $this->makeInterface('\BackedEnum', parentInterfaces: [$unitEnumStub, $stringableStub]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$backedEnumStub, $unitEnumStub, $stringableStub]);

        $result = $this->check(['\\BackedEnum' => ['\\UnitEnum', '\\Stringable']])->run($stubs, '\BackedEnum', '8.1');

        $this->assertFalse($result->hasFailures());
    }

    // ── Missing parent interfaces ─────────────────────────────────────────────

    public function testMissingDirectParentIsFailure(): void
    {
        // OuterIterator's parent 'Iterator' was not found in stubs → unresolved placeholder.
        $missingParent = $this->makeUnresolvedParent('Iterator');
        $outerIteratorStub = $this->makeInterface('\OuterIterator', parentInterfaces: [$missingParent]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$outerIteratorStub]);

        $result = $this->check(['\\OuterIterator' => ['\\Iterator']])->run($stubs, '\OuterIterator', '8.0');

        $this->assertTrue($result->hasFailures());
        $failures = $result->getFailures();
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('Iterator', array_values($failures)[0]);
        $this->assertStringContainsString('not found in stubs', array_values($failures)[0]);
    }

    public function testMultipleMissingParentsAreEachReported(): void
    {
        $missingA = $this->makeUnresolvedParent('InterfaceA');
        $missingB = $this->makeUnresolvedParent('InterfaceB');
        $iface = $this->makeInterface('\MyInterface', parentInterfaces: [$missingA, $missingB]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$iface]);

        $result = $this->check(['\\MyInterface' => ['\\InterfaceA', '\\InterfaceB']])->run($stubs, '\MyInterface', '8.0');

        $this->assertTrue($result->hasFailures());
        $this->assertCount(2, $result->getFailures());
    }

    // ── Full hierarchy chain ──────────────────────────────────────────────────

    public function testMissingGrandparentIsReported(): void
    {
        // SeekableIterator → Iterator → Traversable (Traversable missing in stubs).
        $missingTraversable = $this->makeUnresolvedParent('Traversable');
        $iteratorStub = $this->makeInterface('\Iterator', parentInterfaces: [$missingTraversable]);
        $seekableStub = $this->makeInterface('\SeekableIterator', parentInterfaces: [$iteratorStub]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$seekableStub, $iteratorStub]);

        $result = $this->check(['\\SeekableIterator' => ['\\Iterator', '\\Traversable']])->run($stubs, '\SeekableIterator', '8.0');

        $this->assertTrue($result->hasFailures());
        $this->assertStringContainsString('Traversable', array_values($result->getFailures())[0]);
    }

    public function testAllAncestorsResolvedInDeepHierarchySucceeds(): void
    {
        // InterfaceC → InterfaceB → InterfaceA (all resolved)
        $ifaceA = $this->makeInterface('\InterfaceA');
        $ifaceB = $this->makeInterface('\InterfaceB', parentInterfaces: [$ifaceA]);
        $ifaceC = $this->makeInterface('\InterfaceC', parentInterfaces: [$ifaceB]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$ifaceC, $ifaceB, $ifaceA]);

        $result = $this->check(['\\InterfaceC' => ['\\InterfaceB', '\\InterfaceA']])->run($stubs, '\InterfaceC', '8.0');

        $this->assertFalse($result->hasFailures());
    }

    public function testMissingAncestorAtAnyDepthIsReported(): void
    {
        // InterfaceC → InterfaceB → InterfaceA (InterfaceA missing)
        $missingA = $this->makeUnresolvedParent('InterfaceA');
        $ifaceB = $this->makeInterface('\InterfaceB', parentInterfaces: [$missingA]);
        $ifaceC = $this->makeInterface('\InterfaceC', parentInterfaces: [$ifaceB]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$ifaceC, $ifaceB]);

        $result = $this->check(['\\InterfaceC' => ['\\InterfaceB', '\\InterfaceA']])->run($stubs, '\InterfaceC', '8.0');

        $this->assertTrue($result->hasFailures());
        $this->assertStringContainsString('InterfaceA', array_values($result->getFailures())[0]);
    }

    // ── Cycle guard ───────────────────────────────────────────────────────────

    public function testCyclicParentChainDoesNotCauseInfiniteLoop(): void
    {
        // IfaceA → IfaceB → IfaceA (cycle, both resolved)
        $ifaceA = $this->makeInterface('\IfaceA');
        $ifaceB = $this->makeInterface('\IfaceB', parentInterfaces: [$ifaceA]);
        $ifaceA->addParentInterface($ifaceB);  // cycle!

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$ifaceA, $ifaceB]);

        // Must complete without infinite recursion
        $result = $this->check(['\\IfaceA' => ['\\IfaceB']])->run($stubs, '\IfaceA', '8.0');

        $this->assertFalse($result->hasFailures());
    }

    // ── Missing parent name deduplication ─────────────────────────────────────

    public function testSameMissingParentReferencedTwiceIsReportedOnce(): void
    {
        // Both direct parents reference the same unresolved name
        $missingA1 = $this->makeUnresolvedParent('SharedParent');
        $missingA2 = $this->makeUnresolvedParent('SharedParent');
        $iface = $this->makeInterface('\MyInterface', parentInterfaces: [$missingA1, $missingA2]);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$iface]);

        $result = $this->check(['\\MyInterface' => ['\\SharedParent']])->run($stubs, '\MyInterface', '8.0');

        $this->assertTrue($result->hasFailures());
        // 'SharedParent' should only appear once in the failures list
        $allMessages = implode('', $result->getFailures());
        $this->assertEquals(1, substr_count($allMessages, 'SharedParent'));
    }

    // ── Comparison with reflection ────────────────────────────────────────────

    public function testInterfaceNotFoundInReflectionIsFailure(): void
    {
        $result = $this->check([])->run($this->stubs([$this->makeInterface('\Countable')]), '\Countable', '8.0');

        self::assertSame(['\Countable' => 'Interface \Countable not found in reflection data'], $result->getFailures());
    }

    public function testStubParentAbsentFromReflectionIsFailure(): void
    {
        // The wrong-stub example from the review: SeekableIterator does not extend Countable.
        $traversable = $this->makeInterface('\Traversable');
        $iterator = $this->makeInterface('\Iterator', parentInterfaces: [$traversable]);
        $countable = $this->makeInterface('\Countable');
        $seekable = $this->makeInterface('\SeekableIterator', parentInterfaces: [$iterator, $countable]);

        $result = $this->check(['\SeekableIterator' => ['\Iterator', '\Traversable']])
            ->run($this->stubs([$seekable, $iterator, $traversable, $countable]), '\SeekableIterator', '8.0');

        self::assertSame(1, $result->getFailureCount());
        $message = $result->getFailures()['\SeekableIterator:reflection'];
        self::assertStringContainsString('parent interfaces differ from PHP 8.0', $message);
        self::assertStringContainsString('reflection does not have: \Countable', $message);
        self::assertStringNotContainsString('the stubs do not declare', $message);
    }

    public function testReflectionParentMissingFromStubsIsFailure(): void
    {
        $traversable = $this->makeInterface('\Traversable');
        $iterator = $this->makeInterface('\Iterator', parentInterfaces: [$traversable]);
        $seekable = $this->makeInterface('\SeekableIterator');

        $result = $this->check(['\SeekableIterator' => ['\Iterator', '\Traversable']])
            ->run($this->stubs([$seekable, $iterator, $traversable]), '\SeekableIterator', '8.0');

        self::assertSame(1, $result->getFailureCount());
        $message = $result->getFailures()['\SeekableIterator:reflection'];
        self::assertStringContainsString('the stubs do not declare, directly or inherited: \Iterator, \Traversable', $message);
        self::assertStringNotContainsString('reflection does not have', $message);
    }

    public function testInheritedParentsAreComparedTransitively(): void
    {
        // Reflection lists Traversable too, although SeekableIterator only extends Iterator.
        $traversable = $this->makeInterface('\Traversable');
        $iterator = $this->makeInterface('\Iterator', parentInterfaces: [$traversable]);
        $seekable = $this->makeInterface('\SeekableIterator', parentInterfaces: [$iterator]);
        $stubs = $this->stubs([$seekable, $iterator, $traversable]);

        $matching = $this->check(['\SeekableIterator' => ['\Iterator', '\Traversable']])->run($stubs, '\SeekableIterator', '8.0');
        self::assertFalse($matching->hasFailures());
        self::assertSame(1, $matching->getSuccessCount());

        $directOnly = $this->check(['\SeekableIterator' => ['\Iterator']])->run($stubs, '\SeekableIterator', '8.0');
        self::assertStringContainsString('reflection does not have: \Traversable', $directOnly->getFailures()['\SeekableIterator:reflection']);
    }

    public function testParentUnavailableInTheVersionIsDropped(): void
    {
        // `Throwable extends Stringable`, and Stringable is @since 8.0.
        $stringable = $this->withRange($this->makeInterface('\Stringable'), since: '8.0');
        $throwable = $this->makeInterface('\Throwable', parentInterfaces: [$stringable]);
        $stubs = $this->stubs([$throwable, $stringable]);

        self::assertFalse($this->check(['\Throwable' => []])->run($stubs, '\Throwable', '7.4')->hasFailures());
        self::assertFalse($this->check(['\Throwable' => ['\Stringable']])->run($stubs, '\Throwable', '8.0')->hasFailures());

        $missingAt80 = $this->check(['\Throwable' => []])->run($stubs, '\Throwable', '8.0');
        self::assertStringContainsString('reflection does not have: \Stringable', $missingAt80->getFailures()['\Throwable:reflection']);
    }

    public function testPhpStormOnlyParentIsIgnored(): void
    {
        // The stubs write `Traversable extends iterable`; ClassHierarchyResolver links it to the
        // PhpStorm-only \iterable stub, which reflection never reports.
        $iterable = $this->makeInterface('\iterable');
        $traversable = $this->makeInterface('\Traversable', parentInterfaces: [$iterable]);

        $result = $this->check(['\Traversable' => []])->run($this->stubs([$traversable, $iterable]), '\Traversable', '8.0');

        self::assertFalse($result->hasFailures());
        self::assertSame(['\iterable', '\IntBackedEnum', '\StringBackedEnum'], InterfaceParentInterfacesCheck::PHPSTORM_ONLY_INTERFACES);
    }

    public function testOnlyTheDeclarationAvailableInTheVersionIsFollowed(): void
    {
        $a = $this->makeInterface('\A');
        $b = $this->makeInterface('\B');
        $before = $this->withRange($this->makeInterface('\Foo', parentInterfaces: [$a]), removed: '8.0');
        $after = $this->withRange($this->makeInterface('\Foo', parentInterfaces: [$b]), since: '8.0');
        $stubs = $this->stubs([$before, $after, $a, $b]);

        self::assertFalse($this->check(['\Foo' => ['\A']])->run($stubs, '\Foo', '7.4')->hasFailures());
        self::assertFalse($this->check(['\Foo' => ['\B']])->run($stubs, '\Foo', '8.0')->hasFailures());

        $message = $this->check(['\Foo' => ['\A']])->run($stubs, '\Foo', '8.0')->getFailures()['\Foo:reflection'];
        self::assertStringContainsString('the stubs do not declare, directly or inherited: \A', $message);
        self::assertStringContainsString('reflection does not have: \B', $message);
    }

    public function testUnresolvedParentIsReportedOnceNotAlsoAsAReflectionMismatch(): void
    {
        // The parent is declared but not in the stubs: part 1 reports it; it still counts as
        // declared, so the reflection comparison stays quiet.
        $outer = $this->makeInterface('\OuterIterator', parentInterfaces: [$this->makeUnresolvedParent('Iterator')]);

        $result = $this->check(['\OuterIterator' => ['\Iterator']])->run($this->stubs([$outer]), '\OuterIterator', '8.0');

        self::assertSame(['\OuterIterator:parent:Iterator'], array_keys($result->getFailures()));
    }

    public function testMissingParentInAnyDeclarationOfASplitInterfaceIsReported(): void
    {
        // The lookup by id returns the last declaration; the unknown parent is on the other one.
        // Reflection has the parent, so only part 1 can see that the stubs lack it.
        $before = $this->withRange($this->makeInterface('\Foo', parentInterfaces: [$this->makeUnresolvedParent('Gone')]), removed: '8.0');
        $after = $this->withRange($this->makeInterface('\Foo'), since: '8.0');
        $stubs = $this->stubs([$before, $after]);

        self::assertSame(['\Foo:parent:Gone'], array_keys($this->check(['\Foo' => ['\Gone']])->run($stubs, '\Foo', '7.4')->getFailures()));
        // Part 1 judges the stub text, not a version.
        self::assertSame(['\Foo:parent:Gone'], array_keys($this->check(['\Foo' => []])->run($stubs, '\Foo', '8.0')->getFailures()));
    }

    public function testMissingAncestorInAnyDeclarationOfAParentIsReported(): void
    {
        $parentBefore = $this->withRange($this->makeInterface('\P', parentInterfaces: [$this->makeUnresolvedParent('Gone')]), removed: '8.0');
        $parentAfter = $this->withRange($this->makeInterface('\P'), since: '8.0');
        $foo = $this->makeInterface('\Foo', parentInterfaces: [$parentAfter]);

        $result = $this->check(['\Foo' => ['\P', '\Gone']])->run($this->stubs([$foo, $parentBefore, $parentAfter]), '\Foo', '7.4');

        self::assertSame(['\Foo:parent:Gone'], array_keys($result->getFailures()));
    }

    // ── Known problems ────────────────────────────────────────────────────────

    public function testInterfaceLevelKnownProblemSkipsCheck(): void
    {
        $interfaceId = '\SpecialInterface';
        $missingParent = $this->makeUnresolvedParent('MissingParent');
        $iface = $this->makeInterface($interfaceId, parentInterfaces: [$missingParent]);

        $knownProblemsProvider = $this->createStub(\StubTests\Framework\Validator\KnownProblems\KnownProblemsProvider::class);
        $knownProblemsProvider->method('getProblems')->willReturn([
            new ProblemDefinition(
                entityType: EntityType::INTERFACE_TYPE,
                entityId: $interfaceId,
                type: ProblemType::INTERNAL_IMPLEMENTATION,
                affectedChecks: [CheckType::INTERFACE_PARENT_INTERFACES],
                versionRange: new PhpVersionRange(PhpVersions::EARLIEST, PhpVersions::LATEST),
                reason: 'Interface-level skip'
            ),
        ]);

        KnownProblemsRegistry::reset();
        $registry = KnownProblemsRegistry::getInstance($knownProblemsProvider);

        $stubs = $this->createMockStorageManager();
        $stubs->method('getInterfaces')->willReturn([$iface]);

        $result = $this->check([], $registry)->run($stubs, $interfaceId, '8.0');

        $this->assertFalse($result->hasFailures());
        $this->assertStringContainsString('skipped', $result->getSuccesses()[0]);
        $this->assertStringContainsString('Interface-level skip', $result->getSuccesses()[0]);
    }
}
