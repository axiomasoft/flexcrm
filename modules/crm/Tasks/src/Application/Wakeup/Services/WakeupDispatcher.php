<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLeasePort;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\StaleWakeupLease;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use Illuminate\Database\Connection;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class WakeupDispatcher
{
    /** @param iterable<WakeupHandlerInterface> $handlers */
    public function __construct(
        private WakeupLeasePort $leases,
        private ExecuteWakeupAction $execute,
        private TenantSqlGuard $guard,
        private LoggerInterface $logger,
        private iterable $handlers,
    ) {}

    /** @return array{completed: int, retried: int, stale: int} */
    public function dispatch(Connection $db, ScopeContext $scope, string $worker, int $perType, int $leaseSeconds): array
    {
        if ($scope->binding?->recoveryGeneration === null || $db->transactionLevel() !== 0
            || $db->selectOne("SELECT current_user = 'crm_core_worker' AND session_user = current_user
                AND current_setting('server_version_num')::int / 10000 = 19 AS ok", [], false)?->ok !== true) {
            throw new LogicException('Wakeup dispatch requires a verified PostgreSQL 19 worker connection.');
        }
        $handlers = $types = [];
        foreach ($this->handlers as $handler) {
            $type = $handler->type();
            if (isset($handlers[$type->value])) {
                throw new LogicException('Duplicate wakeup handler for '.$type->value);
            }
            $types[] = $type;
            $handlers[$type->value] = $handler;
        }

        $counts = ['completed' => 0, 'retried' => 0, 'stale' => 0];
        $claimed = TenantSqlTransaction::run($db, $scope,
            fn (): array => $this->leases->claim($db, $worker, $types, $perType, $leaseSeconds));
        foreach ($claimed as $lease) {
            $type = $lease->wakeup->type->value;
            $this->logger->info('wakeup_lag_seconds', ['wakeup_type' => $type, 'value' => max(0.0, $lease->lagSeconds)]);
            $company = new ScopeContext(
                'flexcrm', $scope->accountId, $scope->incarnation, $lease->companyId, ScopeMode::Scoped,
                [$lease->companyId], null, null, $scope->searchPath, scopeGucNoun: 'company', binding: $scope->binding,
                statementTimeoutMs: max(1, ($leaseSeconds - 1) * 1000),
            );
            try {
                TenantSqlTransaction::run($db, $company, fn () => $this->guard->within($db, $company,
                    fn () => $this->execute->execute($db, $company, $lease, $handlers[$type])));
                $counts['completed']++;
            } catch (StaleWakeupLease) {
                $counts['stale']++;
            } catch (Throwable $failure) {
                $this->logger->warning('wakeup_handler_failed', [
                    'wakeup_id' => $lease->id, 'wakeup_type' => $type, 'error_type' => $failure::class,
                ]);
                $delay = min(900, 5 * (2 ** min(8, $lease->attempts - 1)));
                $retryAt = new DateTimeImmutable('+'.$delay.' seconds');
                $requeued = TenantSqlTransaction::run($db, $company,
                    fn (): bool => $this->leases->complete($db, $lease, WakeupOutcome::Retry, $retryAt, $failure::class));
                $counts[$requeued ? 'retried' : 'stale']++;
            }
        }

        return $counts;
    }
}
