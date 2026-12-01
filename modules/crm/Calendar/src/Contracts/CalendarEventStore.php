<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface CalendarEventStore
{
    public function event(Connection $db, string $id, bool $lock = false): object;

    public function save(Connection $db, string $company, string $id, array $fields): object;

    public function window(Connection $db, string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array;

    public function beyondHorizon(Connection $db, string $calendar, DateTimeImmutable $until): array;

    public function replaceFuture(Connection $db, object $event, DateTimeImmutable $from, array $instances): void;

    public function overrides(Connection $db, string $id): array;

    public function override(Connection $db, object $event, DateTimeImmutable $occurrence, string $local, array $fields): void;

    public function replaceOverrides(Connection $db, object $event, array $overrides): void;

    public function moveOverrides(Connection $db, object $event, string $newId, DateTimeImmutable $from): void;

    public function respond(Connection $db, string $company, string $id, string $actor, string $status): bool;
}
