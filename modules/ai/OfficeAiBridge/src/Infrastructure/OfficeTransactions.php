<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext};
use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficeExecutionScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Contracts\TransactionRunner;

final class OfficeTransactions implements TransactionRunner
{
    private ?Connection $active = null;

    /** @var list<Closure(): void> */
    private array $callbacks = [];

    public function __construct(private readonly OfficeExecutionScope $scope, private readonly DatabaseManager $database) {}

    public function connection(): Connection
    {
        return $this->database->connection(config('vaulter-ai.database.connection'));
    }

    public static function tenantScope(ScopeContext $scope): ScopeContext
    {
        if (!$scope->verifyBinding || $scope->binding === null || $scope->scopeId === null
            || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company') {
            throw new AccessDeniedHttpException('office_scope_required');
        }

        return new ScopeContext(
            'flexcrm', $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->scopeMode,
            $scope->visibleScopeIds, $scope->actorId, $scope->activeRoleId, SchemaSearchPath::from(['files', 'ai', 'ext']),
            extensionGucs: array_replace($scope->extensionGucs, ['vaulter.tenant_id' => $scope->scopeId]),
            activeRoleSlug: $scope->activeRoleSlug, scopeGucNoun: 'company', binding: $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }

    public function run(Connection $connection, Closure $callback, ?string $tenantId = null, int $attempts = 3): mixed
    {
        $scope = $this->scope->current()->scope;
        if ($connection !== $this->connection() || ($tenantId !== null && $tenantId !== $scope->scopeId)) {
            throw new AccessDeniedHttpException('office_tenant_mismatch');
        }
        if ($this->active === $connection) {
            $offset = count($this->callbacks);
            try {
                return TenantSqlTransaction::run($connection, self::tenantScope($scope), $callback);
            } catch (\Throwable $failure) {
                $this->callbacks = array_slice($this->callbacks, 0, $offset);
                throw $failure;
            }
        }
        if ($this->active !== null || $connection->transactionLevel() !== 0) {
            throw new LogicException('Office requires ownership of its outer transaction.');
        }

        $this->active = $connection;
        try {
            $result = TenantSqlTransaction::run($connection, self::tenantScope($scope), $callback);
            $callbacks = $this->callbacks;
        } finally {
            $this->callbacks = [];
            $this->active = null;
        }
        foreach ($callbacks as $work) {
            $work();
        }

        return $result;
    }

    public function afterCommit(Connection $connection, Closure $callback): void
    {
        if ($this->active === $connection) {
            $this->callbacks[] = $callback;
        } elseif ($connection->transactionLevel() === 0) {
            $callback();
        } else {
            throw new LogicException('Unmanaged Office transaction.');
        }
    }
}
