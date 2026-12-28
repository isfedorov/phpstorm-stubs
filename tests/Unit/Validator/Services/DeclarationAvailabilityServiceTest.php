<?php

namespace StubTests\Unit\Validator\Services;

use StubTests\Framework\Model\PHPFunction;
use StubTests\Framework\Validator\Services\DeclarationAvailabilityService;
use StubTests\Unit\Validator\CheckTestCase;

class DeclarationAvailabilityServiceTest extends CheckTestCase
{
    private DeclarationAvailabilityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DeclarationAvailabilityService();
    }

    private function declaration(?string $since = null, ?string $removed = null): PHPFunction
    {
        return $this->makeFunction('\\foo', sinceVersion: $since, removedVersion: $removed);
    }

    public function testNoDeclarationsIsUnavailable(): void
    {
        self::assertFalse($this->service->isAvailableIn([], '8.0'));
    }

    public function testDeclarationWithoutMetadataIsAvailable(): void
    {
        self::assertNull($this->declaration()->getStubsMetadata());
        self::assertTrue($this->service->isAvailableIn([$this->declaration()], '5.6'));
    }

    public function testSinceIsInclusiveAndRemovedIsExclusive(): void
    {
        $since = [$this->declaration(since: '8.0')];
        $removed = [$this->declaration(removed: '8.0')];

        self::assertFalse($this->service->isAvailableIn($since, '7.4'));
        self::assertTrue($this->service->isAvailableIn($since, '8.0'));
        self::assertTrue($this->service->isAvailableIn($removed, '7.4'));
        self::assertFalse($this->service->isAvailableIn($removed, '8.0'));
    }

    public function testAnyDeclarationMakesTheEntityAvailable(): void
    {
        $split = [$this->declaration(removed: '8.0'), $this->declaration(since: '8.1')];

        self::assertTrue($this->service->isAvailableIn($split, '7.4'));
        self::assertFalse($this->service->isAvailableIn($split, '8.0'));
        self::assertTrue($this->service->isAvailableIn($split, '8.1'));
    }

    public function testDescribeRanges(): void
    {
        self::assertSame(
            '@since 7.0 @removed 8.0; @since 8.1; no version bounds',
            $this->service->describeRanges([$this->declaration('7.0', '8.0'), $this->declaration(since: '8.1'), $this->declaration()])
        );
    }
}
