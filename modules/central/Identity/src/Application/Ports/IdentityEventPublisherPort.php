<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

interface IdentityEventPublisherPort
{
    /** @param array<string, mixed> $payload */
    public function append(string $type, string $identity, array $payload, ?string $account = null, ?string $trace = null): void;
}
