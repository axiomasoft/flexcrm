<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

final readonly class ConfirmationDispatch
{
    /** @param array<string, mixed>|null $response */
    public function __construct(public bool $resume = false, public ?array $response = null, public int $status = 200) {}
}
