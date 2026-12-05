<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AgentRuntime\Application\Actions\ReconcileMeteredDispatchAction;
use FlexCrm\Modules\AgentRuntime\Application\Services\OutputClampingCalculator;
use FlexCrm\Modules\AgentRuntime\Domain\DispatchReplayDetectedException;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ActionJournal;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentHubMeteredModelTransport;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomWireBridgeAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ControLlmWireMeteringAdapter;
use FlexCrm\Modules\AgentRuntime\Infrastructure\ReceiptStore;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SevenStepMeteringBarrierTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string RUN_ID = '01950000-0000-7000-8000-000000000100';

    private string $tempReceiptDir;

    protected function setUp(): void
    {
        $this->tempReceiptDir = sys_get_temp_dir().'/flexcrm-e10-2-receipts-'.bin2hex(random_bytes(6));
        mkdir($this->tempReceiptDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempReceiptDir)) {
            $files = glob($this->tempReceiptDir.'/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->tempReceiptDir);
        }
    }

    #[Test]
    public function throwsTransactionBoundaryViolationOnStep1WhenTenantTxIsOpenWithoutCallingWireOrSocket(): void
    {
        $txLevel = 1;
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;

        $transport = $this->makeTransport(
            txLevel: $txLevel,
            wireCalls: $wireCalls,
            socketCalls: $socketCalls,
            casCalls: $casCalls,
        );

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: '01950000-0000-7000-8000-000000000201',
                attemptKey: 'attempt-tx1-test',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Hello']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected TransactionBoundaryViolationException when PG transaction is open.');
        } catch (TransactionBoundaryViolationException $exception) {
            self::assertSame('ai.tx0_boundary_violation', $exception->errorCode);
            self::assertSame(1, $exception->transactionLevel);
        }

        self::assertSame([], $wireCalls);
        self::assertSame(0, $casCalls);
        self::assertSame(0, $socketCalls);
    }

    #[Test]
    public function throwsDispatchReplayDetectedOnStep4WhenAuthorizeDispatchReturnsReplayedTrueAndSkipsCasAndSocket(): void
    {
        $txLevel = 0;
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;

        $transport = $this->makeTransport(
            txLevel: $txLevel,
            wireCalls: $wireCalls,
            socketCalls: $socketCalls,
            casCalls: $casCalls,
            authorizeReplayed: true,
        );

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: '01950000-0000-7000-8000-000000000202',
                attemptKey: 'attempt-replayed-4',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Hello']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected DispatchReplayDetectedException when authorize_dispatch returns replayed=true.');
        } catch (DispatchReplayDetectedException $exception) {
            self::assertSame('ai.dispatch_replay_detected', $exception->errorCode);
            self::assertSame(409, $exception->httpStatus);
        }

        self::assertSame(['controllm.reserve_v2', 'controllm.authorize_dispatch'], array_column($wireCalls, 'operation'));
        self::assertSame(0, $casCalls);
        self::assertSame(0, $socketCalls);
    }

    #[Test]
    public function refusesModelSocketWhenAuthorizeDispatchOmitsQuotaProof(): void
    {
        $txLevel = 0;
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;

        $transport = $this->makeTransport(
            txLevel: $txLevel,
            wireCalls: $wireCalls,
            socketCalls: $socketCalls,
            casCalls: $casCalls,
            authorizeProofMissing: true,
        );

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: '01950000-0000-7000-8000-000000000206',
                attemptKey: 'attempt-missing-proof',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Hello']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected missing quota proof to fail closed before the model socket.');
        } catch (DomainProblem $exception) {
            self::assertSame('ai.metering_dispatch_proof_missing', $exception->errorCode);
            self::assertSame(503, $exception->httpStatus());
        }

        self::assertSame(['controllm.reserve_v2', 'controllm.authorize_dispatch'], array_column($wireCalls, 'operation'));
        self::assertSame(0, $casCalls);
        self::assertSame(0, $socketCalls);
    }

    #[Test]
    public function blocksDuplicateAgentHubSocketOpenWhenStep5LocalPgCasConflictsForSameDispatchId(): void
    {
        $txLevel = 0;
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;
        $casStore = [];
        $dispatchId = '01950000-0000-7000-8000-000000000203';

        $transport = $this->makeTransport(
            txLevel: $txLevel,
            wireCalls: $wireCalls,
            socketCalls: $socketCalls,
            casCalls: $casCalls,
            casStore: $casStore,
        );

        $first = $transport->executeMeteredDispatch(
            scope: $this->makeScope(),
            runId: self::RUN_ID,
            dispatchId: $dispatchId,
            attemptKey: 'attempt-cas-1',
            modelRequest: ['messages' => [['role' => 'user', 'content' => 'First run']]],
            clampingInput: $this->defaultClampingInput(),
            deadlineMonotonicNs: 10_000_000_000,
        );
        self::assertSame('captured', $casStore[self::COMPANY_ID.'|'.$dispatchId]['guard_state']);
        self::assertSame(1, $socketCalls);
        self::assertSame(2048, $first['clamped_max_output_tokens']);

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: $dispatchId,
                attemptKey: 'attempt-cas-2',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Duplicate dispatch']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected CAS conflict in ai.ai_llm_dispatch_guards to block duplicate AgentHub socket.');
        } catch (DispatchReplayDetectedException $exception) {
            self::assertSame($dispatchId, $exception->dispatchId);
        }

        self::assertSame(2, $casCalls);
        self::assertSame(1, $socketCalls);
    }

    #[Test]
    public function marksGuardReleasedAndCallsWireReleaseV2WhenAgentHubFailsBeforeGenerationStarts(): void
    {
        $txLevel = 0;
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;
        $casStore = [];
        $dispatchId = '01950000-0000-7000-8000-000000000204';

        $transport = $this->makeTransport(
            txLevel: $txLevel,
            wireCalls: $wireCalls,
            socketCalls: $socketCalls,
            casCalls: $casCalls,
            casStore: $casStore,
            failSocketBeforeGeneration: true,
        );

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: $dispatchId,
                attemptKey: 'attempt-socket-down',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Hello']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected pre-generation socket failure to propagate.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('ECONNREFUSED', $exception->getMessage());
        }

        self::assertSame(1, $socketCalls);
        self::assertSame('released', $casStore[self::COMPANY_ID.'|'.$dispatchId]['guard_state']);
        self::assertSame(
            ['controllm.reserve_v2', 'controllm.authorize_dispatch', 'controllm.release_v2'],
            array_column($wireCalls, 'operation'),
        );
    }

    #[Test]
    public function recoversFromSimulatedSigkillBetweenPersistWithFsyncAndCaptureV2UsingReconcileMeteredDispatchAction(): void
    {
        $txLevel = 0;
        /** @var list<array<string, mixed>> $wireCalls */
        $wireCalls = [];
        $socketCalls = 0;
        $casCalls = 0;
        /** @var array<string, array<string, mixed>> $casStore */
        $casStore = [];
        /** @var list<string> $timeline */
        $timeline = [];
        $dispatchId = '01950000-0000-7000-8000-000000000205';

        $receiptStore = new ReceiptStore(
            storageDirectory: $this->tempReceiptDir,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            onFsyncObserver: static function (string $id) use (&$timeline): void {
                $timeline[] = 'receipt_fsync:'.$id;
            },
        );

        $meteringAdapter = new ControLlmWireMeteringAdapter(
            wireRpcTransport: static function (string $endpoint, string $operation, array $payload) use (&$wireCalls, &$timeline): array {
                $wireCalls[] = ['endpoint' => $endpoint, 'operation' => $operation, 'payload' => $payload];
                $timeline[] = 'wire:'.$operation;

                return match ($operation) {
                    'controllm.reserve_v2' => ['reservation_id' => 'res-sigkill-001', 'state' => 'reserved'],
                    'controllm.authorize_dispatch' => [
                        'dispatch_authorized' => true,
                        'replayed' => false,
                        'external_effect_key' => hash('sha256', 'eff:sigkill'),
                        'dispatch_fence' => 1,
                    ],
                    'controllm.capture_v2' => ['state' => 'settled', 'reservation_id' => $payload['reservation_id']],
                    'controllm.record_overdraft_v2' => ['state' => 'reconciled_overdraft', 'reservation_id' => $payload['reservation_id']],
                    default => ['state' => 'ok'],
                };
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
        );

        $transport = new AgentHubMeteredModelTransport(
            tenantTransactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            piiMasker: AgentHubMeteredModelTransport::passThroughPiiMasker(),
            clampingCalculator: new OutputClampingCalculator(),
            meteringAdapter: $meteringAdapter,
            acquireLocalCasGuard: static function (string $companyId, string $id, string $runId, string $resId, string $attemptKey) use (&$casStore, &$casCalls, &$timeline): bool {
                ++$casCalls;
                $key = $companyId.'|'.$id;
                if (isset($casStore[$key])) {
                    return false;
                }
                $casStore[$key] = ['guard_state' => 'guarded', 'run_id' => $runId, 'reservation_id' => $resId, 'attempt_key' => $attemptKey];
                $timeline[] = 'cas_commit:'.$id;

                return true;
            },
            markGuardReleased: static function (string $companyId, string $id) use (&$casStore): void {
                $casStore[$companyId.'|'.$id]['guard_state'] = 'released';
            },
            markGuardCaptured: static function (string $companyId, string $id, string $sha256) use (&$casStore, &$timeline): void {
                $casStore[$companyId.'|'.$id]['guard_state'] = 'captured';
                $casStore[$companyId.'|'.$id]['receipt_sha256'] = $sha256;
                $timeline[] = 'mark_captured:'.$id;
            },
            agentHubSocketTransport: static function (array $envelope, \Closure $onDelta) use (&$socketCalls, &$timeline): array {
                ++$socketCalls;
                $timeline[] = 'agenthub_socket:'.(string) ($envelope['sandbox'] ?? '');
                $onDelta('Partial answer ');
                $onDelta('completed.');

                return [
                    'provider_call_id' => 'call-axum-900',
                    'output' => ['text' => 'Partial answer completed.'],
                    'usage' => ['input_tokens' => 500, 'output_tokens' => 120],
                ];
            },
            receiptStore: $receiptStore,
            reverbStreamPublisher: static function (string $channel, array $event) use (&$timeline): void {
                $timeline[] = 'reverb:'.$channel.':'.(string) ($event['seq'] ?? 0);
            },
            monotonicClockNs: static fn (): int => 1_000_000_000,
            postFsyncHook: static function (): void {
                // Simulate hard SIGKILL strictly AFTER persistWithFsync() and BEFORE capture_v2
                throw new RuntimeException('SIMULATED_SIGKILL_AFTER_FSYNC');
            },
        );

        try {
            $_ = $transport->executeMeteredDispatch(
                scope: $this->makeScope(),
                runId: self::RUN_ID,
                dispatchId: $dispatchId,
                attemptKey: 'attempt-sigkill-1',
                modelRequest: ['messages' => [['role' => 'user', 'content' => 'Compute quote']]],
                clampingInput: $this->defaultClampingInput(),
                deadlineMonotonicNs: 10_000_000_000,
            );
            self::fail('Expected simulated SIGKILL crash after fsync.');
        } catch (RuntimeException $exception) {
            self::assertSame('SIMULATED_SIGKILL_AFTER_FSYNC', $exception->getMessage());
        }

        // Before reconciler: fsync receipt is durably on disk, capture_v2 NOT called yet, guard still 'guarded'
        self::assertSame('guarded', $casStore[self::COMPANY_ID.'|'.$dispatchId]['guard_state']);
        self::assertNotContains('wire:controllm.capture_v2', $timeline);
        self::assertContains('receipt_fsync:'.$dispatchId, $timeline);
        self::assertCount(1, $receiptStore->listUnfinalizedReceipts());

        // Crash recovery worker reads fsynced receipt from disk and finishes capture_v2 + markCaptured
        $reconciler = new ReconcileMeteredDispatchAction(
            listUnfinalizedReceipts: static fn (): array => $receiptStore->listUnfinalizedReceipts(),
            settleWithControlPlane: static function (
                array $scope,
                string $id,
                string $resId,
                string $attemptKey,
                array $receipt,
                string $receiptSha256,
                int $deadlineNs,
                int $nowNs,
                bool $isOverdraft,
            ) use ($meteringAdapter): array {
                return $isOverdraft
                    ? $meteringAdapter->recordOverdraftV2($scope, $id, $resId, $attemptKey, $receipt, $receiptSha256, $deadlineNs, $nowNs)
                    : $meteringAdapter->captureV2($scope, $id, $resId, $attemptKey, $receipt, $receiptSha256, $deadlineNs, $nowNs);
            },
            markGuardCaptured: static function (string $companyId, string $id, string $sha256) use (&$casStore, &$timeline): void {
                $casStore[$companyId.'|'.$id]['guard_state'] = 'captured';
                $casStore[$companyId.'|'.$id]['receipt_sha256'] = $sha256;
                $timeline[] = 'reconcile_mark_captured:'.$id;
            },
            markReceiptFinalized: static function (string $id) use ($receiptStore): void {
                $receiptStore->markFinalized($id);
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            monotonicClockNs: static fn (): int => 2_000_000_000,
        );

        $report = $reconciler->execute(deadlineMonotonicNs: 10_000_000_000);

        self::assertSame(1, $report['reconciled_count']);
        self::assertSame(0, $report['failed_count']);
        self::assertSame([$dispatchId], $report['reconciled_dispatch_ids']);
        self::assertSame('captured', $casStore[self::COMPANY_ID.'|'.$dispatchId]['guard_state']);
        self::assertCount(0, $receiptStore->listUnfinalizedReceipts());

        // Strict ordering proof: receipt_fsync happened BEFORE wire:controllm.capture_v2 and markCaptured
        $fsyncIndex = array_search('receipt_fsync:'.$dispatchId, $timeline, true);
        $captureIndex = array_search('wire:controllm.capture_v2', $timeline, true);
        $markIndex = array_search('reconcile_mark_captured:'.$dispatchId, $timeline, true);
        self::assertIsInt($fsyncIndex);
        self::assertIsInt($captureIndex);
        self::assertIsInt($markIndex);
        self::assertLessThan($captureIndex, $fsyncIndex);
        self::assertLessThan($markIndex, $captureIndex);

        // S03 deadline budget check on reconciler (< 201ms fails closed with 504)
        try {
            $_ = $reconciler->execute(deadlineMonotonicNs: 2_100_000_000);
            self::fail('Expected WireDeadlineBudget < 201ms to fail with 504 wire.deadline_exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame(504, $problem->httpStatus());
            self::assertSame('wire.deadline_exceeded', $problem->errorCode);
        }
    }

    #[Test]
    public function pdoAdaptersRunInShortAutonomousTxWithTenantGucsOnConflictDoNothingAndRecordedAt(): void
    {
        $pdo = new class extends PDO {
            public bool $txOpen = false;
            /** @var list<array{sql: string, params: array<string, mixed>, in_tx: bool}> */
            public array $executed = [];
            public int $commits = 0;
            public int $rollbacks = 0;
            public int $nextRowCount = 1;

            public function __construct() {}

            public function inTransaction(): bool
            {
                return $this->txOpen;
            }

            public function beginTransaction(): bool
            {
                $this->txOpen = true;

                return true;
            }

            public function commit(): bool
            {
                $this->txOpen = false;
                ++$this->commits;

                return true;
            }

            public function rollBack(): bool
            {
                $this->txOpen = false;
                ++$this->rollbacks;

                return true;
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $_ = $options;
                $parent = $this;
                $rowCount = $this->nextRowCount;

                return new class($parent, $query, $rowCount) extends PDOStatement {
                    /** @param list<mixed> $calls */
                    public array $calls = [];

                    public function __construct(
                        private readonly object $parent,
                        private readonly string $sql,
                        private readonly int $rows,
                    ) {}

                    public function execute(?array $params = null): bool
                    {
                        $this->parent->executed[] = [
                            'sql' => $this->sql,
                            'params' => $params ?? [],
                            'in_tx' => $this->parent->txOpen,
                        ];

                        return true;
                    }

                    public function rowCount(): int
                    {
                        return $this->rows;
                    }

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        $_ = [$mode, $args];

                        return [];
                    }

                    public function fetchColumn(int $column = 0): mixed
                    {
                        $_ = $column;

                        return false;
                    }

                    public function closeCursor(): bool
                    {
                        return true;
                    }
                };
            }
        };

        // 1. pdoCasGuardStore: ON CONFLICT DO NOTHING + set_config GUCs inside autonomous TX -> back to Tx0
        $store = AgentHubMeteredModelTransport::pdoCasGuardStore($pdo);
        $acquired = ($store['acquire'])(self::COMPANY_ID, '01950000-0000-7000-8000-000000000299', self::RUN_ID, 'res-1', 'attempt-1', self::ACCOUNT_ID);
        self::assertTrue($acquired);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(1, $pdo->commits);

        $pdo->nextRowCount = 0; // simulate conflict on either (company_id, dispatch_id) or (company_id, attempt_key)
        self::assertFalse(($store['acquire'])(self::COMPANY_ID, '01950000-0000-7000-8000-000000000299', self::RUN_ID, 'res-1', 'attempt-1', self::ACCOUNT_ID));
        ($store['markReleased'])(self::COMPANY_ID, '01950000-0000-7000-8000-000000000299', 'test_release', self::ACCOUNT_ID);
        ($store['markCaptured'])(self::COMPANY_ID, '01950000-0000-7000-8000-000000000299', str_repeat('a', 64), null, self::ACCOUNT_ID);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(4, $pdo->commits);

        // 2. ActionJournal::forPdo: set_config GUCs + explicit recorded_at binding matching entry_hash
        $journal = ActionJournal::forPdo($pdo);
        $appended = $journal->append([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'gate_id' => '01950000-0000-7000-8000-000000000399',
            'requester_actor_id' => self::ACTOR_ID,
            'approver_actor_id' => self::ACTOR_ID,
            'approver_role_id' => self::ROLE_ID,
            'tool_name' => 'aifina_create_payment_draft',
            'payload_jcs_hash' => 'at1:'.str_repeat('b', 64),
            'decision' => 'approved',
            'recorded_at' => 1_760_000_123,
        ]);
        self::assertNotSame('', $appended['id']);
        self::assertFalse($pdo->inTransaction());
        self::assertSame([], $journal->listByGate(self::ACCOUNT_ID, self::COMPANY_ID, '01950000-0000-7000-8000-000000000399'));
        self::assertFalse($pdo->inTransaction());

        // 3. ChatomWireBridgeAdapter::pdoAiAgtPersister: set_config GUCs inside autonomous TX -> back to Tx0
        $persister = ChatomWireBridgeAdapter::pdoAiAgtPersister($pdo);
        $ids = $persister(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::RUN_ID,
            '01950000-0000-7000-8000-000000000499',
            '01950000-0000-7000-8000-000000000599',
            [['type' => 'agentools.ai-citation', 'data' => ['entity' => 'D-10']]],
        );
        self::assertCount(1, $ids);
        self::assertFalse($pdo->inTransaction());

        // Verify all executed SQL statements ran inside TX with tenant GUCs, ON CONFLICT DO NOTHING, and to_timestamp(:recorded_at)
        $gucExecutions = array_values(array_filter(
            $pdo->executed,
            static fn (array $e): bool => str_contains($e['sql'], "pg_catalog.set_config('flexcrm.account_id'")
                && str_contains($e['sql'], "pg_catalog.set_config('flexcrm.active_company_id'"),
        ));
        self::assertGreaterThanOrEqual(7, count($gucExecutions));
        foreach ($gucExecutions as $guc) {
            self::assertTrue($guc['in_tx']);
            self::assertSame(self::ACCOUNT_ID, $guc['params'][':account_id']);
            self::assertSame(self::COMPANY_ID, $guc['params'][':company_id']);
        }

        $casInserts = array_values(array_filter(
            $pdo->executed,
            static fn (array $e): bool => str_contains($e['sql'], 'INSERT INTO ai.ai_llm_dispatch_guards'),
        ));
        self::assertNotEmpty($casInserts);
        self::assertStringContainsString('ON CONFLICT DO NOTHING', $casInserts[0]['sql']);
        self::assertStringNotContainsString('ON CONFLICT (company_id, dispatch_id)', $casInserts[0]['sql']);

        $journalInserts = array_values(array_filter(
            $pdo->executed,
            static fn (array $e): bool => str_contains($e['sql'], 'INSERT INTO ai_agt.action_journal'),
        ));
        self::assertCount(1, $journalInserts);
        self::assertStringContainsString('pg_catalog.to_timestamp(:recorded_at)', $journalInserts[0]['sql']);
        self::assertSame(1_760_000_123, $journalInserts[0]['params'][':recorded_at']);
    }

    /**
     * @param list<array<string, mixed>> $wireCalls
     * @param array<string, array<string, mixed>> $casStore
     */
    private function makeTransport(
        int &$txLevel,
        array &$wireCalls,
        int &$socketCalls,
        int &$casCalls,
        array &$casStore = [],
        bool $authorizeReplayed = false,
        bool $failSocketBeforeGeneration = false,
        bool $authorizeProofMissing = false,
    ): AgentHubMeteredModelTransport {
        $meteringAdapter = new ControLlmWireMeteringAdapter(
            wireRpcTransport: static function (string $endpoint, string $operation, array $payload) use (&$wireCalls, $authorizeReplayed, $authorizeProofMissing): array {
                $wireCalls[] = ['endpoint' => $endpoint, 'operation' => $operation, 'payload' => $payload];

                $authorization = [
                    'dispatch_authorized' => true,
                    'replayed' => $authorizeReplayed,
                    'external_effect_key' => hash('sha256', 'eff:unit'),
                    'dispatch_fence' => 1,
                ];
                if ($authorizeProofMissing) {
                    unset($authorization['external_effect_key'], $authorization['dispatch_fence']);
                }

                return match ($operation) {
                    'controllm.reserve_v2' => ['reservation_id' => 'res-unit-001', 'state' => 'reserved'],
                    'controllm.authorize_dispatch' => $authorization,
                    'controllm.release_v2' => ['state' => 'released'],
                    'controllm.capture_v2' => ['state' => 'settled'],
                    default => ['state' => 'ok'],
                };
            },
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
        );

        $receiptStore = new ReceiptStore(
            storageDirectory: $this->tempReceiptDir,
            transactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
        );

        return new AgentHubMeteredModelTransport(
            tenantTransactionLevelProbe: static function () use (&$txLevel): int {
                return $txLevel;
            },
            piiMasker: AgentHubMeteredModelTransport::passThroughPiiMasker(),
            clampingCalculator: new OutputClampingCalculator(),
            meteringAdapter: $meteringAdapter,
            acquireLocalCasGuard: static function (string $companyId, string $dispatchId, string $runId, string $resId, string $attemptKey) use (&$casCalls, &$casStore): bool {
                ++$casCalls;
                $key = $companyId.'|'.$dispatchId;
                if (isset($casStore[$key])) {
                    return false;
                }
                $casStore[$key] = ['guard_state' => 'guarded', 'run_id' => $runId, 'reservation_id' => $resId, 'attempt_key' => $attemptKey];

                return true;
            },
            markGuardReleased: static function (string $companyId, string $dispatchId) use (&$casStore): void {
                $casStore[$companyId.'|'.$dispatchId]['guard_state'] = 'released';
            },
            markGuardCaptured: static function (string $companyId, string $dispatchId, string $sha256) use (&$casStore): void {
                $casStore[$companyId.'|'.$dispatchId]['guard_state'] = 'captured';
                $casStore[$companyId.'|'.$dispatchId]['receipt_sha256'] = $sha256;
            },
            agentHubSocketTransport: static function (array $envelope, \Closure $onDelta) use (&$socketCalls, $failSocketBeforeGeneration): array {
                ++$socketCalls;
                if ($failSocketBeforeGeneration) {
                    throw new RuntimeException('AgentHub unix socket ECONNREFUSED before generation start');
                }
                $onDelta('OK');

                return [
                    'provider_call_id' => 'call-001',
                    'output' => ['text' => 'OK'],
                    'usage' => ['input_tokens' => 400, 'output_tokens' => 64],
                ];
            },
            receiptStore: $receiptStore,
            reverbStreamPublisher: static function (): void {},
            monotonicClockNs: static fn (): int => 1_000_000_000,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function makeScope(): array
    {
        return [
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'host_scope_hash' => str_repeat('b', 64),
        ];
    }

    /**
     * @return array{
     *   requested_max_output_tokens: int,
     *   model_hard_cap_tokens: int,
     *   context_window_tokens: int,
     *   estimated_input_tokens: int,
     *   available_credit_minor: int,
     *   output_token_price_minor_per_1k: int,
     *   input_token_price_minor_per_1k: int
     * }
     */
    private function defaultClampingInput(): array
    {
        return [
            'requested_max_output_tokens' => 4096,
            'model_hard_cap_tokens' => 8192,
            'context_window_tokens' => 128_000,
            'estimated_input_tokens' => 1000,
            'available_credit_minor' => 2548,
            'output_token_price_minor_per_1k' => 1000,
            'input_token_price_minor_per_1k' => 500,
        ];
    }
}
