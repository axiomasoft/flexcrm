<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\CrmWakeupRepository;
use Illuminate\Database\ConnectionInterface;

final class PgCrmWakeupRepository implements CrmWakeupRepository
{
    public function ensureTimelineHorizon(ConnectionInterface $db): void
    {
        $db->statement('SELECT crm.ensure_timeline_horizon()');
    }

    public function markRequestSla(ConnectionInterface $db, string $company, string $request): void
    {
        $db->update(<<<'SQL'
            UPDATE crm.crm_requests SET sla_breached_at = pg_catalog.statement_timestamp(),
                version = version + 1, updated_at = pg_catalog.statement_timestamp()
            WHERE company_id = ? AND id = ? AND status IN ('new','triage','qualified') AND archived_at IS NULL
                AND first_responded_at IS NULL AND sla_breached_at IS NULL AND sla_first_response_due_at <= pg_catalog.statement_timestamp()
            SQL, [$company, $request]);
    }

    public function checkRotten(ConnectionInterface $db, string $company, string $deal, DateTimeImmutable $dueAt, ?string $anchorAt, ?string $stageId): void
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT d.id, d.stage_id, d.status, d.archived_at, d.pending_gate_stage_id, d.rotten_snoozed_until, s.rotten_enabled,
                s.rotten_mode, d.stage_entered_at, GREATEST(d.stage_entered_at, a.last_activity_at) AS activity_anchor
            FROM crm.crm_deals d JOIN crm.crm_stages s ON s.id = d.stage_id
            LEFT JOIN crm.crm_activity_rollups a ON a.company_id = d.company_id AND a.entity_type = 'deal' AND a.entity_id = d.id
            WHERE d.company_id = ? AND d.id = ? FOR UPDATE OF d
            SQL, [$company, $deal], false);
        if ($row === null || $row->status !== 'open' || $row->archived_at !== null
            || $row->pending_gate_stage_id !== null || !$row->rotten_enabled
            || ($row->rotten_snoozed_until !== null && new DateTimeImmutable($row->rotten_snoozed_until) > new DateTimeImmutable())) {
            $db->delete('DELETE FROM crm.crm_rotten_queue WHERE company_id = ? AND deal_id = ?', [$company, $deal]);

            return;
        }
        // The scheduling producer supplies the business-calendar deadline and the state it used.
        if ($anchorAt === null || $stageId !== $row->stage_id) {
            return;
        }
        $supplied = new DateTimeImmutable($anchorAt);
        $matchesAnchor = match ($row->rotten_mode) {
            'stage_dwell' => $supplied == new DateTimeImmutable($row->stage_entered_at),
            'no_activity' => $supplied == new DateTimeImmutable($row->activity_anchor),
            'combined' => $supplied == new DateTimeImmutable($row->stage_entered_at)
                || $supplied == new DateTimeImmutable($row->activity_anchor),
            default => false,
        };
        if (!$matchesAnchor) {
            return;
        }

        $deadline = $dueAt->format('Y-m-d\TH:i:s.uP');
        $db->statement(<<<'SQL'
            WITH due AS (SELECT CAST(? AS timestamptz) AS at)
            INSERT INTO crm.crm_rotten_queue (
                company_id, deal_id, pipeline_id, stage_id, owner_id, owner_department_id, rotten_since,
                severity, reason_code, overdue_hours, snoozed_until, detected_at
            )
            SELECT d.company_id, d.id, d.pipeline_id, d.stage_id, d.owner_id, d.owner_department_id, due.at,
                'warning', 'business_hours_elapsed', floor(extract(epoch FROM pg_catalog.statement_timestamp() - due.at) / 3600),
                d.rotten_snoozed_until, pg_catalog.statement_timestamp()
            FROM crm.crm_deals d CROSS JOIN due
            WHERE d.company_id = ? AND d.id = ? AND due.at <= pg_catalog.statement_timestamp()
            ON CONFLICT (company_id, deal_id) DO UPDATE SET pipeline_id = EXCLUDED.pipeline_id,
                stage_id = EXCLUDED.stage_id, owner_id = EXCLUDED.owner_id, owner_department_id = EXCLUDED.owner_department_id,
                rotten_since = EXCLUDED.rotten_since, overdue_hours = EXCLUDED.overdue_hours, snoozed_until = EXCLUDED.snoozed_until
            SQL, [$deadline, $company, $deal]);
    }

    public function reconcileQuotas(ConnectionInterface $db, string $company): void
    {
        $db->statement('SELECT crm.reconcile_entity_quotas(CAST(? AS uuid))', [$company]);
    }
}
