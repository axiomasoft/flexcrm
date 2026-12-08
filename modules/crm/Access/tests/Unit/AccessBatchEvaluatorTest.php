<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexCrm\Modules\Access\Application\AccessBatchEvaluator;
use PHPUnit\Framework\TestCase;

final class AccessBatchEvaluatorTest extends TestCase
{
    public function testUnavailableAuthorityRetainsTheRetryableWireError(): void
    {
        $problem = AccessBatchEvaluator::unavailable();

        self::assertSame('access.acl_authority_unavailable', $problem->errorCode);
        self::assertSame(503, $problem->httpStatus());
        self::assertTrue($problem->isRetryable());
    }
}
