<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use RuntimeException;

final class CrmProblem extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }

    public static function invalidInput(): self
    {
        return new self('validation_failed', 422, 'Invalid CRM record input.');
    }
}
