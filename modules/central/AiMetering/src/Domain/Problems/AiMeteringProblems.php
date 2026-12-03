<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`ai_metering.<snake_reason>`).
 * Replaces `MeteringProblem`.
 */
final class AiMeteringProblems
{
    public static function exhausted(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::EntitlementRequired,
            errorCode: 'ai_metering.credits_exhausted',
            detail: 'AI credits are exhausted.',
            legacyCode: 'ai_credits_exhausted',
        );
    }

    public static function conflict(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.conflict',
            detail: 'Metering operation conflicts with the reservation or prior intent.',
            legacyCode: 'metering_conflict',
        );
    }

    public static function unavailable(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai_metering.unavailable',
            detail: 'AI metering could not confirm the operation.',
            legacyCode: 'billing_unavailable',
        );
    }

    public static function creditGrantFrozen(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.credit_grant_frozen',
            detail: 'A refund freeze is active for an original credit grant.',
            legacyCode: 'ai_credit_grant_frozen',
        );
    }

    public static function commandInProgress(string $detail = 'The AI credit command is in progress.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.command_in_progress',
            detail: $detail,
            retryable: true,
            legacyCode: 'command_in_progress',
            retryAfterSeconds: 1,
        );
    }

    public static function invalidTenantBinding(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'ai_metering.invalid_tenant_binding',
            detail: 'Wire context does not match the active account route.',
            legacyCode: 'invalid_tenant_binding',
        );
    }

    public static function reservationUnavailable(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'ai_metering.reservation_unavailable',
            detail: 'The AI metering reservation is unavailable.',
            legacyCode: 'reservation_unavailable',
        );
    }

    public static function wireInsideTransaction(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai_metering.wire_inside_transaction',
            detail: 'AI metering requires Tx0.',
            legacyCode: 'wire_inside_transaction',
        );
    }
}
