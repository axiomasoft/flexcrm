<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\OutputClampingCalculator;
use FlexCrm\Modules\AgentRuntime\Domain\Contracts\PiiMasker;
use FlexCrm\Modules\AgentRuntime\Domain\DispatchReplayDetectedException;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;
use PDO;
use stdClass;
use Throwable;

/**
 * 7-step `ControLLM` financial barrier + Rust `AgentHub` (Axum 0.8 + `bwrap --unshare-net`) transport (`S04`/`S05`):
 * 1. Zero-TX assertion (`transactionLevel() === 0` -> else `TransactionBoundaryViolationException`).
 * 2. PII masking via `PiiMasker::maskModelRequest()` (short autonomous TX + `COMMIT`, verified back at Tx0).
 * 3. `OutputClampingCalculator` clamps `max_output_tokens` + Wire `reserveV2()` (`flexcrm_control.ai_metering`).
 * 4. Anti-replay `authorizeDispatch()` (`$authResult->replayed === false` -> else `DispatchReplayDetectedException`).
 * 5. Local PG CAS `INSERT INTO ai.ai_llm_dispatch_guards (...) ON CONFLICT DO NOTHING` + `COMMIT` strictly BEFORE socket.
 * 6. Unix/localhost socket call to Rust `AgentHub` (`bwrap --unshare-net`), streaming deltas -> Reverb; pre-generation
 *    failure executes `markReleased` + Wire `releaseV2()`.
 * 7. `ReceiptStore::persistWithFsync()` strictly BEFORE Wire `captureV2()` / `recordOverdraftV2()` + `markCaptured`.
 */
