<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain\Problems;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;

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
        );
    }

    public static function conflict(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.conflict',
            detail: 'Metering operation conflicts with the reservation or prior intent.',
        );
    }

    public static function unavailable(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai_metering.unavailable',
            detail: 'AI metering could not confirm the operation.',
        );
    }

    public static function creditGrantFrozen(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.credit_grant_frozen',
            detail: 'A refund freeze is active for an original credit grant.',
        );
    }

    public static function commandInProgress(string $detail = 'The AI credit command is in progress.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'ai_metering.command_in_progress',
            detail: $detail,
            retryable: true,
            retryAfterSeconds: 1,
        );
    }

    public static function invalidTenantBinding(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'ai_metering.invalid_tenant_binding',
            detail: 'Wire context does not match the active account route.',
        );
    }

    public static function reservationUnavailable(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'ai_metering.reservation_unavailable',
            detail: 'The AI metering reservation is unavailable.',
        );
    }

    public static function wireInsideTransaction(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Unavailable,
            errorCode: 'ai_metering.wire_inside_transaction',
            detail: 'AI metering requires Tx0.',
        );
    }
}
