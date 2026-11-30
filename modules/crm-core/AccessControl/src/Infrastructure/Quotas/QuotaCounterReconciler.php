<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Quotas;

use Brick\Math\BigInteger;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Ramsey\Uuid\UuidInterface;

final readonly class QuotaCounterReconciler
{
    public const int INTERVAL_SECONDS = 6 * 60 * 60;

    public function __construct(private OrgTransactionPort $transactions, private PgConnectionResolver $connections) {}

    /**
     * Compare one company in one MVCC snapshot. A counter changed by a concurrent
     * entity mutation is measured on a later pass. Drift is recorded for investigation.
     */
    public function reconcileDepartments(string $account, UuidInterface $company): ?string
    {
        return $this->transactions->run(function () use ($account, $company): ?string {
            $scope = $this->transactions->scope();
            $id = $company->toString();
            if ($scope->accountId !== $account || $scope->scopeId !== $id || !in_array($id, $scope->visibleScopeIds, true)) {
                throw new WireError('tenant_scope_mismatch', 403, 'Reconciliation requires the verified company scope.');
            }

            $db = $this->connections->connection();
            $row = $db->selectOne(<<<'SQL'
                SELECT counter.current_count::text AS recorded, counter.updated_at::text AS version,
                    (SELECT count(*)::text FROM org.org_departments WHERE company_id = ?::uuid AND deleted_at IS NULL) AS actual
                FROM access.acc_quota_counters AS counter
                WHERE counter.company_id = ?::uuid AND counter.metric_key = 'org.departments.active'
                SQL, [$id, $id], useReadPdo: false);
            if ($row === null) {
                return null;
            }
            if ($db->scalar("SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended('quota:' || ? || ':org.departments.active', 6051))",
                [$id], false) !== true) {
                return null;
            }

            $drift = (string) BigInteger::of($row->actual)->minus($row->recorded);
            $updated = $db->update(<<<'SQL'
                UPDATE access.acc_quota_counters
                SET reconciled_at = pg_catalog.clock_timestamp(), last_drift_delta = ?::numeric(38,0)
                WHERE company_id = ?::uuid AND metric_key = 'org.departments.active'
                    AND updated_at IS NOT DISTINCT FROM ?::timestamptz AND current_count = ?::numeric(38,0)
                SQL, [$drift, $id, $row->version, $row->recorded]);

            return $updated === 1 ? $drift : null;
        });
    }
}
