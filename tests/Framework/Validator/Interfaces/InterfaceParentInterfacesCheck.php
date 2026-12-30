<?php

namespace StubTests\Framework\Validator\Interfaces;

use StubTests\Framework\Model\PHPInterface;
use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\AbstractClassCheck;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\LookupKind;
use StubTests\Framework\Validator\Contracts\ReflectionProviderInterface;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Services\DeclarationAvailabilityService;

/**
 * Validates an interface's parent interfaces, in two parts.
 *
 * 1. Stubs self-consistency: every parent in the stub interface's full ancestry chain is itself
 *    declared in the stubs. After ClassHierarchyResolver, a resolved parent is the actual
 *    PHPInterface from the stubs; an unresolved one keeps its tentative Id and is absent from the
 *    stubs collection. The whole tree is walked, through every declaration of each interface
 *    whatever its version range, so a missing ancestor at any depth and in any declaration of a
 *    version-split interface is reported.
 *
 * 2. Comparison with reflection: the stub's transitive parent set must equal reflection's, in
 *    both directions. ReflectionClass::getInterfaces() on an interface returns the transitive
 *    ancestor set, while the stubs record only the direct `extends` list, so the stub side is
 *    expanded through the stubs before comparing. When the stub set is built:
 *    - only declarations available in the PHP version are followed (an interface can be split
 *      into several declarations with different `extends` clauses);
 *    - a parent whose stub declarations are all unavailable in the version is dropped: the stubs
 *      cannot make an `extends` clause version-dependent, so `Throwable extends Stringable` is
 *      read as "from Stringable's @since on";
 *    - the PhpStorm-only interfaces in PHPSTORM_ONLY_INTERFACES are dropped, since they never
 *      exist at runtime;
 *    - a parent that is not in the stubs at all still counts as declared (part 1 reports it).
 *
 * If the interface itself is not found in the stubs, or in reflection, the check fails,
 * consistent with all other interface checks (InterfaceExistsCheck is the canonical reporter,
 * but redundant failures are acceptable).
 *
 * Known problems are supported at interface level:
 * - EntityType::INTERFACE_TYPE + interfaceId + 'InterfaceParentInterfacesCheck'
 *   → skips the check entirely for the named interface.
 */
class InterfaceParentInterfacesCheck extends AbstractClassCheck
{
    /**
     * Interfaces that exist only for PhpStorm (see the 'ide-helper-interfaces' known problem in
     * DefaultKnownProblemsProvider): `iterable` models the pseudo-type that Traversable extends,
     * and IntBackedEnum/StringBackedEnum type the backing value of enum cases.
     */
    public const PHPSTORM_ONLY_INTERFACES = ['\\iterable', '\\IntBackedEnum', '\\StringBackedEnum'];
    private DeclarationAvailabilityService $availability;

    public function __construct(
        ?ReflectionProviderInterface $reflectionProvider = null,
        ?KnownProblemsRegistry $knownProblemsRegistry = null,
        ?DeclarationAvailabilityService $availability = null
    ) {
        parent::__construct(reflectionProvider: $reflectionProvider, knownProblemsRegistry: $knownProblemsRegistry);
        $this->availability = $availability ?? new DeclarationAvailabilityService();
    }

    public function supports(string $phpVersion): bool
    {
        return true;
    }

    public function run(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): CheckResultSet
    {
        $results = new CheckResultSet();

        if ($this->skipWithKnownProblem($results, EntityType::INTERFACE_TYPE->value, $entityId, CheckType::INTERFACE_PARENT_INTERFACES, $phpVersion)) {
            return $results;
        }

        $stubInterface = $this->findInterfaceById($stubs, $entityId);
        if ($stubInterface === null) {
            $results->addFailure($entityId, "Interface {$entityId} not found in stubs");
            return $results;
        }

        foreach ($this->collectMissingParents($stubs, $entityId) as $parentName) {
            $results->addFailure(
                $entityId . ':parent:' . $parentName,
                "Interface {$entityId}: parent interface '{$parentName}' is declared in stubs hierarchy but not found in stubs"
            );
        }

        $reflectionInterface = $this->findInterfaceById($this->reflectionProvider->getReflection($phpVersion), $entityId);
        if ($reflectionInterface === null) {
            $results->addFailure($entityId, "Interface {$entityId} not found in reflection data");
            return $results;
        }

        $reflectionParents = [];
        foreach ($reflectionInterface->getParentInterfaces() as $parent) {
            $parentId = self::normalizeId($parent->getId() ?? $parent->getName());
            if ($parentId !== null) {
                $reflectionParents[$parentId] = true;
            }
        }
        $stubParents = $this->collectStubParents($stubs, self::normalizeId($entityId) ?? $entityId, $phpVersion);

        $notInStubs = array_keys(array_diff_key($reflectionParents, $stubParents));
        $notInReflection = array_keys(array_diff_key($stubParents, $reflectionParents));
        sort($notInStubs);
        sort($notInReflection);

        $problems = [];
        if ($notInStubs !== []) {
            $problems[] = 'reflection has parent interface(s) the stubs do not declare, directly or inherited: '
                . implode(', ', $notInStubs);
        }
        if ($notInReflection !== []) {
            $problems[] = 'stubs declare parent interface(s), directly or inherited, that reflection does not have: '
                . implode(', ', $notInReflection);
        }
        if ($problems !== []) {
            $results->addFailure(
                $entityId . ':reflection',
                "Interface {$entityId} parent interfaces differ from PHP {$phpVersion}: " . implode('; ', $problems)
            );
        }

        if (!$results->hasFailures()) {
            $results->addSuccess($entityId);
        }

        return $results;
    }

