<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`calendar.<snake_reason>`).
 * Replaces `CalendarProblem`.
 */
final class CalendarProblems
{
    public static function permissionDenied(string $detail = 'The calendar operation is unavailable.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.permission_denied',
            detail: $detail,
            legacyCode: 'authorization_denied',
        );
    }

    public static function eventNotFound(string $detail = 'The calendar resource was not found.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'calendar.event_not_found',
            detail: $detail,
            legacyCode: 'resource_not_found',
        );
    }

    public static function slotConflict(string $detail = 'Retry the calendar operation.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'calendar.slot_conflict',
            detail: $detail,
            legacyCode: 'command_in_progress',
        );
    }

    public static function invalidRrule(string $detail = 'Invalid or excessive recurrence rule.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'calendar.invalid_rrule',
            detail: $detail,
            legacyCode: 'cal.rrule.dos_or_invalid',
        );
    }

    public static function invalid(string $detail = 'Invalid calendar input.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'calendar.validation_failed',
            detail: $detail,
            legacyCode: 'validation_failed',
        );
    }

    public static function denied(): DomainProblem
    {
        return self::permissionDenied();
    }

    public static function missing(): DomainProblem
    {
        return self::eventNotFound();
    }

    public static function contention(): DomainProblem
    {
        return self::slotConflict();
    }

    public static function fromCode(string $code, int $status, string $detail): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $normalized = preg_replace('/\Acal\.(?:sync|booking|resource|rrule)\./', '', $normalized) ?? $normalized;
        $normalized = str_starts_with($normalized, 'cal.') ? substr($normalized, 4) : $normalized;
        $normalized = str_starts_with($normalized, 'calendar.') ? substr($normalized, 9) : $normalized;
        $reason = str_replace('.', '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }
        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'calendar.'.$reason,
            detail: $detail,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
