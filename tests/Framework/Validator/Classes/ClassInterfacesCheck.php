<?php

namespace StubTests\Framework\Validator\Classes;

use StubTests\Framework\Model\BasePHPElement;
use StubTests\Framework\Model\PHPClass;
use StubTests\Framework\Model\PHPClassLikeObject;
use StubTests\Framework\Model\PHPInterface;
use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\AbstractClassCheck;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\EntityTypeConfig;
use StubTests\Framework\Validator\Contracts\LookupKind;
use StubTests\Framework\Validator\Contracts\ReflectionProviderInterface;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\Services\ClassInterfaceFqnsExtractor;
use StubTests\Framework\Validator\Services\DeclarationAvailabilityService;

/**
 * Validates a class's (or enum's) interfaces against reflection, in both directions.
 *
 * PHP reflection reports ALL interfaces, including those inherited through parent classes and
 * interface inheritance; stubs declare only what an entity's own `implements` clause adds.
 *
 * - Stubs → reflection: every interface the stub declares directly must be in reflection's list.
 *   For a version-split entity, the declarations available in the PHP version are judged.
 * - Reflection → stubs: every interface reflection reports must be reachable from the stub, through
 *   its own `implements`, its parent classes and their interfaces' `extends` chains. This is what
 *   catches a PHP version that adds an interface to an existing class (as 8.0 did with Stringable
 *   and IteratorAggregate) while the stub stays unchanged.
 *
 * In both directions the entity's own declarations are those available in the PHP version (all
 * of them if none is, a defect EntityExistsCheck reports). Ancestors are followed
 * through every declaration, whatever its version range: the stubs cannot make `extends` or
 * `implements` version-dependent (ParseError extends CompileError, which is @since 7.3, but
 * ParseError still inherits Throwable through Error in 7.0–7.2). An ancestor absent from the stubs
 * still contributes its own id, but cannot be followed further.
 *
 * Entity-agnostic: reused for classes and enums via EntityTypeConfig. The check
 * always reports the name 'ClassInterfacesCheck', so known problems for enums are
 * keyed by (ENUM_TYPE, ClassInterfacesCheck) — the entity variant is distinguished
 * by the EntityType of the known problem, not by a separate check name.
 */
class ClassInterfacesCheck extends AbstractClassCheck
{
    private ClassInterfaceFqnsExtractor $fqnsExtractor;
    private DeclarationAvailabilityService $availability;

    public function __construct(
        ?ReflectionProviderInterface $reflectionProvider = null,
        ?KnownProblemsRegistry $knownProblemsRegistry = null,
        ?ClassInterfaceFqnsExtractor $fqnsExtractor = null,
        ?EntityTypeConfig $entityTypeConfig = null,
        ?DeclarationAvailabilityService $availability = null
    ) {
        parent::__construct(
            reflectionProvider: $reflectionProvider,
            knownProblemsRegistry: $knownProblemsRegistry,
            entityTypeConfig: $entityTypeConfig
        );
        $this->fqnsExtractor = $fqnsExtractor ?? new ClassInterfaceFqnsExtractor();
        $this->availability = $availability ?? new DeclarationAvailabilityService();
    }

    public function supports(string $phpVersion): bool
    {
        return true;
    }

