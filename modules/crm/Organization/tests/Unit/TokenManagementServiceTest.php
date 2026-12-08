<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Application\Services\TokenManagementService;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use PHPUnit\Framework\TestCase;

final class TokenManagementServiceTest extends TestCase
{
    public function testMalformedIdentityReceiptProducesARetryableServiceUnavailable(): void
    {
        $gateway = $this->createStub(IdentityWireGateway::class);
        $gateway->method('invoke')->willReturn(['tokens' => null]);
        $service = new TokenManagementService($gateway, $this->createStub(UuidGenerator::class), $this->createStub(OrgCache::class));

        try {
            $service->list([], null, 10);
            self::fail('Expected the invalid identity receipt to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('org.invalid_control_plane_receipt', $problem->errorCode);
            self::assertSame(503, $problem->httpStatus());
            self::assertTrue($problem->isRetryable());
        }
    }
}