final readonly class AgentHubMeteredModelTransport
{
    public const int MIN_WIRE_DEADLINE_MS = Operation::MIN_TIMEOUT_MS; // 201ms
    public const string AGENTHUB_SANDBOX_PROFILE = 'bwrap --unshare-net';

    /**
     * @param Closure(): int $tenantTransactionLevelProbe
     * @param Closure(string, string, string, string, string): bool $acquireLocalCasGuard
     *        `(string $companyId, string $dispatchId, string $runId, string $reservationId, string $attemptKey): bool`
     * @param Closure(string, string, string): void $markGuardReleased
     *        `(string $companyId, string $dispatchId, string $reason): void`
     * @param Closure(string, string, string, ?string): void $markGuardCaptured
     *        `(string $companyId, string $dispatchId, string $receiptSha256, ?string $providerCallId): void`
     * @param Closure(array<string, mixed>, Closure(string): void, int): array<string, mixed> $agentHubSocketTransport
     *        `(array $envelope, Closure $onDelta, int $timeoutMs): array`
     * @param Closure(string, array<string, mixed>): void $reverbStreamPublisher
     *        `(string $channel, array $event): void`
     * @param ?Closure(string): string $deltaDemasker
     * @param ?Closure(): int $monotonicClockNs
     * @param ?Closure(array<string, mixed>, array<string, mixed>): void $postFsyncHook
     */
    public function __construct(
        private Closure $tenantTransactionLevelProbe,
        private PiiMasker $piiMasker,
        private OutputClampingCalculator $clampingCalculator,
        private ControLlmWireMeteringAdapter $meteringAdapter,
        private Closure $acquireLocalCasGuard,
        private Closure $markGuardReleased,
        private Closure $markGuardCaptured,
        private Closure $agentHubSocketTransport,
        private ReceiptStore $receiptStore,
        private Closure $reverbStreamPublisher,
        private ?Closure $deltaDemasker = null,
        private ?Closure $monotonicClockNs = null,
        private ?Closure $postFsyncHook = null,
    ) {}

    /**
     * Explicit opt-in pre-`E10.3` pass-through `PiiMasker` contract stub (replaced by `PiiVaultGateway` in `E10.3`).
     */
    #[\NoDiscard]
    public static function passThroughPiiMasker(): PiiMasker
    {
        return new class implements PiiMasker {
            #[\NoDiscard]
            public function maskModelRequest(array $modelRequest, array $scopeContext): array
            {
                $_ = $scopeContext;

                return [
                    'masked_request' => $modelRequest,
                    'token_count' => 0,
                    'pii_map_id' => null,
                ];
            }
        };
    }

    /**
     * Real PostgreSQL 19 CAS guard adapter over `ai.ai_llm_dispatch_guards` (`INSERT ... ON CONFLICT DO NOTHING` + `COMMIT`).
     *
     * @return array{
     *   acquire: Closure(string, string, string, string, string, string=): bool,
     *   markReleased: Closure(string, string, string, string=): void,
     *   markCaptured: Closure(string, string, string, ?string, string=): void
     * }
     */
    #[\NoDiscard]
    public static function pdoCasGuardStore(PDO $pdo, ?string $defaultAccountId = null): array
    {
        $runInTenantTx = static function (string $accountId, string $companyId, Closure $operation) use ($pdo, $defaultAccountId): mixed {
            $effectiveAccountId = $accountId !== '' ? $accountId : ($defaultAccountId ?? '');
            $startedTx = false;
            if (! $pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            try {
                $gucStmt = $pdo->prepare(<<<'SQL'
                    SELECT
                        pg_catalog.set_config('flexcrm.account_id', :account_id, true),
                        pg_catalog.set_config('flexcrm.active_company_id', :company_id, true)
                    SQL);
                $gucStmt->execute([
                    ':account_id' => $effectiveAccountId,
                    ':company_id' => $companyId,
                ]);
                $gucStmt->closeCursor();

                $result = $operation($pdo);

                if ($startedTx) {
                    $pdo->commit();
                }

                return $result;
            } catch (Throwable $exception) {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $exception;
            }
        };

        $acquire = static function (
            string $companyId,
            string $dispatchId,
            string $runId,
            string $reservationId,
            string $attemptKey,
            string $accountId = '',
        ) use ($runInTenantTx): bool {
            return (bool) $runInTenantTx($accountId, $companyId, static function (PDO $pdo) use (
                $companyId,
                $dispatchId,
                $runId,
                $reservationId,
                $attemptKey,
            ): bool {
                $stmt = $pdo->prepare(<<<'SQL'
                    INSERT INTO ai.ai_llm_dispatch_guards (
                        id, company_id, run_id, dispatch_id, attempt_key,
                        cllm_metering_record_id, tariffler_reservation_id,
                        dispatch_state, guard_state
                    ) VALUES (
                        :id, :company_id, :run_id, :dispatch_id, :attempt_key,
                        :metering_record_id, :reservation_id,
                        'dispatching', 'guarded'
                    )
                    ON CONFLICT DO NOTHING
                    SQL);
                $stmt->execute([
                    ':id' => UuidV7::generate(),
                    ':company_id' => $companyId,
                    ':run_id' => $runId,
                    ':dispatch_id' => $dispatchId,
                    ':attempt_key' => $attemptKey,
                    ':metering_record_id' => $dispatchId,
                    ':reservation_id' => $reservationId,
                ]);

                return $stmt->rowCount() === 1;
            });
        };

        $markReleased = static function (string $companyId, string $dispatchId, string $reason, string $accountId = '') use ($runInTenantTx): void {
            $_ = $reason;
            $runInTenantTx($accountId, $companyId, static function (PDO $pdo) use ($companyId, $dispatchId): void {
                $stmt = $pdo->prepare(<<<'SQL'
                    UPDATE ai.ai_llm_dispatch_guards
                    SET guard_state = 'released',
                        dispatch_state = 'denied',
                        released_at = pg_catalog.clock_timestamp(),
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = :company_id AND dispatch_id = :dispatch_id
                    SQL);
                $stmt->execute([
                    ':company_id' => $companyId,
                    ':dispatch_id' => $dispatchId,
                ]);
            });
        };

        $markCaptured = static function (
            string $companyId,
            string $dispatchId,
            string $receiptSha256,
            ?string $providerCallId,
            string $accountId = '',
        ) use ($runInTenantTx): void {
            $runInTenantTx($accountId, $companyId, static function (PDO $pdo) use (
                $companyId,
                $dispatchId,
                $receiptSha256,
                $providerCallId,
            ): void {
                $stmt = $pdo->prepare(<<<'SQL'
                    UPDATE ai.ai_llm_dispatch_guards
                    SET guard_state = 'captured',
                        dispatch_state = 'settled',
                        receipt_sha256 = :receipt_sha256,
                        provider_job_id = COALESCE(:provider_job_id, provider_job_id),
                        captured_at = pg_catalog.clock_timestamp(),
                        updated_at = pg_catalog.clock_timestamp()
                    WHERE company_id = :company_id AND dispatch_id = :dispatch_id
                    SQL);
                $stmt->execute([
                    ':company_id' => $companyId,
                    ':dispatch_id' => $dispatchId,
                    ':receipt_sha256' => $receiptSha256,
                    ':provider_job_id' => $providerCallId,
                ]);
            });
        };

        return [
            'acquire' => $acquire,
            'markReleased' => $markReleased,
            'markCaptured' => $markCaptured,
        ];
    }

    /**
     * Executes the complete 7-step metered model dispatch against Rust `AgentHub`.
     *
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $modelRequest
     * @param array{
     *   requested_max_output_tokens: int,
     *   model_hard_cap_tokens: int,
     *   context_window_tokens: int,
     *   estimated_input_tokens: int,
     *   available_credit_minor: int,
     *   output_token_price_minor_per_1k: int,
     *   input_token_price_minor_per_1k?: int,
     *   safety_margin_tokens?: int,
     *   policy_max_output_tokens?: ?int
     * } $clampingInput
     * @return array{
     *   dispatch_id: string,
     *   reservation_id: string,
     *   receipt_sha256: string,
     *   clamped_max_output_tokens: int,
     *   overdraft: bool,
     *   settlement: array<string, mixed>,
     *   output: array<string, mixed>,
     *   usage: array{input_tokens: int, output_tokens: int}
     * }
     */
    #[\NoDiscard]
    public function executeMeteredDispatch(
        array $scope,
        string $runId,
        string $dispatchId,
        string $attemptKey,
        array $modelRequest,
        array $clampingInput,
        int $deadlineMonotonicNs,
    ): array {
        // STEP 1: Zero-TX Assertion (`S04`)
        $this->assertTenantTx0();

        $accountId = (string) ($scope['account_id'] ?? '');
        $companyId = (string) ($scope['company_id'] ?? '');

        // STEP 2: PII masking in short autonomous TX + COMMIT
        $masked = $this->piiMasker->maskModelRequest($modelRequest, $scope);
        $this->assertTenantTx0();

        // STEP 3: OutputClampingCalculator + Wire reserveV2 (`flexcrm_control.ai_metering`)
        $clamped = $this->clampingCalculator->clamp(
            requestedMaxOutputTokens: $clampingInput['requested_max_output_tokens'],
            modelHardCapTokens: $clampingInput['model_hard_cap_tokens'],
            contextWindowTokens: $clampingInput['context_window_tokens'],
            estimatedInputTokens: $clampingInput['estimated_input_tokens'],
            availableCreditMinor: $clampingInput['available_credit_minor'],
            outputTokenPriceMinorPer1k: $clampingInput['output_token_price_minor_per_1k'],
            inputTokenPriceMinorPer1k: $clampingInput['input_token_price_minor_per_1k'] ?? 0,
            safetyMarginTokens: $clampingInput['safety_margin_tokens'] ?? OutputClampingCalculator::DEFAULT_SAFETY_MARGIN_TOKENS,
            policyMaxOutputTokens: $clampingInput['policy_max_output_tokens'] ?? null,
        );

        $maskedRequest = $masked['masked_request'];
        $maskedRequest['max_output_tokens'] = $clamped['clamped_max_output_tokens'];

        $reservation = $this->meteringAdapter->reserveV2(
            scope: $scope,
            dispatchId: $dispatchId,
            attemptKey: $attemptKey,
            clampedBounds: $clamped,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $this->nowMonotonicNs(),
        );
        $reservationId = (string) $reservation['reservation_id'];

        // STEP 4: Anti-replay authorize_dispatch (`$authResult->replayed === false` else `DispatchReplayDetectedException`)
        $authResult = $this->meteringAdapter->authorizeDispatch(
            scope: $scope,
            dispatchId: $dispatchId,
            reservationId: $reservationId,
            attemptKey: $attemptKey,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $this->nowMonotonicNs(),
        );

        if ($authResult->replayed === true) {
            throw new DispatchReplayDetectedException($dispatchId, $reservationId);
        }

        // STEP 5: Local PG CAS `INSERT INTO ai.ai_llm_dispatch_guards (...) ON CONFLICT DO NOTHING` + COMMIT BEFORE socket
        $casAcquired = ($this->acquireLocalCasGuard)(
            $companyId,
            $dispatchId,
            $runId,
            $reservationId,
            $attemptKey,
            $accountId,
        );
        if (! $casAcquired) {
            throw new DispatchReplayDetectedException(
                dispatchId: $dispatchId,
                reservationId: $reservationId,
                message: sprintf(
                    'Local PG CAS conflict in ai.ai_llm_dispatch_guards blocked duplicate AgentHub socket dispatch "%s".',
                    $dispatchId,
                ),
            );
        }
        $this->assertTenantTx0();

        // STEP 6: Rust `AgentHub` (Axum 0.8 + `bwrap --unshare-net`) Unix/localhost transport + Reverb delta stream
        $reverbChannel = sprintf('private-ai.runs.%s.%s', $accountId, $runId);
        $streamState = new stdClass();
        $streamState->started = false;
        $streamState->seq = 0;

        $onDelta = function (string $deltaChunk) use (
            $streamState,
            $reverbChannel,
            $runId,
            $dispatchId,
        ): void {
            $streamState->started = true;
            $streamState->seq = (is_int($streamState->seq) ? $streamState->seq : 0) + 1;
            $demasked = $this->deltaDemasker !== null ? ($this->deltaDemasker)($deltaChunk) : $deltaChunk;
            ($this->reverbStreamPublisher)($reverbChannel, [
                'type' => 'agent.delta',
                'run_id' => $runId,
                'dispatch_id' => $dispatchId,
                'seq' => $streamState->seq,
                'delta' => $demasked,
            ]);
        };

        $remainingMs = $this->assertRemainingDeadlineMs($deadlineMonotonicNs);
        $agentHubEnvelope = [
            'transport' => 'agenthub_axum_08',
            'sandbox' => self::AGENTHUB_SANDBOX_PROFILE,
            'dispatch_id' => $dispatchId,
            'run_id' => $runId,
            'external_effect_key' => $authResult->externalEffectKey,
            'dispatch_fence' => $authResult->dispatchFence,
            'max_output_tokens' => $clamped['clamped_max_output_tokens'],
            'request' => $maskedRequest,
            'headers' => [
                'Idempotency-Key' => $authResult->externalEffectKey,
                'FlexCrm-Account-Id' => $accountId,
                'FlexCrm-Company-Id' => $companyId,
                'FlexCrm-Deadline-Remaining-Ms' => (string) $remainingMs,
            ],
        ];

        try {
            $providerResponse = ($this->agentHubSocketTransport)($agentHubEnvelope, $onDelta, $remainingMs);
        } catch (Throwable $failure) {
            if ($streamState->started !== true) {
                ($this->markGuardReleased)($companyId, $dispatchId, 'pre_generation_transport_failure', $accountId);
                $_ = $this->meteringAdapter->releaseV2(
                    scope: $scope,
                    dispatchId: $dispatchId,
                    reservationId: $reservationId,
                    attemptKey: $attemptKey,
                    reason: 'pre_generation_transport_failure',
                    deadlineMonotonicNs: $deadlineMonotonicNs,
                    nowMonotonicNs: $this->nowMonotonicNs(),
                );
            }

            throw $failure;
        }

        // STEP 7: S05 `ReceiptStore::persistWithFsync()` strictly BEFORE `captureV2()` / `recordOverdraftV2()` + `markCaptured`
        /** @var array<string, mixed> $usage */
        $usage = is_array($providerResponse['usage'] ?? null) ? $providerResponse['usage'] : [];
        $inputTokens = is_int($usage['input_tokens'] ?? null)
            ? $usage['input_tokens']
            : $clampingInput['estimated_input_tokens'];
        $outputTokens = is_int($usage['output_tokens'] ?? null)
            ? $usage['output_tokens']
            : 0;
        $providerCallId = is_string($providerResponse['provider_call_id'] ?? null)
            ? $providerResponse['provider_call_id']
            : null;
        $isOverdraft = ($providerResponse['overdraft'] ?? false) === true
            || $outputTokens > $clamped['clamped_max_output_tokens'];

        $receipt = [
            'dispatch_id' => $dispatchId,
            'run_id' => $runId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'actor_id' => (string) ($scope['actor_id'] ?? ''),
            'active_role_id' => (string) ($scope['active_role_id'] ?? ''),
            'host_scope_hash' => (string) ($scope['host_scope_hash'] ?? ''),
            'reservation_id' => $reservationId,
            'attempt_key' => $attemptKey,
            'external_effect_key' => $authResult->externalEffectKey,
            'dispatch_fence' => $authResult->dispatchFence,
            'provider_call_id' => $providerCallId,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'clamped_max_output_tokens' => $clamped['clamped_max_output_tokens'],
            'overdraft' => $isOverdraft,
        ];

        $persistedReceipt = $this->receiptStore->persistWithFsync($dispatchId, $receipt);

        // Deterministic hook point between fsync and settlement (e.g. SIGKILL crash simulation in tests)
        if ($this->postFsyncHook !== null) {
            ($this->postFsyncHook)($persistedReceipt, $receipt);
        }

        $settlement = $isOverdraft
            ? $this->meteringAdapter->recordOverdraftV2(
                scope: $scope,
                dispatchId: $dispatchId,
                reservationId: $reservationId,
                attemptKey: $attemptKey,
                receipt: $receipt,
                receiptSha256: $persistedReceipt['receipt_sha256'],
                deadlineMonotonicNs: $deadlineMonotonicNs,
                nowMonotonicNs: $this->nowMonotonicNs(),
            )
            : $this->meteringAdapter->captureV2(
                scope: $scope,
                dispatchId: $dispatchId,
                reservationId: $reservationId,
                attemptKey: $attemptKey,
                receipt: $receipt,
                receiptSha256: $persistedReceipt['receipt_sha256'],
                deadlineMonotonicNs: $deadlineMonotonicNs,
                nowMonotonicNs: $this->nowMonotonicNs(),
            );

        ($this->markGuardCaptured)(
            $companyId,
            $dispatchId,
            $persistedReceipt['receipt_sha256'],
            $providerCallId,
            $accountId,
        );
        $this->receiptStore->markFinalized($dispatchId);

        /** @var array<string, mixed> $outputPayload */
        $outputPayload = is_array($providerResponse['output'] ?? null) ? $providerResponse['output'] : $providerResponse;

        return [
            'dispatch_id' => $dispatchId,
            'reservation_id' => $reservationId,
            'receipt_sha256' => $persistedReceipt['receipt_sha256'],
            'clamped_max_output_tokens' => $clamped['clamped_max_output_tokens'],
            'overdraft' => $isOverdraft,
            'settlement' => $settlement,
            'output' => $outputPayload,
            'usage' => [
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
            ],
        ];
    }

    private function assertTenantTx0(): void
    {
        $txLevel = ($this->tenantTransactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }
    }

    private function nowMonotonicNs(): int
    {
        return $this->monotonicClockNs !== null ? ($this->monotonicClockNs)() : (int) hrtime(true);
    }

    private function assertRemainingDeadlineMs(int $deadlineMonotonicNs): int
    {
        $remainingNs = $deadlineMonotonicNs - $this->nowMonotonicNs();
        $remainingMs = $remainingNs <= 0 ? 0 : intdiv($remainingNs, 1_000_000);
        if ($remainingMs < self::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf(
                    'Monotonic WireDeadlineBudget (%dms) is below minimum %dms before AgentHub dispatch (S03).',
                    $remainingMs,
                    self::MIN_WIRE_DEADLINE_MS,
                ),
                httpStatusOverride: 504,
            );
        }

        return $remainingMs;
    }
}
