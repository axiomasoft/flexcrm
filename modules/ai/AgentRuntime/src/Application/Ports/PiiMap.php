<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;
use FlexCrm\Modules\AgentRuntime\Domain\SealedPayload;

interface PiiMap
{
    /** Returns the canonical placeholder, or null if the randomly generated slot is already allocated. */
    public function save(RunContext $run, string $category, string $slot, string $placeholder, string $blind, string $subject, SealedPayload $payload): ?string;

    public function find(RunContext $run, string $placeholder): ?SealedPayload;

    public function exists(RunContext $run): bool;
}
