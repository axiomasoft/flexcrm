<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Quotas;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

final readonly class QuotaCounterReconciler
{
    public const int INTERVAL_SECONDS = 6 * 60 * 60;

    public function __construct(private ScopedDatabasePort $database) {}

    /**
     * Compare one company in one MVCC snapshot. A counter changed by a concurrent
     * entity mutation is measured on a later pass. Drift is recorded for investigation.
     */
    public function reconcileDepartments(string $account, UuidInterface $company): ?string
    {
        return $this->database->run(function () use ($account, $company): ?string {
            $scope = $this->database->scope();
            $id = $company->toString();
            if ($scope->accountId !== $account || $scope->scopeId !== $id || !in_array($id, $scope->visibleScopeIds, true)) {
                throw new WireError('tenant_scope_mismatch', 403, 'Reconciliation requires the verified company scope.');
            }

            return $this->database->connection()->scalar(
                'SELECT access.reconcile_department_quota_v1()::text', [], useReadPdo: false,
            );
        });
    }

    public function reconcileCurrentScope(): ?string
    {
        $scope = $this->database->scope();
        if ($scope->scopeId === null) {
            return null;
        }

        return $this->reconcileDepartments($scope->accountId, Uuid::fromString($scope->scopeId));
    }
}
