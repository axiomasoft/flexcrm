<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use DateTimeImmutable;

interface ActivityStream
{
    /** @return list<array<string,mixed>> */
    public function candidates(?string $cursor, int $limit): array;

    public function record(string $eventId, DateTimeImmutable $at, string $companyId, string $domain, string $entityType,
        string $entityId, string $eventType): void;
}
