<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class SheetTenantTransactions
{
    /** @param Closure(Connection, ScopeContext, Closure): mixed $runInCompany */
    public function __construct(
        private DatabaseManager $database,
        private Closure $runInCompany,
        private TenantSqlGuard $guard,
    ) {}

    /** @template T
     * @param Closure(Connection): T $work
     * @return T
     */
    public function run(ScopeContext $scope, Closure $work): mixed
    {
        return $this->runOn($this->database->connection('pgsql'), $scope, $work);
    }

    /** @template T
     * @param Closure(Connection): T $work
     * @return T
     */
    public function runOn(Connection $db, ScopeContext $scope, Closure $work): mixed
    {
        if ($db->transactionLevel() === 0) {
            return ($this->runInCompany)($db, $scope, $work);
        }
        $active = $this->guard->context($db);
        if ($active->accountId !== $scope->accountId || $active->scopeId !== $scope->scopeId
            || $active->actorId !== $scope->actorId || $active->activeRoleId !== $scope->activeRoleId
            || $active->incarnation !== $scope->incarnation || $active->binding != $scope->binding
            || !$scope->verifyBinding || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || $active->scopeMode !== $scope->scopeMode || $active->visibleScopeIds !== $scope->visibleScopeIds
            || $active->activeRoleSlug !== $scope->activeRoleSlug) {
            throw new LogicException('Workbook scope differs from the active tenant transaction.');
        }

        return $work($db);
    }
}
