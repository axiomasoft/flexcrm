<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Modules\Sales\Infrastructure\Outbox\SalesOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `sales.deals` and `sales.deal_quote_snapshots` with OCC and `StateMachineSqlGuard`.
 */
final readonly class PgDealRepository implements DealRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        ConnectionInterface|Closure $connection,
        private ?SalesOutboxPublisher $outbox = null,
        private StateMachineSqlGuard $sqlGuard = new StateMachineSqlGuard(),
    ) {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findById(string $companyId, string $dealId): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.deals WHERE company_id = ? AND id = ?',
            [$companyId, $dealId],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function findForUpdate(string $companyId, string $dealId): ?array
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM sales.deals WHERE company_id = ? AND id = ? FOR NO KEY UPDATE',
            [$companyId, $dealId],
            false,
        );

        return $row !== null ? (array) $row : null;
    }

    public function create(array $attributes, OperationContext $ctx): array
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.deals (
                id, company_id, pipeline_id, stage_id, source_lead_id, client_company_id,
                owner_user_id, dept_path, title, status, amount_minor, amount_currency, custom_fields, version
            )
            VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid),
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS ext.ltree),
                ?, ?, ?, ?, CAST(? AS jsonb), 1
            )
            RETURNING *
            SQL,
            [
                $attributes['id'],
                $attributes['company_id'],
                $attributes['pipeline_id'],
                $attributes['stage_id'],
                $attributes['source_lead_id'] ?? null,
                $attributes['client_company_id'] ?? null,
                $attributes['owner_user_id'],
                (string) ($attributes['dept_path'] ?? 'root'),
                $attributes['title'],
                (string) ($attributes['status'] ?? 'open'),
                (int) ($attributes['amount_minor'] ?? 0),
                (string) ($attributes['amount_currency'] ?? 'RUB'),
                json_encode($attributes['custom_fields'] ?? (object) [], JSON_THROW_ON_ERROR),
            ],
            false,
        );

        return $row !== null ? (array) $row : $attributes + ['version' => 1];
    }

    public function saveWithVersion(string $companyId, string $dealId, int $expectedVersion, array $changes): array
    {
        $db = ($this->connection)();
        $setClauses = [];
        $bindings = [];

        foreach (['title', 'amount_minor', 'amount_currency', 'client_company_id'] as $column) {
            if (array_key_exists($column, $changes)) {
                $setClauses[] = "{$column} = ?";
                $bindings[] = $changes[$column];
            }
        }

        $setClauses[] = 'version = version + 1';
        $setClauses[] = 'updated_at = pg_catalog.clock_timestamp()';
        $bindings[] = $companyId;
        $bindings[] = $dealId;
        $bindings[] = $expectedVersion;

        $sql = sprintf(
            'UPDATE sales.deals SET %s WHERE company_id = ? AND id = ? AND version = ? RETURNING *',
            implode(', ', $setClauses),
        );

        $updated = $db->selectOne($sql, $bindings, false);
        if ($updated === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Deal was modified concurrently; reload and retry.',
                context: ['deal_id' => $dealId, 'expected_version' => $expectedVersion],
            );
        }

        return (array) $updated;
    }

    public function saveStageTransition(string $companyId, string $dealId, int $expectedVersion, array $changes): array
    {
        $db = ($this->connection)();

        return $this->sqlGuard->runGuarded(
            entityType: 'sales.deal',
            allowedTables: ['sales.deals'],
            callback: function () use ($db, $companyId, $dealId, $expectedVersion, $changes): array {
                $updated = $db->selectOne(
                    <<<'SQL'
                    UPDATE sales.deals
                    SET stage_id = CAST(? AS uuid),
                        status = ?,
                        lost_reason_code = ?,
                        pending_gate_stage_id = CAST(? AS uuid),
                        closed_at = CAST(? AS timestamptz),
                        version = version + 1,
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = ? AND id = ? AND version = ?
                    RETURNING *
                    SQL,
                    [
                        $changes['stage_id'],
                        $changes['status'],
                        $changes['lost_reason_code'] ?? null,
                        $changes['pending_gate_stage_id'] ?? null,
                        $changes['closed_at'] ?? null,
                        $companyId,
                        $dealId,
                        $expectedVersion,
                    ],
                    false,
                );

                if ($updated === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'sales.version_conflict',
                        detail: 'Deal stage transition failed due to concurrent modification.',
                        context: ['deal_id' => $dealId, 'expected_version' => $expectedVersion],
                    );
                }

                return (array) $updated;
            },
            db: $db,
            gucName: 'flexcrm.fsm_guard_token',
        );
    }

    public function saveQuoteSnapshot(array $snapshot): array
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.deal_quote_snapshots (
                id, company_id, deal_id, commerce_quote_id, quote_version,
                total_net_minor, total_vat_minor, total_gross_minor,
                currency, snapshot_json, synced_at
            )
            VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?,
                ?, ?, ?,
                ?, CAST(? AS jsonb), COALESCE(CAST(? AS timestamptz), pg_catalog.clock_timestamp())
            )
            ON CONFLICT (company_id, deal_id, commerce_quote_id) DO UPDATE
            SET quote_version = EXCLUDED.quote_version,
                total_net_minor = EXCLUDED.total_net_minor,
                total_vat_minor = EXCLUDED.total_vat_minor,
                total_gross_minor = EXCLUDED.total_gross_minor,
                currency = EXCLUDED.currency,
                snapshot_json = EXCLUDED.snapshot_json,
                synced_at = EXCLUDED.synced_at
            WHERE EXCLUDED.quote_version >= sales.deal_quote_snapshots.quote_version
            RETURNING *
            SQL,
            [
                $snapshot['id'],
                $snapshot['company_id'],
                $snapshot['deal_id'],
                $snapshot['commerce_quote_id'],
                (int) ($snapshot['quote_version'] ?? 1),
                $snapshot['total_net_minor'],
                $snapshot['total_vat_minor'],
                $snapshot['total_gross_minor'],
                $snapshot['currency'],
                $snapshot['snapshot_json'],
                $snapshot['synced_at'] ?? null,
            ],
            false,
        );

        return $row !== null ? (array) $row : $snapshot;
    }

    public function publishEvent(DomainEvent $event, OperationContext $ctx): void
    {
        if ($this->outbox !== null) {
            $_receipt = $this->outbox->publishDomainEvent($event, $ctx);
        }
    }

    public function search(
        string $companyId,
        ?string $query = null,
        ?string $pipelineId = null,
        ?string $stageId = null,
        int $limit = 25,
        ?string $after = null,
    ): array {
        $db = ($this->connection)();
        $clauses = ['company_id = ?'];
        $params = [$companyId];

        if ($query !== null && trim($query) !== '') {
            $clauses[] = 'title ILIKE ?';
            $params[] = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($query)).'%';
        }
        if ($pipelineId !== null && $pipelineId !== '') {
            $clauses[] = 'pipeline_id = CAST(? AS uuid)';
            $params[] = $pipelineId;
        }
        if ($stageId !== null && $stageId !== '') {
            $clauses[] = 'stage_id = CAST(? AS uuid)';
            $params[] = $stageId;
        }
        if ($after !== null && $after !== '') {
            $clauses[] = 'id > CAST(? AS uuid)';
            $params[] = $after;
        }

        $params[] = max(1, min(100, $limit));
        $sql = 'SELECT * FROM sales.deals WHERE '.implode(' AND ', $clauses).' ORDER BY id ASC LIMIT ?';
        $rows = $db->select($sql, $params, false);

        return array_map(static fn (object $r): array => (array) $r, $rows);
    }

    public function pipelineAnalytics(string $companyId, ?string $pipelineId = null): array
    {
        $db = ($this->connection)();
        $params = [$companyId];
        $pipelineFilter = '';
        if ($pipelineId !== null && $pipelineId !== '') {
            $pipelineFilter = ' AND pipeline_id = CAST(? AS uuid)';
            $params[] = $pipelineId;
        }

        $rows = $db->select(
            "SELECT stage_id, COUNT(*)::bigint AS deal_count, COALESCE(SUM(amount_minor), 0)::bigint AS total_amount_minor, COALESCE(MAX(amount_currency), 'RUB') AS currency, SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END)::bigint AS won_count FROM sales.deals WHERE company_id = ?{$pipelineFilter} GROUP BY stage_id",
            $params,
            false,
        );

        $totalDeals = 0;
        $wonDeals = 0;
        $totalAmountMinor = 0;
        $currency = 'RUB';
        $stages = [];

        foreach ($rows as $row) {
            $r = (array) $row;
            $cnt = (int) ($r['deal_count'] ?? 0);
            $won = (int) ($r['won_count'] ?? 0);
            $amt = (int) ($r['total_amount_minor'] ?? 0);
            $cur = (string) ($r['currency'] ?? 'RUB');
            $totalDeals += $cnt;
            $wonDeals += $won;
            $totalAmountMinor += $amt;
            $currency = $cur;
            $stages[] = [
                'stage_id' => (string) $r['stage_id'],
                'deal_count' => $cnt,
                'total_amount_minor' => $amt,
                'currency' => $cur,
            ];
        }

        return [
            'total_deals' => $totalDeals,
            'won_deals' => $wonDeals,
            'total_amount_minor' => $totalAmountMinor,
            'currency' => $currency,
            'stages' => $stages,
        ];
    }
}
