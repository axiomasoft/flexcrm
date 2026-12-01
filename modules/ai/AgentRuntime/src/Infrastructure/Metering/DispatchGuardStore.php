<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use FlexChassis\Wire\Signing\WireContext;

interface DispatchGuardStore
{
    public function prepare(WireContext $context, string $run, string $record, string $reservation, string $attempt): void;
    public function acquire(WireContext $context, string $reservation, string $attempt): bool;
    public function mark(WireContext $context, string $reservation, string $attempt, string $state, ?string $job = null): void;
}
