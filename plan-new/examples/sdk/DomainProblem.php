<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Problem;

use RuntimeException;
use Throwable;

/**
 * Unified Ring 0 DomainProblem replacing all 54 divergent module *Problem/*Exception classes.
 * Zero HTTP/Laravel coupling inside Domain & Application layers; projected at cell boundary by ProblemProjector.
 */
final class DomainProblem extends RuntimeException
{
    /**
     * @param string $errorCode Canonical v2 code `<domain>.<snake_reason>` (e.g. `sales.deal_stage_gate_failed`)
     * @param array<string, string|int|bool|null> $context Safe scalar parameters (0 PII, 0 raw SQL/stacktraces)
     * @param list<FieldViolation> $violations Structured field-level validation errors (RFC 9457 extension)
     */
    public function __construct(
        public readonly ProblemCategory $category,
        public readonly string $errorCode,
        string $detail,
        public readonly array $context = [],
        public readonly array $violations = [],
        public readonly ?bool $retryableOverride = null,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    public function httpStatus(): int
    {
        return $this->category->defaultHttpStatus();
    }

    public function isRetryable(): bool
    {
        return $this->retryableOverride ?? $this->category->isDefaultRetryable();
    }

    /**
     * Legacy v1 error_code adapter (`sales_deal_stage_gate_failed` without dots) for N-1 contract window.
     */
    public function legacyV1Code(): string
    {
        return str_replace('.', '_', $this->errorCode);
    }
}
