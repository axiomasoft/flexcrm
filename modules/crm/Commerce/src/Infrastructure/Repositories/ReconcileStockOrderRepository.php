<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Host-side repository for order inventory intents and narrow return projections.
 * Never queries cmz_* tables directly (S21).
 */
final readonly class ReconcileStockOrderRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function scope(): ScopeContext
    {
        $scope = $this->database->scope();
        if (! $this->database->isActive()
            || $scope->scopeMode !== ScopeMode::Scoped
            || $scope->scopeId === null
            || $scope->actorId === null
            || $scope->visibleScopeIds !== [$scope->scopeId]
            || $scope->binding?->resourceRef !== 'account:'.$scope->accountId
            || $scope->binding->recoveryGeneration === null
        ) {
            throw new LogicException('A verified single-company CRM transaction is required.');
        }

        return $scope;
    }

    /**
     * Reads the narrow authorized order return projection via crm.read_commerce_order_return_v1.
     *
     * @return null|array{
     *     operation_id: string,
     *     state: string,
     *     return_id: ?string,
     *     next_check_at: ?string,
     *     error_code: ?string
     * }
     */
    public function readOrderReturnProjection(
        string $orderId,
        string $returnRequestRef,
        string $stage,
        ?string $returnId,
        ?string $digest,
        ?string $operationId = null,
    ): ?array {
        return $this->database->run(function () use ($orderId, $returnRequestRef, $stage, $returnId, $digest, $operationId): ?array {
            $scope = $this->scope();
            try {
                $row = $this->database->connection()->selectOne(
                    'SELECT * FROM crm.read_commerce_order_return_v1(?,?,?,?,?,?,?,?,?,?)',
                    [
                        $scope->accountId,
                        $scope->scopeId,
                        $orderId,
                        $returnRequestRef,
                        $stage,
                        $returnId,
                        $digest,
                        $operationId,
                        $scope->incarnation,
                        $scope->binding->recoveryGeneration,
                    ],
                    false,
                );
            } catch (QueryException $error) {
                $message = $error->errorInfo[2] ?? $error->getMessage();
                if ($error->getCode() === 'P0001' && str_contains($message, 'commerce_return_digest_mismatch')) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'commerce.return_digest_mismatch',
                        'Return payload or placement conflicts with existing operation.',
                    );
                }
                if ($error->getCode() === '42501') {
                    throw new DomainProblem(
                        ProblemCategory::Authorization,
                        'commerce.return_forbidden',
                        'Actor or scope is not authorized for this return projection: '.$message,
                    );
                }
                throw $error;
            }

            return $row === null ? null : (array) $row;
        });
    }

    /**
     * Lists recent commerce.order.inventory intents for an order from crm.operation_intents
     * using the caller's own scoped runtime connection (RLS enforced).
     *
     * @return list<array<string, mixed>>
     */
    public function listOrderInventoryIntents(string $orderId): array
    {
        return $this->database->run(function () use ($orderId): array {
            $scope = $this->scope();
            $rows = $this->database->connection()->select(
                <<<'SQL'
                SELECT operation_id, idem_key, state, result_ref, error_code, payload, created_at
                FROM crm.operation_intents
                WHERE account_id = ? AND company_id = ? AND kind = 'commerce.order.inventory' AND subject_id = ?
                ORDER BY created_at DESC, operation_id DESC
                LIMIT 100
                SQL,
                [$scope->accountId, $scope->scopeId, $orderId],
                false,
            );

            return array_map(static function (object $row): array {
                $item = (array) $row;
                if (is_string($item['payload'] ?? null)) {
                    $item['payload'] = json_decode($item['payload'], true, flags: JSON_THROW_ON_ERROR);
                }

                return $item;
            }, $rows);
        });
    }
}
