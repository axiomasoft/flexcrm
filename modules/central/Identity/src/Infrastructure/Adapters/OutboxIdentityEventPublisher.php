<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Adapters;

use FlexCrm\Modules\Identity\Application\Ports\IdentityEventPublisherPort;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\Identity\Infrastructure\IdentityEvents;

final readonly class OutboxIdentityEventPublisher implements IdentityEventPublisherPort
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityEvents $events,
    ) {}

    public function append(string $type, string $identity, array $payload, ?string $account = null, ?string $trace = null): void
    {
        $this->events->append($this->database->connection(), $type, $identity, $payload, $account, $trace);
    }
}
