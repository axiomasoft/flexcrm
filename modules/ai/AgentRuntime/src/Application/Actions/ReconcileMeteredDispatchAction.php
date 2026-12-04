<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;
use Throwable;

/**
 * Crash-recovery worker reconciling unfinalized `fsync`-persisted metering receipts on disk
 * after a `SIGKILL` between `ReceiptStore::persistWithFsync()` and `capture_v2` / `record_overdraft_v2` (`S05`/`S06`).
 *
 * Enforces `Tx0` (`S04`), checks monotonic `WireDeadlineBudget >= 201ms` BEFORE scanning and on EVERY
 * iteration (`S03`), and retains unfinalized receipts on uncertain/transient settlement failures (`S06`).
 */
final readonly class ReconcileMeteredDispatchAction
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms

    /**
     * @param Closure(): list<array{
     *   dispatch_id: string,
     *   path: string,
     *   receipt_sha256: string,
     *   receipt: array<string, mixed>
     * }> $listUnfinalizedReceipts
     * @param Closure(array<string, mixed>, string, string, string, array<string, mixed>, string, int, int, bool): array<string, mixed> $settleWithControlPlane
     *        `(array $scope, string $dispatchId, string $reservationId, string $attemptKey, array $receipt, string $receiptSha256, int $deadlineNs, int $nowNs, bool $isOverdraft): array`
     * @param Closure(string, string, string, ?string): void $markGuardCaptured
     * @param Closure(string): void $markReceiptFinalized
     * @param Closure(): int $transactionLevelProbe
     * @param Closure(): int $monotonicClockNs
     */
    public function __construct(
        private Closure $listUnfinalizedReceipts,
        private Closure $settleWithControlPlane,
        private Closure $markGuardCaptured,
        private Closure $markReceiptFinalized,
        private Closure $transactionLevelProbe,
        private Closure $monotonicClockNs,
    ) {}

    /**
     * @return array{
     *   reconciled_count: int,
     *   failed_count: int,
     *   deferred_deadline_count: int,
     *   reconciled_dispatch_ids: list<string>,
     *   failures: list<array{dispatch_id: string, reason: string}>
     * }
     */
    #[\NoDiscard]
    public function execute(int $deadlineMonotonicNs): array
    {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }

        // S03: Check monotonic deadline BEFORE scanning/claiming unfinalized receipts
        $this->assertRemainingBudget($deadlineMonotonicNs, ($this->monotonicClockNs)());

        $pendingReceipts = ($this->listUnfinalizedReceipts)();

        $reconciledIds = [];
        $failures = [];
        $deferredCount = 0;

        foreach ($pendingReceipts as $item) {
            $nowNs = ($this->monotonicClockNs)();
            if ($this->remainingBudgetMs($deadlineMonotonicNs, $nowNs) < self::MIN_WIRE_DEADLINE_MS) {
                ++$deferredCount;

                continue;
            }

            $dispatchId = $item['dispatch_id'];
            $receiptSha256 = $item['receipt_sha256'];
            $receipt = $item['receipt'];

            $companyId = (string) ($receipt['company_id'] ?? '');
            $reservationId = (string) ($receipt['reservation_id'] ?? '');
            $attemptKey = (string) ($receipt['attempt_key'] ?? '');
            $providerCallId = is_string($receipt['provider_call_id'] ?? null) ? $receipt['provider_call_id'] : null;
            $isOverdraft = ($receipt['overdraft'] ?? false) === true;

            if ($companyId === '' || $reservationId === '' || $attemptKey === '') {
                $failures[] = [
                    'dispatch_id' => $dispatchId,
                    'reason' => 'receipt_missing_settlement_binding',
                ];

                continue;
            }

            $scope = [
                'account_id' => (string) ($receipt['account_id'] ?? ''),
                'company_id' => $companyId,
                'actor_id' => (string) ($receipt['actor_id'] ?? ''),
                'active_role_id' => (string) ($receipt['active_role_id'] ?? ''),
                'host_scope_hash' => (string) ($receipt['host_scope_hash'] ?? ''),
            ];

            try {
                $_ = ($this->settleWithControlPlane)(
                    $scope,
                    $dispatchId,
                    $reservationId,
                    $attemptKey,
                    $receipt,
                    $receiptSha256,
                    $deadlineMonotonicNs,
                    $nowNs,
                    $isOverdraft,
                );

                ($this->markGuardCaptured)($companyId, $dispatchId, $receiptSha256, $providerCallId, $scope['account_id']);
                ($this->markReceiptFinalized)($dispatchId);
                $reconciledIds[] = $dispatchId;
            } catch (Throwable $exception) {
                // S06: Retain unfinalized receipt on disk when settlement outcome is uncertain/failed
                $failures[] = [
                    'dispatch_id' => $dispatchId,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return [
            'reconciled_count' => count($reconciledIds),
            'failed_count' => count($failures),
            'deferred_deadline_count' => $deferredCount,
            'reconciled_dispatch_ids' => $reconciledIds,
            'failures' => $failures,
        ];
    }

    private function remainingBudgetMs(int $deadlineMonotonicNs, int $nowMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $nowMonotonicNs;

        return $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
    }

    private function assertRemainingBudget(int $deadlineMonotonicNs, int $nowMonotonicNs): void
    {
        $remainingMs = $this->remainingBudgetMs($deadlineMonotonicNs, $nowMonotonicNs);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms for ReconcileMeteredDispatchAction (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }
    }
}
