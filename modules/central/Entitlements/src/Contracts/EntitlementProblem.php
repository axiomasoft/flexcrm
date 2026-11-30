<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

use RuntimeException;

/**
 * Pure cross-module problem exception for Entitlements contract failures.
 */
final class EntitlementProblem extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $detail,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($detail, $status);
    }
}
