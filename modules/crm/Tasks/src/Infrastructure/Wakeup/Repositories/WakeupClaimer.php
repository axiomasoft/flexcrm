<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLeasePort;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final class WakeupClaimer implements WakeupLeasePort
{
    public function claim(ConnectionInterface $db, string $worker, array $types, int $perType, int $leaseSeconds): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT w.*, extract(epoch FROM (pg_catalog.clock_timestamp() - w.due_at)) AS lag_seconds
            FROM tasks.claim_wakeup_batch_v1(?, CAST(? AS text[]), ?, ?) w
            ORDER BY w.attempts, w.due_at, w.id
            SQL, [$worker, '{'.implode(',', array_column($types, 'value')).'}', $perType, $leaseSeconds], false);

        return array_map(static fn (stdClass $row): WakeupContext => new WakeupContext(
            $row->id, $row->company_id,
            new WakeupSchedule(WakeupTypeRegistry::from($row->wakeup_type), $row->dedupe_key, $row->entity_type,
                $row->entity_id, new DateTimeImmutable($row->due_at), json_decode($row->payload_json, flags: JSON_THROW_ON_ERROR)),
            $row->lease_owner, (string) $row->lease_token, new DateTimeImmutable($row->lease_expires_at),
            (int) $row->attempts, (float) $row->lag_seconds,
        ), $rows);
    }

    public function renew(ConnectionInterface $db, WakeupContext $lease, int $leaseSeconds): bool
    {
        return $this->succeeded($db->selectOne(
            'SELECT tasks.renew_wakeup_lease_v1(?, ?, ?, ?) AS ok',
            [$lease->id, $lease->workerId, $lease->leaseToken, $leaseSeconds], false,
        ));
    }

    public function active(ConnectionInterface $db, WakeupContext $lease): bool
    {
        return $this->succeeded($db->selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM tasks.sys_wakeups
                WHERE id = ? AND company_id = ? AND status = 'leased' AND lease_owner = ? AND lease_token = ?
                    AND lease_expires_at > pg_catalog.clock_timestamp()
            ) AS ok
            SQL, [$lease->id, $lease->companyId, $lease->workerId, $lease->leaseToken], false));
    }

    public function complete(ConnectionInterface $db, WakeupContext $lease, WakeupOutcome $outcome,
        ?DateTimeImmutable $retryAt = null, ?string $error = null): bool
    {
        return $this->succeeded($db->selectOne(
            'SELECT tasks.complete_wakeup_v1(?, ?, ?, ?, ?, ?) AS ok',
            [$lease->id, $lease->workerId, $lease->leaseToken, $outcome->value, $retryAt?->format('Y-m-d\TH:i:s.uP'), $error],
            false,
        ));
    }

    private function succeeded(?object $result): bool
    {
        return in_array($result->ok ?? null, [true, 't', 1, '1'], true);
    }
}
