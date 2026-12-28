<?php

namespace StubTests\Framework\Validator;

use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\EntityTypeConfig;
use StubTests\Framework\Validator\Contracts\LookupKind;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\Services\DeclarationAvailabilityService;
use StubTests\Framework\Validator\Services\EntityLookupService;

/**
 * Validates that a top-level entity present in reflection also exists in stubs, and that its stub
 * declarations claim it for that PHP version. A declaration with a @since that is too late, a
 * @removed that is too early, or a gap between version-split declarations makes the entity
 * unavailable in a version where PHP defines it. StaleEntityCheck covers the opposite direction.
 *
 * Config-driven across function / class / enum / interface via EntityTypeConfig: it always
 * reports the check name 'EntityExistsCheck', and the entity variant is distinguished by the
 * EntityType passed to the known-problem lookup. (Global constants use ConstantExistsCheck;
 * member existence is handled by the *MethodsExist / *PropertiesExist / EnumCases checks.)
 */
class EntityExistsCheck extends AbstractReflectionCheck
{
    private LookupKind $lookupKind;
    private string $label;
    private EntityType $entityType;
    private EntityLookupService $entityLookup;
    private DeclarationAvailabilityService $availability;

    public function __construct(
        ?EntityTypeConfig $entityTypeConfig = null,
        ?KnownProblemsRegistry $knownProblemsRegistry = null,
        ?EntityLookupService $entityLookup = null,
        ?DeclarationAvailabilityService $availability = null,
    ) {
        parent::__construct(null, $knownProblemsRegistry);
        $config = $entityTypeConfig ?? EntityTypeConfig::forClass();
        $this->lookupKind = $config->lookupKind;
        $this->label = $config->label;
        $this->entityType = $config->entityType;
        $this->entityLookup = $entityLookup ?? new EntityLookupService();
        $this->availability = $availability ?? new DeclarationAvailabilityService();
    }

    public function supports(string $phpVersion): bool
    {
        return true;
    }

    public function run(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): CheckResultSet
    {
        $results = new CheckResultSet();

        if ($this->skipWithKnownProblem($results, $this->entityType->value, $entityId, CheckType::ENTITY_EXISTS, $phpVersion)) {
            return $results;
        }

        $declarations = $this->entityLookup->findAllById($stubs, $this->lookupKind, $entityId);

        if ($declarations === []) {
            $results->addFailure($entityId, "{$this->label} {$entityId} exists in PHP {$phpVersion} but not in stubs");
        } elseif (!$this->availability->isAvailableIn($declarations, $phpVersion)) {
            $results->addFailure(
                $entityId,
                "{$this->label} {$entityId} exists in PHP {$phpVersion} but its stubs declare it unavailable there"
                . ' (' . $this->availability->describeRanges($declarations) . ')'
                . ' — correct the @since/@removed tag or the #[PhpStormStubsElementAvailable] range'
            );
        } else {
            $results->addSuccess($entityId);
        }

        return $results;
    }
}
