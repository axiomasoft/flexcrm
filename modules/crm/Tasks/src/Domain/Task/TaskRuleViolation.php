<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Task;

use DomainException;

final class TaskRuleViolation extends DomainException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message, $status);
    }

    public static function invalidInput(string $message, string $errorCode = 'invalid_input'): self
    {
        return new self($errorCode, 422, $message);
    }

    public static function denied(string $errorCode, string $message): self
    {
        return new self($errorCode, 403, $message);
    }

    public static function conflict(string $errorCode, string $message, bool $retryable = false): self
    {
        return new self($errorCode, 409, $message, $retryable);
    }

    public static function notFound(string $errorCode, string $message): self
    {
        return new self($errorCode, 404, $message);
    }

    public static function quotaExceeded(string $message, string $errorCode = 'quota_exceeded'): self
    {
        return new self($errorCode, 402, $message);
    }
}
