<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Problems;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`entitlements.<snake_reason>`).
 * Replaces `EntitlementProblem`.
 */
final class EntitlementsProblems
{
    public static function tariffSlotRequired(string $slot): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::EntitlementRequired,
            errorCode: 'entitlements.tariff_slot_required',
            detail: 'A required tariff slot is not active for this account.',
            context: ['slot' => $slot],
            httpStatusOverride: 403,
        );
    }

    public static function snapshotStale(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::PreconditionFailed,
            errorCode: 'entitlements.snapshot_stale',
            detail: 'Entitlement snapshot is stale and must be refreshed.',
            retryable: true,
        );
    }

    public static function appSeatRequired(string $slot): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::EntitlementRequired,
            errorCode: 'entitlements.app_seat_required',
            detail: 'An active app seat assignment is required for this user.',
            context: ['slot' => $slot],
            httpStatusOverride: 403,
        );
    }

    public static function validationFailed(string $detail = 'Invalid quota request.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entitlements.validation_failed',
            detail: $detail,
        );
    }

    public static function unverifiable(string $detail = 'The calling cell cannot perform this quota operation.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'entitlements.unverifiable',
            detail: $detail,
        );
    }

    public static function invalidTenantBinding(string $detail = 'The request account does not match the signed context.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'entitlements.invalid_tenant_binding',
            detail: $detail,
        );
    }

    public static function invalidRoute(string $detail = 'Unknown quota operation.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'entitlements.invalid_route',
            detail: $detail,
        );
    }

    public static function fundingModeUnavailable(string $detail = 'This funding mode is unavailable in M1.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entitlements.funding_mode_unavailable',
            detail: $detail,
        );
    }
}
