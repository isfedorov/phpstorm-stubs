<?php

namespace StubTests\Framework\Validator\Services;

/**
 * Compares which parameters are optional in reflection and in stubs, in both directions.
 *
 * - Optional in reflection → must be optional in the stub (all versions).
 * - Required in reflection → must not be optional in the stub, from PHP 8.0 on. Before 8.0 the
 *   arginfo of internal functions was unreliable (variadics and many optional parameters were
 *   reported as required), so reflection cannot be trusted in that direction there.
 *
 * Stub optionality follows PHP's own rule for the second direction: a parameter with a default
 * value that is followed by a required parameter is itself required (pg_escape_string(
 * $connection = null, string $string)). Variadic parameters are skipped in that direction; they
 * are optional by nature, whatever an old reflection reports.
 *
 * Parameters are matched by name; a name present on one side only is another check's concern.
 */
final class OptionalParametersComparator
{
    public const REQUIRED_DIRECTION_SINCE = '8.0';

    /**
     * Parameters optional in reflection but required in the stub.
     *
     * @param array $reflParams Reflection parameters
     * @param array $stubParams Stub parameters (unfiltered)
     * @param string $phpVersion PHP version for availability filtering
     * @return string[] Mismatch descriptions (e.g. ["$mode", "$flags"]), empty if all match
     */
    public static function findMismatches(array $reflParams, array $stubParams, string $phpVersion): array
    {
        $stubParamsByName = self::availableStubParamsByName($stubParams, $phpVersion);

        $mismatches = [];
        foreach ($reflParams as $reflParam) {
            if (!$reflParam->isOptional()) {
                continue;
            }

            $name = $reflParam->getName();

            if (!isset($stubParamsByName[$name])) {
                continue;
            }

            if (!$stubParamsByName[$name]->isOptional()) {
                $mismatches[] = "\${$name}";
            }
        }

        return $mismatches;
    }

    /**
     * Parameters required in reflection but optional in the stub; always empty before PHP 8.0.
     *
     * @param array $reflParams Reflection parameters
     * @param array $stubParams Stub parameters (unfiltered)
     * @return string[] Mismatch descriptions (e.g. ["$times"]), empty if all match
     */
    public static function findOptionalInStubsOnly(array $reflParams, array $stubParams, string $phpVersion): array
    {
        if (version_compare($phpVersion, self::REQUIRED_DIRECTION_SINCE, '<')) {
            return [];
        }

        $stubParamsByName = self::availableStubParamsByName($stubParams, $phpVersion);
        $effectivelyOptional = self::effectivelyOptionalNames(array_values($stubParamsByName));

        $mismatches = [];
        foreach ($reflParams as $reflParam) {
            $name = $reflParam->getName();
            if ($reflParam->isOptional() || $reflParam->isVariadic() || !isset($stubParamsByName[$name])) {
                continue;
            }
            if ($stubParamsByName[$name]->isVariadic()) {
                continue;
            }
            if (isset($effectivelyOptional[$name])) {
                $mismatches[] = "\${$name}";
            }
        }

        return $mismatches;
    }

    /**
     * Both directions as message fragments, for the checks to prefix with the callable's id.
     *
     * @return string[]
     */
    public static function describeMismatches(array $reflParams, array $stubParams, string $phpVersion): array
    {
        $fragments = [];
        $optionalInReflection = self::findMismatches($reflParams, $stubParams, $phpVersion);
        if ($optionalInReflection !== []) {
            $fragments[] = "parameter(s) optional in PHP {$phpVersion} but not in stubs: " . implode(', ', $optionalInReflection);
        }
        $optionalInStubs = self::findOptionalInStubsOnly($reflParams, $stubParams, $phpVersion);
        if ($optionalInStubs !== []) {
            $fragments[] = "parameter(s) optional in stubs but required in PHP {$phpVersion}: " . implode(', ', $optionalInStubs);
        }

        return $fragments;
    }

    /**
     * @return array<string, mixed>
     */
    private static function availableStubParamsByName(array $stubParams, string $phpVersion): array
    {
        $byName = [];
        foreach ($stubParams as $param) {
            if ($param->getStubsMetadata()?->isAvailableIn($phpVersion) ?? true) {
                $byName[$param->getName()] = $param;
            }
        }

        return $byName;
    }

    /**
     * Names of the stub parameters PHP would treat as optional: optional themselves, and followed
     * only by optional or variadic parameters.
     *
     * @param list<mixed> $orderedParams
     * @return array<string, true>
     */
    private static function effectivelyOptionalNames(array $orderedParams): array
    {
        $names = [];
        $laterRequired = false;
        foreach (array_reverse($orderedParams) as $param) {
            if (!$param->isOptional() && !$param->isVariadic()) {
                $laterRequired = true;
                continue;
            }
            if (!$laterRequired) {
                $names[$param->getName()] = true;
            }
        }

        return $names;
    }
}
