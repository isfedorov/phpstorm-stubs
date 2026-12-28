<?php

namespace StubTests\Framework\Validator\Constants;

use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\AbstractReflectionCheck;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\Contracts\LookupKind;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\KnownProblemsRegistry;
use StubTests\Framework\Validator\Contracts\ReflectionProviderInterface;
use StubTests\Framework\Validator\Services\DeclarationAvailabilityService;
use StubTests\Framework\Validator\Services\EntityLookupService;

/**
 * Validates that global constants from reflection exist in stubs, and that their stub declarations
 * claim them for that PHP version (see EntityExistsCheck; StaleEntityCheck covers the opposite
 * direction).
 */
class ConstantExistsCheck extends AbstractReflectionCheck
{
    private EntityLookupService $entityLookup;
    private DeclarationAvailabilityService $availability;

    public function __construct(
        ?ReflectionProviderInterface $reflectionProvider = null,
        ?KnownProblemsRegistry $knownProblemsRegistry = null,
        ?EntityLookupService $entityLookup = null,
        ?DeclarationAvailabilityService $availability = null,
    ) {
        parent::__construct($reflectionProvider, $knownProblemsRegistry);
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

        if ($this->skipWithKnownProblem($results, EntityType::GLOBAL_CONSTANT->value, $entityId, CheckType::CONSTANT_EXISTS, $phpVersion)) {
            return $results;
        }

        $declarations = $this->entityLookup->findAllById($stubs, LookupKind::CONSTANT, $entityId);

        if ($declarations === []) {
            $results->addFailure($entityId, "Constant {$entityId} exists in PHP {$phpVersion} but not in stubs");
        } elseif (!$this->availability->isAvailableIn($declarations, $phpVersion)) {
            $results->addFailure(
                $entityId,
                "Constant {$entityId} exists in PHP {$phpVersion} but its stubs declare it unavailable there"
                . ' (' . $this->availability->describeRanges($declarations) . ')'
                . ' — correct the @since/@removed tag or the #[PhpStormStubsElementAvailable] range'
            );
        } else {
            $results->addSuccess($entityId);
        }

        return $results;
    }
}
