<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgWorkflowWakeups implements WorkflowWakeups
{
    public function schedule(ConnectionInterface $db, string $company, WakeupTypeRegistry $type, string $key,
        string $entityType, string $entityId, DateTimeImmutable $dueAt, array $payload = []): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Workflow wakeups must share the transition transaction.');
        }
        $time = $dueAt->format('Y-m-d\TH:i:s.uP');
        $db->affectingStatement(<<<'SQL'
            INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
            ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased') DO NOTHING
            SQL, [$company, $type->value, $key, $entityType, $entityId, $time, $time, json_encode((object) $payload, JSON_THROW_ON_ERROR)]);
    }

    public function cancelApproval(ConnectionInterface $db, string $company, string $assignmentId, int $epoch): void
    {
        // A leased handler owns its receipt. It will see the changed assignment and complete as obsolete.
        if ($db->selectOne("SELECT current_user = 'crm_core_runtime' AS runtime", [], false)?->runtime !== true) {
            return;
        }
        $db->affectingStatement(<<<'SQL'
            UPDATE tasks.sys_wakeups SET status = 'cancelled', completed_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND entity_type = 'proc.approval_assignment' AND entity_id = ?
                AND wakeup_type IN ('wfl.approval_sla','wfl.approval_escalate') AND dedupe_key = ? AND status = 'pending'
            SQL, [$company, $assignmentId, $assignmentId.':'.$epoch]);
    }
}
