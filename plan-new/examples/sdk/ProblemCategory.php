<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Problem;

/**
 * Ring 0 product-neutral problem category (S17 compliant).
 * Transport adapters map categories deterministically to HTTP status codes,
 * signed Wire error envelopes, and MCP CallToolResult(isError: true).
 */
enum ProblemCategory: string
{
    case Validation = 'validation';                     // HTTP 422, retryable: false
    case NotFound = 'not_found';                        // HTTP 404, retryable: false (anti-oracle identical for hidden)
    case Forbidden = 'forbidden';                       // HTTP 403, retryable: false
    case Unauthorized = 'unauthorized';                 // HTTP 401, retryable: false
    case LicenseRequired = 'license_required';          // HTTP 403, retryable: false (missing plan/app seat)
    case QuotaExceeded = 'quota_exceeded';              // HTTP 402, retryable: false
    case Conflict = 'conflict';                         // HTTP 409, retryable: false (OCC / state / duplicate)
    case CommandInProgress = 'command_in_progress';     // HTTP 409, retryable: true  (nonblocking lock busy)
    case PreconditionFailed = 'precondition_failed';    // HTTP 412, retryable: false (If-Match / epoch drift)
    case Locked = 'locked';                             // HTTP 423, retryable: false (402-FZ LegalHold / freeze)
    case RateLimited = 'rate_limited';                  // HTTP 429, retryable: true
    case HumanApprovalRequired = 'approval_required';   // HTTP 202/409, retryable: false (2-phase HITL ticket)
    case DependencyUnavailable = 'unavailable';         // HTTP 503, retryable: true

    public function defaultHttpStatus(): int
    {
        return match ($this) {
            self::Unauthorized => 401,
            self::QuotaExceeded => 402,
            self::Forbidden, self::LicenseRequired => 403,
            self::NotFound => 404,
            self::Conflict, self::CommandInProgress, self::HumanApprovalRequired => 409,
            self::PreconditionFailed => 412,
            self::Validation => 422,
            self::Locked => 423,
            self::RateLimited => 429,
            self::DependencyUnavailable => 503,
        };
    }

    public function isDefaultRetryable(): bool
    {
        return match ($this) {
            self::CommandInProgress, self::RateLimited, self::DependencyUnavailable => true,
            default => false,
        };
    }
}
