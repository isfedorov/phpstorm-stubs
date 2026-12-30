<?php

namespace StubTests\Framework\Validator\PhpDoc;

use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\AbstractReflectionCheck;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\LookupKind;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\Services\EntityLookupService;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Contracts\ReflectionProviderInterface;

/**
 * Validates that @since, @deprecated, and @removed phpDoc tags use
 * "major.minor" version format (e.g. 8.0) rather than "major.minor.patch"
 * (e.g. 8.0.1) for style consistency.
 *
 * Only purely numeric three-or-more-component versions are flagged
 * (e.g. "5.1.2", "7.0.7", "4.4.5.35"). Non-numeric qualifiers like
 * "0.4.1(-1)" from library-specific versioning are not flagged.
 *
 * Only bundled PHP distribution stubs (StubCategory::CORE + BUNDLED) are
 * checked — EXTERNAL and PECL extension stubs use their own library version
 * numbers (e.g. "1.2.0" for the MongoDB driver, "5.6.1" for gmp) which are
 * intentionally left unchanged. The category filter is applied by the test
 * provider (PhpDocValidatorTest::coreStubsProvider).
 *
 * For class-like entities (classes, interfaces, enums) the check examines:
 * - the entity-level phpDoc
 * - the phpDoc of every declared method
 *
 * For functions the check examines the function-level phpDoc only.
 *
 * Every declaration of a version-split entity is examined: the check judges the stub text, not a
 * PHP version, so a patch version in any declaration is a violation.
 *
 * Global constants are checked by the instance from forGlobalConstants(), which looks the id up
 * among constants only: a constant id can also name a class or function, and the default
 * lookup would then check that entity's phpDoc instead.
 *
 * Known problems are supported at entity level:
 * - entityType + entityId + 'PhpDocVersionFormatCheck' → skips all version checks for the entity.
 */
class PhpDocVersionFormatCheck extends AbstractReflectionCheck
{
    use PhpDocLocationWalkerTrait;
    private EntityLookupService $entityLookup;
    private bool $globalConstants;

    public function __construct(
        ?ReflectionProviderInterface $reflectionProvider = null,
        ?KnownProblemsRegistry $knownProblemsRegistry = null,
        ?EntityLookupService $entityLookup = null,
        bool $globalConstants = false,
    ) {
        parent::__construct($reflectionProvider, $knownProblemsRegistry);
        $this->entityLookup = $entityLookup ?? new EntityLookupService();
        $this->globalConstants = $globalConstants;
    }

    /**
     * An instance that checks global constants instead of functions and class-likes.
     */
    public static function forGlobalConstants(?KnownProblemsRegistry $knownProblemsRegistry = null): self
    {
        return new self(knownProblemsRegistry: $knownProblemsRegistry, globalConstants: true);
    }

    /**
     * Regex that matches @since, @deprecated, or @removed followed by a version
     * string that has three or more purely numeric dot-separated components.
     *
     * Requires the version to end at whitespace or end-of-string so that
     * library-specific qualifiers like "0.4.1(-1)" are not matched.
     *
     * Capture groups:
     *   1 — tag name (since|deprecated|removed)
     *   2 — major.minor prefix to keep
     *   3 — the rest of the version (patch + any further components)
     */
    private const VERSION_PATTERN = '/^\s*\*\s+@(since|deprecated|removed)\s+(\d+\.\d+)((?:\.\d+)+)(?=\s|$)/m';

    public function supports(string $phpVersion): bool
    {
        return true;
    }

    public function run(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): CheckResultSet
    {
        $results = new CheckResultSet();

        if ($this->globalConstants) {
            $entities = $this->entityLookup->findAllById($stubs, LookupKind::CONSTANT, $entityId);
            $entityType = EntityType::GLOBAL_CONSTANT;
        } else {
            $found = $this->entityLookup->findAnyEntityById($stubs, $entityId);
            [$entities, $entityType] = $found === null
                ? [[], null]
                : [$this->entityLookup->findAllById($stubs, self::lookupKindFor($found[1]), $entityId), $found[1]];
        }

        if ($entities === []) {
            $results->addSuccess($entityId);
            return $results;
        }

        if ($this->skipWithKnownProblem($results, $entityType->value, $entityId, CheckType::PHPDOC_VERSION_FORMAT, $phpVersion)) {
            return $results;
        }

        $violationsByLocation = [];
        foreach ($entities as $entity) {
            foreach ($this->collectViolationsByLocation($entity, $entityId) as $location => $versions) {
                $violationsByLocation[$location] = array_values(array_unique(array_merge($violationsByLocation[$location] ?? [], $versions)));
            }
        }

        if (empty($violationsByLocation)) {
            $results->addSuccess($entityId);
            return $results;
        }

        foreach ($violationsByLocation as $location => $versions) {
            $results->addFailure(
                $location,
                "{$location} uses patch-level version in phpDoc in PHP {$phpVersion}: " . implode(', ', $versions)
            );
        }

        return $results;
    }

    /**
     * The lookup kind of an entity type that findAnyEntityById() returns.
     */
    private static function lookupKindFor(EntityType $entityType): LookupKind
    {
        return match ($entityType) {
            EntityType::CLASS_TYPE => LookupKind::CLASS_TYPE,
            EntityType::INTERFACE_TYPE => LookupKind::INTERFACE_TYPE,
            EntityType::ENUM_TYPE => LookupKind::ENUM_TYPE,
            EntityType::FUNCTION => LookupKind::FUNCTION,
            default => throw new \LogicException("findAnyEntityById() returned unexpected entity type {$entityType->value}"),
        };
    }

    /**
     * Collect patch-level version violations across the entity phpDoc and all method phpDocs.
     *
     * @return array<string, string[]> Map of location (entityId or methodId) → offending version strings
     */
    private function collectViolationsByLocation(object $entity, string $entityId): array
    {
        return $this->collectByPhpDocLocation(
            $entity,
            $entityId,
            fn (string $phpDoc): array => $this->findPatchVersions($phpDoc)
        );
    }

    /**
     * Return all patch-level version strings found in $phpDoc.
     *
     * A patch-level version is one with three or more purely numeric components,
     * e.g. "5.1.2", "7.0.7", "4.4.5.35".
     *
     * @return string[] Deduplicated list of offending version strings (e.g. ["5.1.2", "7.0.7"])
     */
    private function findPatchVersions(string $phpDoc): array
    {
        $violations = [];
        if (preg_match_all(self::VERSION_PATTERN, $phpDoc, $matches)) {
            foreach ($matches[0] as $i => $fullMatch) {
                $version = $matches[2][$i] . $matches[3][$i];
                $violations[] = $version;
            }
        }
        return array_values(array_unique($violations));
    }
}
