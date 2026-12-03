<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Ports;

interface SalesEventPublisher
{
    /** @param array<string, mixed> $payload */
    public function publish(string $event, string $entity, string $id, int $version, array $payload): void;
}
