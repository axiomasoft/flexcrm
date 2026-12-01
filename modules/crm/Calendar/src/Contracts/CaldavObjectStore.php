<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use Illuminate\Database\Connection;

interface CaldavObjectStore
{
    public function byUri(Connection $db, string $calendar, string $uri): ?object;

    public function byUid(Connection $db, string $calendar, string $uid): ?object;

    public function objects(Connection $db, string $calendar): array;

    public function changes(Connection $db, object $calendar, ?string $token, ?int $limit): ?array;

    public function recordChange(Connection $db, object $event, string $uri, string $kind): void;

    public function hasActiveResourceBookings(Connection $db, object $event): bool;

    public function releaseEventBookings(Connection $db, object $event): void;
}
