<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use RuntimeException;

final class CalendarProblem extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    public static function denied(): self
    {
        return new self('authorization_denied', 403, 'The calendar operation is unavailable.');
    }

    public static function missing(): self
    {
        return new self('resource_not_found', 404, 'The calendar resource was not found.');
    }

    public static function contention(): self
    {
        return new self('command_in_progress', 409, 'Retry the calendar operation.');
    }

    public static function invalid(string $message = 'Invalid calendar input.'): self
    {
        return new self('validation_failed', 422, $message);
    }
}
