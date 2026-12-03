<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use RuntimeException;

/**
 * Pure domain/boundary problem exception with zero framework dependencies.
 */
class HttpProblemException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($errorCode, $status);
    }
}
