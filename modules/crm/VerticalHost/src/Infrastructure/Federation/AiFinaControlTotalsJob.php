<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\ConnectionInterface;

/**
 * Daily zero-kopek Control Totals reconciliation job (`domains/08` §3.5):
 * - Fetches remote `iFina` totals outside any DB transaction (`S04`) via `ProxymaSiblingGateway`.
 * - Compares `COUNT(operation_id)`, `SUM(total_net_minor)`, `SUM(total_vat_minor)`, `SUM(total_gross_minor)`
 *   against `integration.aifina_sync_intents` for `(account_id, company_id, accounting_account_code, period)`.
 * - Persists the run in `integration.aifina_reconciliation_runs` (`diff_gross_minor = crm_gross_minor - aifina_gross_minor`)
 *   and automatically spawns an accountant task in `Tasks` whenever `diff_gross_minor !== 0` or operations are missing.
 */
final readonly class AiFinaControlTotalsJob
{
    /**
     * @param ?Closure(array<string, mixed>): string $discrepancyTaskSpawner `(array $spec): string $taskId`
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ConnectionInterface $db,
        private ProxymaSiblingGateway $gateway,
        private ?Closure $discrepancyTaskSpawner = null,
        private ?Closure $clock = null,
    ) {}

    /**
     * @return array{
     *   id: string,
     *   status: string,
     *   crm_operation_count: int,
     *   aifina_operation_count: int,
     *   crm_net_minor: int,
     *   aifina_net_minor: int,
     *   crm_vat_minor: int,
     *   aifina_vat_minor: int,
     *   crm_gross_minor: int,
     *   aifina_gross_minor: int,
     *   diff_gross_minor: int,
     *   missing_operation_ids: list<string>,
     *   discrepancy_task_id: ?string
     * }
     */
    #[\NoDiscard]
    public function run(
        string $accountId,
        string $companyId,
        string $accountingAccountCode,
        string $periodStart,
        string $periodEnd,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): array {
        // 1. Fetch remote control totals outside DB transaction (S04)
        $remote = $this->gateway->fetchControlTotals(
            accountId: $accountId,
            companyId: $companyId,
            accountingAccountCode: $accountingAccountCode,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
        );

        // 2. Read local CRM sync intents for the period & account code
        $localRows = $this->db->select(
            <<<'SQL'
                SELECT
                    operation_id,
                    total_net_minor,
                    total_vat_minor,
                    total_gross_minor
                FROM integration.aifina_sync_intents
                WHERE account_id = ?
                  AND company_id = ?
                  AND accounting_account_code = ?
                  AND delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed', 'discrepancy_flagged')
                  AND created_at >= (?::date)::timestamptz
                  AND created_at < ((?::date + 1))::timestamptz
                ORDER BY cursor_seq ASC
                SQL,
            [$accountId, $companyId, $accountingAccountCode, $periodStart, $periodEnd],
        );

        $crmCount = 0;
        $crmNet = 0;
        $crmVat = 0;
        $crmGross = 0;
        $crmOpIds = [];

        foreach ($localRows as $row) {
            $arr = (array) $row;
            ++$crmCount;
            $crmNet += (int) ($arr['total_net_minor'] ?? 0);
            $crmVat += (int) ($arr['total_vat_minor'] ?? 0);
            $crmGross += (int) ($arr['total_gross_minor'] ?? 0);
            $opId = (string) ($arr['operation_id'] ?? '');
            if ($opId !== '') {
                $crmOpIds[] = $opId;
            }
        }

        $remoteSet = array_fill_keys($remote['operation_ids'], true);
        $missingOpIds = [];
        foreach ($crmOpIds as $crmOpId) {
            if (! isset($remoteSet[$crmOpId])) {
                $missingOpIds[] = $crmOpId;
            }
        }

        $diffGross = $crmGross - $remote['gross_minor'];
        $diffNet = $crmNet - $remote['net_minor'];
        $diffVat = $crmVat - $remote['vat_minor'];
        $countDiff = $crmCount - $remote['operation_count'];

        $zeroDrift = $diffGross === 0
            && $diffNet === 0
            && $diffVat === 0
            && $countDiff === 0
            && $missingOpIds === [];

        $status = $zeroDrift ? 'matched_zero_drift' : 'discrepancy_detected';
        $discrepancyTaskId = null;

        if (! $zeroDrift && $this->discrepancyTaskSpawner !== null) {
            $discrepancyTaskId = ($this->discrepancyTaskSpawner)([
                'account_id' => $accountId,
                'company_id' => $companyId,
                'accounting_account_code' => $accountingAccountCode,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'diff_gross_minor' => $diffGross,
                'missing_operation_ids' => $missingOpIds,
            ]);
        }

        $runId = UuidV7::generate();
        $executedAtIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $pgUuidArrayLiteral = '{'.implode(',', $missingOpIds).'}';

        $this->db->statement(
            <<<'SQL'
                INSERT INTO integration.aifina_reconciliation_runs (
                    id,
                    account_id,
                    company_id,
                    period_start,
                    period_end,
                    accounting_account_code,
                    crm_operation_count,
                    aifina_operation_count,
                    crm_net_minor,
                    aifina_net_minor,
                    crm_vat_minor,
                    aifina_vat_minor,
                    crm_gross_minor,
                    aifina_gross_minor,
                    status,
                    missing_operation_ids,
                    discrepancy_task_id,
                    executed_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::uuid[], ?, ?)
                SQL,
            [
                $runId,
                $accountId,
                $companyId,
                $periodStart,
                $periodEnd,
                $accountingAccountCode,
                $crmCount,
                $remote['operation_count'],
                $crmNet,
                $remote['net_minor'],
                $crmVat,
                $remote['vat_minor'],
                $crmGross,
                $remote['gross_minor'],
                $status,
                $pgUuidArrayLiteral,
                $discrepancyTaskId,
                $executedAtIso,
            ],
        );

        return [
            'id' => $runId,
            'status' => $status,
            'crm_operation_count' => $crmCount,
            'aifina_operation_count' => $remote['operation_count'],
            'crm_net_minor' => $crmNet,
            'aifina_net_minor' => $remote['net_minor'],
            'crm_vat_minor' => $crmVat,
            'aifina_vat_minor' => $remote['vat_minor'],
            'crm_gross_minor' => $crmGross,
            'aifina_gross_minor' => $remote['gross_minor'],
            'diff_gross_minor' => $diffGross,
            'missing_operation_ids' => $missingOpIds,
            'discrepancy_task_id' => $discrepancyTaskId,
        ];
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
