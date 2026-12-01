<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface CalendarSyncStore
{
    public function connection(Connection $db, string $id, bool $lock = false): object;

    public function connections(Connection $db, array $calendars): array;

    public function save(Connection $db, string $company, string $id, array $fields): void;

    public function delete(Connection $db, string $company, string $id): void;

    public function lockSync(Connection $db, string $id): void;

    public function map(Connection $db, object $connection, string $uid): object;

    public function mapsByHref(Connection $db, string $id): array;

    public function updateMap(Connection $db, string $id, array $fields): void;

    public function checkpoint(Connection $db, string $id, ?string $cursor): void;

    public function stage(Connection $db, object $event, string $ical, ?string $connectionId = null): void;

    public function acceptRemote(Connection $db, string $connectionId, string $eventId): void;

    public function claim(Connection $db, string $id): ?object;

    public function finish(Connection $db, object $claim, string $status, ?string $etag, ?string $hash): void;

    public function fenceExpiredClaims(Connection $db, string $id): bool;

    public function retryAbsentCreate(Connection $db, object $map): void;

    public function uncertain(Connection $db, object $map): ?object;

    public function recover(Connection $db, object $claim, bool $matched, bool $localDiffers): void;

    public function rotation(Connection $db, string $company, string $id, DateTimeImmutable $now): ?object;
}
