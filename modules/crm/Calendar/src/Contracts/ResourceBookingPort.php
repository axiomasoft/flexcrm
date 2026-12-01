<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface ResourceBookingPort
{
    public function book(Connection $db, string $company, string $actor, string $resource, ?string $event,
        DateTimeImmutable $from, DateTimeImmutable $until, string $key, ?DateTimeImmutable $heldUntil): array;

    public function release(Connection $db, string $company, string $actor, string $id): bool;

    public function expire(Connection $db, string $company, string $id): bool;
}
