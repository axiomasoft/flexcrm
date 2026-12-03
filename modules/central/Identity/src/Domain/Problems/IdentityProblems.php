<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`identity.<snake_reason>`).
 * Replaces `IdentityProblem`.
 */
final class IdentityProblems
{
    public static function forCode(string $legacyCode, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($legacyCode));
        $normalized = str_starts_with($normalized, 'identity.') ? substr($normalized, strlen('identity.')) : $normalized;
        $reason = match ($normalized) {
            'identity_revoked' => 'revoked',
            'identity_proof_unavailable' => 'proof_unavailable',
            'identity_scope_mismatch' => 'scope_mismatch',
            'identity_email_exists' => 'email_exists',
            default => $normalized,
        };
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'invalid_request';
        }

        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            403 => ProblemCategory::Authorization,
            404, 410 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'identity.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $legacyCode)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $legacyCode,
        );
    }

    public static function unauthenticated(): DomainProblem
    {
        return self::forCode('unauthenticated', 401, 'Authentication is required.');
    }

    public static function invalidCredentials(): DomainProblem
    {
        return self::forCode('invalid_credentials', 401, 'Invalid credentials.');
    }

    public static function revoked(): DomainProblem
    {
        return self::forCode('identity_revoked', 401, 'Identity has been revoked.');
    }

    public static function tokenExpired(): DomainProblem
    {
        return self::forCode('token_expired', 401, 'Authentication token has expired.');
    }

    public static function proofUnavailable(?string $code = null): DomainProblem
    {
        return self::forCode($code ?? 'identity_proof_unavailable', 503, 'Identity proof verification is unavailable.');
    }

    public static function validationFailed(string $detail = 'Identity validation failed.'): DomainProblem
    {
        return self::forCode('validation_failed', 422, $detail);
    }
}
