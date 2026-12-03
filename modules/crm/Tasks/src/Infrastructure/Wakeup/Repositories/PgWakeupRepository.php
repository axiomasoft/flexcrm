<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories;

use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgWakeupRepository implements WakeupScheduler
{
    public function schedule(ConnectionInterface $db, string $companyId, WakeupSchedule $wakeup): string
    {
        $this->requireTransaction($db);
        $dueAt = $wakeup->dueAt->format('Y-m-d\TH:i:s.uP');
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
            ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased')
            DO SELECT FOR NO KEY UPDATE
            RETURNING id
            SQL, [
                $companyId, $wakeup->type->value, $wakeup->dedupeKey, $wakeup->entityType, $wakeup->entityId,
                $dueAt, $dueAt, json_encode($wakeup->payload, JSON_THROW_ON_ERROR),
            ], false);

        return $row->id ?? throw new LogicException('Wakeup schedule did not return an ID.');
    }

    public function cancel(ConnectionInterface $db, string $companyId, WakeupTypeRegistry $type, string $dedupeKey): ?string
    {
        $this->requireTransaction($db);
        WakeupSchedule::assertKey($dedupeKey);
        $row = $db->selectOne(<<<'SQL'
            UPDATE tasks.sys_wakeups SET status = 'cancelled', completed_at = pg_catalog.clock_timestamp(),
                lease_owner = NULL, lease_token = NULL, lease_expires_at = NULL
            WHERE company_id = ? AND wakeup_type = ? AND dedupe_key = ? AND status IN ('pending', 'leased')
            RETURNING id
            SQL, [$companyId, $type->value, $dedupeKey], false);

        return $row->id ?? null;
    }

    private function requireTransaction(ConnectionInterface $db): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Wakeup scheduling requires a tenant transaction.');
        }
    }
}
