<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Problems;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`sheets.<snake_reason>`).
 * Replaces `SpreadsheetProblem`.
 */
final class SpreadsheetsProblems
{
    // These codes also drive the persisted confirmation gate and the realtime revocation response.
    public const string CONFIRM_FORMULA_SHIFT = 'sheets.cf_shift_gate_custom_formula';
    public const string STALE_PERMISSION_VERSION = 'sheets.stale_permission_version';

    /**
     * @param  array<string, mixed>  $detailContext
     */
    public static function fromCode(
        string $code,
        int $status = 422,
        array $detailContext = [],
        ?string $detail = null,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'sheets.')
            ? substr($normalized, 7)
            : str_replace(['.', '-'], '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }

        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            402 => ProblemCategory::EntitlementRequired,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        /** @var array<string, scalar|null|list<scalar|null>> $safeContext */
        $safeContext = [];
        foreach ($detailContext as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            if ($value === null || is_scalar($value)) {
                $safeContext[$key] = $value;
            } elseif (is_array($value)) {
                $safeContext[$key.'_json'] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
        }

        return new DomainProblem(
            category: $category,
            errorCode: 'sheets.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).' ('.$code.').',
            context: $safeContext,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
        );
    }
}