    public function run(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): CheckResultSet
    {
        $results = new CheckResultSet();

        if ($this->skipWithKnownProblem($results, $this->getEntityType(), $entityId, CheckType::CLASS_INTERFACES, $phpVersion)) {
            return $results;
        }

        $reflection = $this->reflectionProvider->getReflection($phpVersion);
        $label = $this->getEntityLabel();

        $reflectionEntity = $this->lookupEntityById($reflection, $entityId);
        if ($reflectionEntity === null) {
            $results->addFailure($entityId, "{$label} {$entityId} not found in reflection data");
            return $results;
        }

        $stubEntity = $this->lookupEntityById($stubs, $entityId);
        if ($stubEntity === null) {
            $results->addFailure($entityId, "{$label} {$entityId} not found in stubs");
            return $results;
        }

        $reflectionAllIfaces = $this->fqnsExtractor->extract($reflectionEntity);
        $ownDeclarations = $this->ownDeclarations($stubs, $entityId, $phpVersion);
        $stubIfaces = [];
        foreach ($ownDeclarations as $declaration) {
            array_push($stubIfaces, ...$this->fqnsExtractor->extract($declaration));
        }

        $problems = [];

        // Stubs should not declare interfaces absent from reflection's full list
        $spurious = array_values(array_unique(array_diff($stubIfaces, $reflectionAllIfaces)));
        if (!empty($spurious)) {
            sort($spurious);
            $problems[] = 'stubs declare interface(s) not in reflection: ' . implode(', ', $spurious);
        }

        // Every interface reflection reports must be reachable from the stub
        $undeclared = array_values(array_unique(array_diff($reflectionAllIfaces, $this->collectReachableInterfaces($stubs, $ownDeclarations))));
        if (!empty($undeclared)) {
            sort($undeclared);
            $problems[] = 'reflection reports interface(s) the stubs do not declare, directly or through a parent class or interface: '
                . implode(', ', $undeclared);
        }

        if ($problems !== []) {
            $results->addFailure($entityId, "Interface mismatch for {$entityId}: " . implode('; ', $problems));
            return $results;
        }

        $results->addSuccess($entityId);
        return $results;
    }

    /**
     * The entity's own stub declarations judged in $phpVersion: those available in it, or all of
     * them when none is.
     *
     * @return list<PHPClassLikeObject>
     */
    private function ownDeclarations(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): array
    {
        $rootKind = $this->entityTypeConfig?->lookupKind ?? LookupKind::CLASS_TYPE;
        $declarations = array_values(array_filter(
            $this->entityLookup->findAllById($stubs, $rootKind, $entityId),
            fn (BasePHPElement $declaration): bool => $declaration instanceof PHPClassLikeObject
        ));
        $available = array_values(array_filter(
            $declarations,
            fn (PHPClassLikeObject $declaration): bool => $this->availability->isAvailableIn([$declaration], $phpVersion)
        ));

        return $available !== [] ? $available : $declarations;
    }

    /**
     * Interface FQNs (no leading \) reachable from the given own declarations: their interfaces,
     * those of their parent classes, and every interface those extend.
     *
     * @param list<PHPClassLikeObject> $ownDeclarations
     * @return list<string>
     */
    private function collectReachableInterfaces(StubDataQueryInterface $stubs, array $ownDeclarations): array
    {
        $interfaceQueue = [];
        $classQueue = $ownDeclarations;
        $visitedClasses = [];
        while ($classQueue !== []) {
            $declaration = array_shift($classQueue);
            if (!$declaration instanceof PHPClassLikeObject) {
                continue;
            }
            array_push($interfaceQueue, ...$declaration->getImplementedInterfaces());

            $parent = $declaration instanceof PHPClass ? $declaration->getParentClass() : null;
            $parentId = $parent !== null ? self::normalizeId($parent->getId() ?? $parent->getName()) : null;
            if ($parentId !== null && !isset($visitedClasses[$parentId])) {
                $visitedClasses[$parentId] = true;
                array_push($classQueue, ...$this->entityLookup->findAllById($stubs, LookupKind::CLASS_TYPE, $parentId));
            }
        }

        $reachable = [];
        while ($interfaceQueue !== []) {
            $interface = array_shift($interfaceQueue);
            $interfaceId = self::normalizeId($interface->getId() ?? $interface->getName());
            if ($interfaceId === null || isset($reachable[$interfaceId])) {
                continue;
            }
            $reachable[$interfaceId] = true;
            foreach ($this->entityLookup->findAllById($stubs, LookupKind::INTERFACE_TYPE, $interfaceId) as $declaration) {
                if ($declaration instanceof PHPInterface) {
                    array_push($interfaceQueue, ...$declaration->getParentInterfaces());
                }
            }
        }

        return array_map(fn (string $id): string => ltrim($id, '\\'), array_keys($reachable));
    }

    private static function normalizeId(?string $id): ?string
    {
        if ($id === null || ltrim($id, '\\') === '') {
            return null;
        }

        return '\\' . ltrim($id, '\\');
    }
}
