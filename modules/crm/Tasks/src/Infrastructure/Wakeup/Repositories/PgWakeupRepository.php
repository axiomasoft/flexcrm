<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgWakeupRepository implements WakeupScheduler
{
    public function __construct(
        private readonly ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    public function schedule(ConnectionInterface $db, string $companyId, WakeupSchedule $wakeup): string
    {
        $this->requireTransaction($db);
        $dueAt = $wakeup->dueAt->format('Y-m-d\TH:i:s.uP');
        $bindings = [
            $companyId,
            $wakeup->type->value,
            $wakeup->dedupeKey,
            $wakeup->entityType,
            $wakeup->entityId,
            $dueAt,
            $dueAt,
            json_encode($wakeup->payload, JSON_THROW_ON_ERROR),
        ];

        $row = $this->hasV2Wakeups($db)
            ? $db->selectOne(<<<'SQL'
                INSERT INTO tasks.wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
                ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased')
                DO SELECT FOR NO KEY UPDATE
                RETURNING id
                SQL, $bindings, false)
            : $db->selectOne(<<<'SQL'
                INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
                ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased')
                DO SELECT FOR NO KEY UPDATE
                RETURNING id
                SQL, $bindings, false);

        return is_object($row) && isset($row->id)
            ? (string) $row->id
            : throw new LogicException('Wakeup schedule did not return an ID.');
    }

    public function cancel(ConnectionInterface $db, string $companyId, WakeupTypeRegistry $type, string $dedupeKey): ?string
    {
        $this->requireTransaction($db);
        WakeupSchedule::assertKey($dedupeKey);
        $bindings = [$companyId, $type->value, $dedupeKey];

        if ($this->hasV2Wakeups($db)) {
            $cancelSql = static fn (): ?object => $db->selectOne(<<<'SQL'
                UPDATE tasks.wakeups
                   SET status = 'cancelled',
                       completed_at = pg_catalog.clock_timestamp(),
                       lease_owner = NULL,
                       lease_token = NULL,
                       lease_expires_at = NULL
                 WHERE company_id = ?
                   AND wakeup_type = ?
                   AND dedupe_key = ?
                   AND status IN ('pending', 'leased')
                RETURNING id
                SQL, $bindings, false);
            $row = $this->stateGuard !== null
                ? $this->stateGuard->runGuarded('tasks.wakeup', ['tasks.wakeups'], $cancelSql, $db)
                : $cancelSql();
        } else {
            $cancelSql = static fn (): ?object => $db->selectOne(<<<'SQL'
                UPDATE tasks.sys_wakeups
                   SET status = 'cancelled',
                       completed_at = pg_catalog.clock_timestamp(),
                       lease_owner = NULL,
                       lease_token = NULL,
                       lease_expires_at = NULL
                 WHERE company_id = ?
                   AND wakeup_type = ?
                   AND dedupe_key = ?
                   AND status IN ('pending', 'leased')
                RETURNING id
                SQL, $bindings, false);
            $row = $this->stateGuard !== null
                ? $this->stateGuard->runGuarded('tasks.wakeup', ['tasks.sys_wakeups'], $cancelSql, $db)
                : $cancelSql();
        }

        return is_object($row) && isset($row->id) ? (string) $row->id : null;
    }

    private function hasV2Wakeups(ConnectionInterface $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('tasks.wakeups') IS NOT NULL", [], false);
    }

    private function requireTransaction(ConnectionInterface $db): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Wakeup scheduling requires a tenant transaction.');
        }
    }
}
