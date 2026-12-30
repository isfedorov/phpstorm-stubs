<?php

namespace StubTests\Framework\Validator\Classes\Methods;

use StubTests\Framework\Validator\AbstractMemberFlagCheck;
use StubTests\Framework\Validator\Contracts\DescribesMethodMismatch;
use StubTests\Framework\Validator\Contracts\MemberKind;
use StubTests\Framework\Model\PHPMethod;
use StubTests\Framework\Validator\KnownProblems\CheckType;
use StubTests\Framework\Validator\Services\OptionalParametersComparator;

/**
 * Validates that stub methods mark the same parameters optional as reflection.
 *
 * For each class identified by $entityId the validator:
 * 1. Iterates all methods reported by reflection for the class.
 * 2. Looks up each method in the version-filtered stub hierarchy (parent classes
 *    and interfaces), stripping PS_UNRESERVE_PREFIX_ where needed.
 * 3. If the stub method is not found it is silently skipped — existence is
 *    ClassMethodsExistCheck's responsibility.
 * 4. When both sides are found, parameters are compared by name in both directions
 *    (see OptionalParametersComparator): optional in reflection → must be optional in
 *    the stub (has a default value, is variadic, or has [optional] in PhpDoc); and from
 *    PHP 8.0, required in reflection → must not be optional in the stub.
 *
 * Known problems are supported at two granularities:
 * - class-level:  EntityType::CLASS_TYPE + classId + 'OptionalParametersCheck'
 *   → skips all optional-parameter checks for the class.
 * - method-level: EntityType::METHOD + '\ClassName::methodName' + 'OptionalParametersCheck'
 *   → skips only that specific method.
 */
class ClassMethodsOptionalParametersCheck extends AbstractMemberFlagCheck implements DescribesMethodMismatch
{
    protected function memberKind(): MemberKind
    {
        return MemberKind::METHOD;
    }

    protected function getCheckName(): CheckType
    {
        return CheckType::OPTIONAL_PARAMETERS;
    }

    public function describeMethodMismatch(
        string $methodEntityId,
        PHPMethod $reflMethod,
        PHPMethod $stubMethod,
        string $phpVersion
    ): ?string {
        $mismatches = OptionalParametersComparator::describeMismatches(
            $reflMethod->getParameters(),
            $stubMethod->getParameters(),
            $phpVersion
        );

        if (empty($mismatches)) {
            return null;
        }

        return "Method {$methodEntityId}: " . implode('; ', $mismatches);
    }
}