    /**
     * Names of the parents in the stub ancestry of $rootId that are not declared in the stubs
     * (de-duplicated, in discovery order).
     *
     * Every declaration of each visited interface is followed, so a version-split interface whose
     * other declaration names an unknown parent is not missed. After ClassHierarchyResolver, a
     * resolved parent is in the stubs collection (findInterfaceById finds it); an unresolved one
     * keeps its tentative Id and is absent from it.
     *
     * @return list<string>
     */
    private function collectMissingParents(StubDataQueryInterface $stubs, string $rootId): array
    {
        $missing = [];
        $queue = [$rootId];
        $visited = [$rootId => true];
        while ($queue !== []) {
            $nodeId = array_shift($queue);
            foreach ($this->entityLookup->findAllById($stubs, LookupKind::INTERFACE_TYPE, $nodeId) as $declaration) {
                if (!$declaration instanceof PHPInterface) {
                    continue;
                }
                foreach ($declaration->getParentInterfaces() as $parent) {
                    $parentId = $parent->getId();
                    if ($parentId === null || $this->findInterfaceById($stubs, $parentId) === null) {
                        $parentName = $parent->getName() ?? ltrim((string)$parentId, '\\');
                        if ($parentName !== '' && !in_array($parentName, $missing, true)) {
                            $missing[] = $parentName;
                        }
                    } elseif (!isset($visited[$parentId])) {
                        $visited[$parentId] = true;
                        $queue[] = $parentId;
                    }
                }
            }
        }

        return $missing;
    }

    /**
     * The transitive parent set the stubs claim for $rootId in $phpVersion, keyed by normalized id.
     *
     * The root's own declarations are those available in the version; if none is (a version-range
     * defect that EntityExistsCheck reports), all of them are used so the parents are still judged.
     *
     * @return array<string, true>
     */
    private function collectStubParents(StubDataQueryInterface $stubs, string $rootId, string $phpVersion): array
    {
        $parents = [];
        $queue = [$rootId];
        $expanded = [$rootId => true];

        while ($queue !== []) {
            $nodeId = array_shift($queue);
            $declarations = $this->entityLookup->findAllById($stubs, LookupKind::INTERFACE_TYPE, $nodeId);
            $available = $this->availableIn($declarations, $phpVersion);
            if ($available === [] && $nodeId === $rootId) {
                $available = $declarations;
            }

            foreach ($available as $declaration) {
                foreach ($declaration->getParentInterfaces() as $parent) {
                    $parentId = self::normalizeId($parent->getId() ?? $parent->getName());
                    if ($parentId === null || $parentId === $rootId || in_array($parentId, self::PHPSTORM_ONLY_INTERFACES, true)) {
                        continue;
                    }
                    $parentDeclarations = $this->entityLookup->findAllById($stubs, LookupKind::INTERFACE_TYPE, $parentId);
                    if ($parentDeclarations !== [] && !$this->availability->isAvailableIn($parentDeclarations, $phpVersion)) {
                        continue;
                    }
                    $parents[$parentId] = true;
                    if (!isset($expanded[$parentId])) {
                        $expanded[$parentId] = true;
                        $queue[] = $parentId;
                    }
                }
            }
        }

        return $parents;
    }

    /**
     * @param list<PHPInterface> $declarations
     * @return list<PHPInterface>
     */
    private function availableIn(array $declarations, string $phpVersion): array
    {
        return array_values(array_filter(
            $declarations,
            fn (PHPInterface $declaration): bool => $this->availability->isAvailableIn([$declaration], $phpVersion)
        ));
    }

    private static function normalizeId(?string $id): ?string
    {
        if ($id === null || ltrim($id, '\\') === '') {
            return null;
        }

        return '\\' . ltrim($id, '\\');
    }
}
