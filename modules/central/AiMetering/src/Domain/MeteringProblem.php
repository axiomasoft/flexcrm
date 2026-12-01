<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

use RuntimeException;

final class MeteringProblem extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    public static function exhausted(): self
    {
        return new self('ai_credits_exhausted', 402, 'AI credits are exhausted.');
    }

    public static function conflict(): self
    {
        return new self('metering_conflict', 409, 'Metering operation conflicts with the reservation or prior intent.');
    }

    public static function unavailable(): self
    {
        return new self('billing_unavailable', 503, 'AI metering could not confirm the operation.');
    }
}
