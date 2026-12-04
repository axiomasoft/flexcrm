<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\OutputClampingCalculator;
use FlexCrm\Modules\AgentRuntime\Application\Services\PiiVaultGateway;
use FlexCrm\Modules\AgentRuntime\Domain\Contracts\PiiMasker;
use FlexCrm\Modules\AgentRuntime\Domain\DispatchReplayDetectedException;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Sdk\Attributes\Operation;
use PDO;
use PDOException;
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
     * @param ?Closure(string, string): StreamingPiiDemasker $streamingDemaskerFactory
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
        private ?Closure $streamingDemaskerFactory = null,
        private ?MarkdownExfiltrationSanitizer $markdownSanitizer = null,
    ) {}

    /**
     * Fail-closed E10.3 production factory wiring `PiiVaultGateway` (Step 2),
     * `StreamingPiiDemasker` (Step 6 -> Redis Streams -> Reverb), and `MarkdownExfiltrationSanitizer`.
     *
     * @param Closure(): int $tenantTransactionLevelProbe
     * @param Closure(string, string, string, string, string): bool $acquireLocalCasGuard
     * @param Closure(string, string, string): void $markGuardReleased
     * @param Closure(string, string, string, ?string): void $markGuardCaptured
     * @param Closure(array<string, mixed>, Closure(string): void, int): array<string, mixed> $agentHubSocketTransport
     * @param Closure(string, array<string, mixed>): void $reverbStreamPublisher
     * @param ?Closure(): int $monotonicClockNs
     * @param ?Closure(array<string, mixed>, array<string, mixed>): void $postFsyncHook
     */
    #[\NoDiscard]
    public static function createWithPiiVaultAndStreamingDemasker(
        Closure $tenantTransactionLevelProbe,
        PiiVaultGateway $piiVaultGateway,
        OutputClampingCalculator $clampingCalculator,
        ControLlmWireMeteringAdapter $meteringAdapter,
        Closure $acquireLocalCasGuard,
        Closure $markGuardReleased,
        Closure $markGuardCaptured,
        Closure $agentHubSocketTransport,
        ReceiptStore $receiptStore,
        Closure $reverbStreamPublisher,
        ?MarkdownExfiltrationSanitizer $markdownSanitizer = null,
        ?Closure $monotonicClockNs = null,
        ?Closure $postFsyncHook = null,
    ): self {
        return new self(
            tenantTransactionLevelProbe: $tenantTransactionLevelProbe,
            piiMasker: $piiVaultGateway,
            clampingCalculator: $clampingCalculator,
            meteringAdapter: $meteringAdapter,
            acquireLocalCasGuard: $acquireLocalCasGuard,
            markGuardReleased: $markGuardReleased,
            markGuardCaptured: $markGuardCaptured,
            agentHubSocketTransport: $agentHubSocketTransport,
            receiptStore: $receiptStore,
            reverbStreamPublisher: $reverbStreamPublisher,
            deltaDemasker: null,
            monotonicClockNs: $monotonicClockNs,
            postFsyncHook: $postFsyncHook,
            streamingDemaskerFactory: static fn (string $accountId, string $companyId): StreamingPiiDemasker => StreamingPiiDemasker::forPiiVaultGateway(
                gateway: $piiVaultGateway,
                accountId: $accountId,
                companyId: $companyId,
            ),
            markdownSanitizer: $markdownSanitizer ?? new MarkdownExfiltrationSanitizer(),
        );
    }

    /**
     * Real PostgreSQL 19 persistence adapters over `ai.ai_pii_map` and `ai.ai_pii_erasure_journal`
     * with short autonomous TX (`S04`) and binary-safe hex encoding for bytea columns.
     *
     * @return array{
     *   runInAutonomousTx: Closure(Closure(): mixed): mixed,
     *   upsertPiiMapping: Closure(array<string, mixed>): array{id: string, token_short_id: string},
     *   findPiiMapping: Closure(string, string, string): ?array{
     *     id: string,
     *     token_short_id: string,
     *     pii_category: string,
     *     encrypted_payload: string,
     *     dek_version: int
     *   },
     *   appendErasureJournal: Closure(array<string, mixed>): string
     * }
     */
    #[\NoDiscard]
    public static function pdoPiiVaultPorts(PDO $pdo): array
    {
        $runInAutonomousTx = static function (Closure $callback) use ($pdo): mixed {
            if ($pdo->inTransaction()) {
                throw new TransactionBoundaryViolationException('tenant', 1);
            }

            $pdo->beginTransaction();

            try {
                $result = $callback();
                $pdo->commit();

                return $result;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $exception;
            }
        };

        $upsertPiiMapping = static function (array $row) use ($pdo): array {
            $useSavepoint = $pdo->inTransaction();
            if ($useSavepoint) {
                $pdo->exec('SAVEPOINT ai_pii_map_upsert_sp');
            }

            try {
                $stmt = $pdo->prepare(<<<'SQL'
                    INSERT INTO ai.ai_pii_map (
                        id, company_id, token_short_id, pii_category,
                        hmac_blind_index, encrypted_payload, dek_version,
                        subject_entity_type, subject_entity_id, created_by_actor_id,
                        created_at, expires_at
                    ) VALUES (
                        :id, :company_id, :token_short_id, :pii_category,
                        decode(:hmac_blind_hex, 'hex'), decode(:encrypted_payload_hex, 'hex'), :dek_version,
                        :subject_entity_type, :subject_entity_id, :created_by_actor_id,
                        pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp() + interval '90 days'
                    )
                    ON CONFLICT (company_id, hmac_blind_index)
                    DO UPDATE SET expires_at = GREATEST(ai.ai_pii_map.expires_at, EXCLUDED.expires_at)
                    RETURNING id, token_short_id
                    SQL);
                $stmt->execute([
                    ':id' => (string) $row['id'],
                    ':company_id' => (string) $row['company_id'],
                    ':token_short_id' => (string) $row['token_short_id'],
                    ':pii_category' => (string) $row['pii_category'],
                    ':hmac_blind_hex' => bin2hex((string) $row['hmac_blind_index']),
                    ':encrypted_payload_hex' => bin2hex((string) $row['encrypted_payload']),
                    ':dek_version' => (int) ($row['dek_version'] ?? 1),
                    ':subject_entity_type' => is_string($row['subject_entity_type'] ?? null) ? $row['subject_entity_type'] : null,
                    ':subject_entity_id' => is_string($row['subject_entity_id'] ?? null) ? $row['subject_entity_id'] : null,
                    ':created_by_actor_id' => (string) $row['created_by_actor_id'],
                ]);

                $persisted = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($useSavepoint) {
                    $pdo->exec('RELEASE SAVEPOINT ai_pii_map_upsert_sp');
                }
            } catch (Throwable $exception) {
                if ($useSavepoint && $pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ai_pii_map_upsert_sp');
                    $pdo->exec('RELEASE SAVEPOINT ai_pii_map_upsert_sp');
                }

                throw $exception;
            }

            if (! is_array($persisted)) {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'ai.pii_map_upsert_failed',
                    detail: 'Failed to persist 152-FZ mapping row in ai.ai_pii_map.',
                    httpStatusOverride: 500,
                );
            }

            return [
                'id' => (string) $persisted['id'],
                'token_short_id' => (string) $persisted['token_short_id'],
            ];
        };

        $findPiiMapping = static function (string $companyId, string $category, string $tokenShortId) use ($pdo): ?array {
            $stmt = $pdo->prepare(<<<'SQL'
                SELECT id, token_short_id, pii_category, encode(encrypted_payload, 'hex') AS encrypted_hex, dek_version
                FROM ai.ai_pii_map
                WHERE company_id = :company_id
                  AND pii_category = :pii_category
                  AND token_short_id = :token_short_id
                  AND expires_at > pg_catalog.clock_timestamp()
                LIMIT 1
                SQL);
            $stmt->execute([
                ':company_id' => $companyId,
                ':pii_category' => $category,
                ':token_short_id' => $tokenShortId,
            ]);

            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row)) {
                return null;
            }

            $binary = hex2bin((string) $row['encrypted_hex']);
            if (! is_string($binary)) {
                return null;
            }

            return [
                'id' => (string) $row['id'],
                'token_short_id' => (string) $row['token_short_id'],
                'pii_category' => (string) $row['pii_category'],
                'encrypted_payload' => $binary,
                'dek_version' => (int) $row['dek_version'],
            ];
        };

        $appendErasureJournal = static function (array $entry) use ($pdo): string {
            $id = is_string($entry['id'] ?? null) ? $entry['id'] : UuidV7::generate();
            $categoriesRaw = is_array($entry['destroyed_categories'] ?? null) ? array_values($entry['destroyed_categories']) : [];
            $pgArray = '{'.implode(',', array_map(
                static fn (mixed $c): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $c).'"',
                $categoriesRaw,
            )).'}';

            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO ai.ai_pii_erasure_journal (
                    id, company_id, subject_identifier_ref, destroyed_categories,
                    destruction_reason, destroyed_rows_count, commission_act_ref
                ) VALUES (
                    :id, :company_id, :subject_identifier_ref, :destroyed_categories::text[],
                    :destruction_reason, :destroyed_rows_count, :commission_act_ref
                )
                RETURNING id
                SQL);
            $stmt->execute([
                ':id' => $id,
                ':company_id' => (string) $entry['company_id'],
                ':subject_identifier_ref' => (string) $entry['subject_identifier_ref'],
                ':destroyed_categories' => $pgArray,
                ':destruction_reason' => (string) $entry['destruction_reason'],
                ':destroyed_rows_count' => (int) ($entry['destroyed_rows_count'] ?? 0),
                ':commission_act_ref' => is_string($entry['commission_act_ref'] ?? null) ? $entry['commission_act_ref'] : null,
            ]);

            return (string) $stmt->fetchColumn();
        };

        return [
            'runInAutonomousTx' => $runInAutonomousTx,
            'upsertPiiMapping' => $upsertPiiMapping,
            'findPiiMapping' => $findPiiMapping,
            'appendErasureJournal' => $appendErasureJournal,
        ];
    }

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

        // STEP 6: Rust `AgentHub` (Axum 0.8 + `bwrap --unshare-net`) Unix/localhost transport + StreamingPiiDemasker -> Reverb delta stream
        $reverbChannel = sprintf('private-ai.runs.%s.%s', $accountId, $runId);
        $streamState = new stdClass();
        $streamState->started = false;
        $streamState->seq = 0;

        $streamingDemasker = $this->streamingDemaskerFactory !== null
            ? ($this->streamingDemaskerFactory)($accountId, $companyId)
            : null;

        $onDelta = function (string $deltaChunk) use (
            $streamState,
            $reverbChannel,
            $runId,
            $dispatchId,
            $streamingDemasker,
        ): void {
            $streamState->started = true;

            if ($streamingDemasker !== null) {
                $demasked = $streamingDemasker->feed($deltaChunk);
                if ($demasked === '') {
                    return;
                }
            } else {
                $demasked = $this->deltaDemasker !== null ? ($this->deltaDemasker)($deltaChunk) : $deltaChunk;
            }

            $streamState->seq = (is_int($streamState->seq) ? $streamState->seq : 0) + 1;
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

        if ($streamingDemasker !== null) {
            $flushedTail = $streamingDemasker->flush();
            if ($flushedTail !== '') {
                $streamState->seq = (is_int($streamState->seq) ? $streamState->seq : 0) + 1;
                ($this->reverbStreamPublisher)($reverbChannel, [
                    'type' => 'agent.delta',
                    'run_id' => $runId,
                    'dispatch_id' => $dispatchId,
                    'seq' => $streamState->seq,
                    'delta' => $flushedTail,
                ]);
            }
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
        if ($this->streamingDemaskerFactory !== null && isset($outputPayload['text']) && is_string($outputPayload['text'])) {
            $outputDemasker = ($this->streamingDemaskerFactory)($accountId, $companyId);
            $outputPayload['text'] = $outputDemasker->feed($outputPayload['text']).$outputDemasker->flush();
        }
        if ($this->markdownSanitizer !== null && isset($outputPayload['text']) && is_string($outputPayload['text'])) {
            $sanitized = $this->markdownSanitizer->sanitizeMarkdown($outputPayload['text']);
            $outputPayload['text'] = $sanitized['sanitized'];
        }

        return [
            'dispatch_id' => $dispatchId,
            'reservation_id' => $reservationId,
            'receipt_sha256' => $persistedReceipt['receipt_sha256'],
            'clamped_max_output_tokens' => $clamped['clamped_max_output_tokens'],
            'overdraft' => $isOverdraft,
            'settlement' => $settlement,
            'output' => $outputPayload,
            'pii_token_count' => $masked['token_count'],
            'pii_map_id' => $masked['pii_map_id'],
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
