<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

use Closure;
use Flex\Kernel\Database\IsolationLevel;
use Flex\Kernel\Database\TenantSqlTransaction;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Bus\BusInTransactionGuard;
use Illuminate\Database\ConnectionInterface;
use PDO;

/**
 * ModularBox in-process cross-module operation executor.
 *
 * Enforces:
 * - `BusInTransactionGuard` BEFORE opening Tx1 (`bus_in_transaction` HTTP 409).
 * - `SET LOCAL ROLE <prefix>_runtime` strictly as the FIRST statement inside `TenantSqlTransaction::run` (Tx1),
 *   NEVER in Tx0.
 * - Fresh transaction-local PostgreSQL GUCs (`flexcrm.*` and `search_path`) on every hop.
 */
final class BoxLocalOperationExecutor
{
    /** @var list<array{operation_id: string, transport: string, http_calls: int, role: string, tx1_statements: list<string>}> */
    private array $traces = [];

    public function __construct(
        private readonly BoxOperationRoleResolver $roleResolver,
        private readonly BusInTransactionGuard $transactionGuard = new BusInTransactionGuard(topology: RuntimeTopology::ModularBox),
    ) {}

    /**
     * @template TReturn
     *
     * @param  Closure(ConnectionInterface, ScopeContext): TReturn  $handler
     * @param  array<string, string>  $gucs
     * @return TReturn
     */
    public function execute(
        ConnectionInterface $connection,
        string $operationId,
        ScopeContext $scopeContext,
        Closure $handler,
        array $gucs = [],
        bool $isMutation = true,
        bool $allowInTransaction = false,
        ?IsolationLevel $isolation = null,
    ): mixed {
        $this->transactionGuard->assertDispatchAllowed(
            operationId: $operationId,
            route: 'local',
            isMutation: $isMutation,
            allowInTransaction: $allowInTransaction,
        );

        (new BusInTransactionGuard(
            static fn (): array => [$connection],
            topology: RuntimeTopology::ModularBox,
        ))->assertDispatchAllowed(
            operationId: $operationId,
            route: 'local',
            isMutation: $isMutation,
            allowInTransaction: $allowInTransaction,
        );

        $role = $this->roleResolver->resolveRole($operationId);
        $searchPath = $this->roleResolver->resolveSearchPath($role);
        $tx1Statements = [];

        $effectiveGucs = array_merge([
            'search_path' => $searchPath,
            'flexcrm.account_id' => $scopeContext->accountId,
            'flexcrm.company_id' => $scopeContext->scopeId ?? $scopeContext->accountId,
            'flexcrm.company_mode' => $scopeContext->scopeMode->value,
            'flexcrm.visible_company_ids' => '{'.implode(',', $scopeContext->visibleScopeIds).'}',
            'flexcrm.actor_id' => $scopeContext->actorId ?? '',
            'flexcrm.active_role_id' => $scopeContext->activeRoleId ?? '',
        ], $gucs);

        $result = TenantSqlTransaction::run(
            $connection,
            null,
            $handler,
            $isolation,
            customInitializer: static function (PDO $pdo) use ($role, $effectiveGucs, $scopeContext, &$tx1Statements): array {
                // CRITICAL INVARIANT (K12/ADR-012): SET LOCAL ROLE strictly FIRST in Tx1 (static SQL literals only).
                $tx1Statements[] = self::applyStaticLocalRole($pdo, $role);

                $gucStmt = $pdo->prepare('SELECT pg_catalog.set_config(?, ?, true)');
                foreach ($effectiveGucs as $name => $value) {
                    $gucStmt->execute([$name, $value]);
                    $tx1Statements[] = 'set_config:'.$name;
                }

                $pidStmt = $pdo->query('SELECT pg_catalog.pg_backend_pid()');
                $pid = $pidStmt !== false ? (int) $pidStmt->fetchColumn() : 0;

                return [
                    'context' => $scopeContext,
                    'backendPid' => $pid,
                ];
            },
        );

        $this->traces[] = [
            'operation_id' => $operationId,
            'transport' => 'local',
            'http_calls' => 0,
            'role' => $role,
            'tx1_statements' => $tx1Statements,
        ];

        return $result;
    }

    /**
     * @return list<array{operation_id: string, transport: string, http_calls: int, role: string, tx1_statements: list<string>}>
     */
    public function traces(): array
    {
        return $this->traces;
    }

    /**
     * @return ?array{operation_id: string, transport: string, http_calls: int, role: string, tx1_statements: list<string>}
     */
    public function lastTrace(): ?array
    {
        return $this->traces === [] ? null : $this->traces[array_key_last($this->traces)];
    }

    public function resetTraces(): void
    {
        $this->traces = [];
    }

    private static function applyStaticLocalRole(PDO $pdo, string $role): string
    {
        switch ($role) {
            case 'crm_core_runtime':
                $pdo->exec('SET LOCAL ROLE crm_core_runtime');

                return 'SET LOCAL ROLE crm_core_runtime';
            case 'office_files_runtime':
                $pdo->exec('SET LOCAL ROLE office_files_runtime');

                return 'SET LOCAL ROLE office_files_runtime';
            case 'messenger_runtime':
                $pdo->exec('SET LOCAL ROLE messenger_runtime');

                return 'SET LOCAL ROLE messenger_runtime';
            case 'feed_runtime':
                $pdo->exec('SET LOCAL ROLE feed_runtime');

                return 'SET LOCAL ROLE feed_runtime';
            case 'ai_gateway_runtime':
                $pdo->exec('SET LOCAL ROLE ai_gateway_runtime');

                return 'SET LOCAL ROLE ai_gateway_runtime';
            case 'cms_runtime':
                $pdo->exec('SET LOCAL ROLE cms_runtime');

                return 'SET LOCAL ROLE cms_runtime';
            default:
                throw new \InvalidArgumentException(sprintf('Unsupported ModularBox runtime role: "%s".', $role));
        }
    }
}
