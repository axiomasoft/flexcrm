<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Wire\WireError;
use FlexCrm\Modules\Sales\Application\Services\SalesReadFailure;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class SalesReadFailureTest extends TestCase
{
    public function testOnlyExpectedRecordFailuresCanHideRows(): void
    {
        foreach ([
            SalesProblems::fromCode('authorization_denied', 403),
            new DomainProblem(ProblemCategory::Authorization, 'access.authorization_denied', 'Denied'),
            new WireError('authorization_denied', 403, 'Denied'),
        ] as $denial) {
            self::assertTrue(SalesReadFailure::deniesAuthorization($denial));
            self::assertTrue(SalesReadFailure::hidesRecord($denial));
        }

        foreach ([
            SalesProblems::fromCode('resource_not_found', 404),
            SalesProblems::dealNotFound('deal'),
            new DomainProblem(ProblemCategory::NotFound, 'access.resource_not_found', 'Missing'),
            new WireError('resource_not_found', 404, 'Missing'),
        ] as $missing) {
            self::assertFalse(SalesReadFailure::deniesAuthorization($missing));
            self::assertTrue(SalesReadFailure::hidesRecord($missing));
        }
    }

    public function testEntitlementsDisableActionsWithoutSuppressingUnexpectedReadFailures(): void
    {
        $tariff = new DomainProblem(ProblemCategory::EntitlementRequired, 'entitlements.tariff_feature_disabled', 'Restricted');
        self::assertTrue(SalesReadFailure::deniesCapability($tariff));
        self::assertFalse(SalesReadFailure::hidesRecord($tariff));

        foreach ([
            SalesProblems::fromCode('authorization_changed', 409),
            new DomainProblem(ProblemCategory::Unavailable, 'access.unavailable', 'Unavailable'),
            new WireError('another.authorization_denied', 503, 'Unavailable'),
        ] as $failure) {
            self::assertFalse(SalesReadFailure::hidesRecord($failure));
            self::assertFalse(SalesReadFailure::deniesCapability($failure));
        }
    }
}
