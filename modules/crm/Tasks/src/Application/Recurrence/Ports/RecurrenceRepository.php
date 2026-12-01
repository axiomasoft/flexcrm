<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use Illuminate\Database\ConnectionInterface;

interface RecurrenceRepository
{
    /** @param array<string, mixed> $fields */
    public function create(ConnectionInterface $db, string $company, string $actor, array $fields): string;

    public function find(ConnectionInterface $db, string $company, string $id, bool $lock = false): ?RecurrenceRule;

    /** @return array{id: string, was_inserted: bool} */
    public function insertOccurrence(ConnectionInterface $db, RecurrenceRule $rule, string $key, DateTimeImmutable $dueAt): array;

    /** @param array{title?: string, description?: ?string, status?: string} $changes */
    public function update(ConnectionInterface $db, RecurrenceRule $rule, array $changes): void;

    public function advance(ConnectionInterface $db, RecurrenceRule $rule, DateTimeImmutable $through): void;

    public function schedule(ConnectionInterface $db, string $company, WakeupSchedule $wakeup): string;
}
