<?php

namespace StubTests\Framework\Validator\Functions;

use StubTests\Framework\Storage\StubDataQueryInterface;
use StubTests\Framework\Validator\AbstractCallableCheck;
use StubTests\Framework\Validator\Contracts\CheckResultSet;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\KnownProblems\EntityType;
use StubTests\Framework\Validator\Services\OptionalParametersComparator;

/**
 * Validates that stub functions mark the same parameters optional as reflection.
 *
 * Both directions are compared (see OptionalParametersComparator): a parameter optional
 * in reflection must be optional in the stub; and from PHP 8.0, when reflection's arginfo
 * became reliable, a parameter required in reflection must not be optional in the stub
 * (a default followed by a required parameter counts as required, as in PHP).
 *
 * A stub parameter is considered optional when:
 * - It has a default value in the signature (e.g. `$mode = SORT_REGULAR`), or
 * - It is variadic (e.g. `...$args`), or
 * - Its `@param` description contains [optional].
 *
 * If the stub function is not found it is silently skipped — existence is
 * EntityExistsCheck's responsibility.
 *
 * Known problems are supported at function level:
 * - EntityType::FUNCTION + functionId + 'OptionalParametersCheck'
 *   → skips the optional-parameters check for that specific function.
 */
class FunctionOptionalParametersCheck extends AbstractCallableCheck
{
    public function supports(string $phpVersion): bool
    {
        return true;
    }

    public function run(StubDataQueryInterface $stubs, string $entityId, string $phpVersion): CheckResultSet
    {
        $results = new CheckResultSet();

        if ($this->skipWithKnownProblem($results, EntityType::FUNCTION->value, $entityId, CheckType::OPTIONAL_PARAMETERS, $phpVersion)) {
            return $results;
        }

        $reflection = $this->reflectionProvider->getReflection($phpVersion);
        $reflFunction = $this->findCallable($reflection, $entityId, $phpVersion);

        if ($reflFunction === null) {
            $results->addFailure($entityId, "Function {$entityId} not found in reflection data");
            return $results;
        }

        $stubFunction = $this->findCallable($stubs, $entityId, $phpVersion);

        if ($stubFunction === null) {
            // Function absent from stubs — EntityExistsCheck's responsibility
            $results->addSuccess($entityId);
            return $results;
        }

        $mismatches = OptionalParametersComparator::describeMismatches(
            $reflFunction->getParameters(),
            $stubFunction->getParameters(),
            $phpVersion
        );

        if (!empty($mismatches)) {
            $results->addFailure($entityId, "Function {$entityId}: " . implode('; ', $mismatches));
            return $results;
        }

        $results->addSuccess($entityId);
        return $results;
    }
}
