<?php

namespace StubTests\Framework\Validator\Services;

use StubTests\Framework\Model\BasePHPElement;

/**
 * Decides whether an entity's stub declarations, taken together, claim it for a PHP version.
 *
 * An entity can have several declarations (one per @since/@removed or
 * #[PhpStormStubsElementAvailable] range). It is available in a version when any of them is.
 * A declaration without stubs metadata has no range and counts as available everywhere.
 */
class DeclarationAvailabilityService
{
    /**
     * @param list<BasePHPElement> $declarations
     */
    public function isAvailableIn(array $declarations, string $phpVersion): bool
    {
        foreach ($declarations as $declaration) {
            if ($declaration->getStubsMetadata()?->isAvailableIn($phpVersion) ?? true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The declared ranges, for failure messages, e.g. "@removed 7.4; @since 8.1".
     *
     * @param list<BasePHPElement> $declarations
     */
    public function describeRanges(array $declarations): string
    {
        $ranges = [];
        foreach ($declarations as $declaration) {
            $metadata = $declaration->getStubsMetadata();
            $parts = [];
            if ($metadata?->getSinceVersion() !== null) {
                $parts[] = '@since ' . $metadata->getSinceVersion();
            }
            if ($metadata?->getRemovedVersion() !== null) {
                $parts[] = '@removed ' . $metadata->getRemovedVersion();
            }
            $ranges[] = $parts === [] ? 'no version bounds' : implode(' ', $parts);
        }

        return implode('; ', $ranges);
    }
}
