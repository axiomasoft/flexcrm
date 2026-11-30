<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface PolicyEpochPublisherPort
{
    public function afterCommit(object $tx, string $outboxId): void;

    public function drainPending(): void;

    public function publishPending(string $outboxId): void;
}
