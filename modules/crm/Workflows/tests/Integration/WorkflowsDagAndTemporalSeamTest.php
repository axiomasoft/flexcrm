<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\CreateAutomationRuleAction;
use FlexCrm\Modules\Workflows\Application\Actions\CreateAutomationRuleInput;
use FlexCrm\Modules\Workflows\Application\Actions\StartWorkflowAction;
use FlexCrm\Modules\Workflows\Application\Actions\StartWorkflowInput;
use FlexCrm\Modules\Workflows\Application\Actions\SubmitApprovalDecisionAction;
use FlexCrm\Modules\Workflows\Application\Actions\SubmitApprovalDecisionInput;
use FlexCrm\Modules\Workflows\Application\Queries\DryRunAutomationRuleInput;
use FlexCrm\Modules\Workflows\Application\Queries\DryRunAutomationRuleQuery;
use FlexCrm\Modules\Workflows\Application\Queries\ExplainAutomationRunInput;
use FlexCrm\Modules\Workflows\Application\Queries\ExplainAutomationRunQuery;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\SodConflictEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinition;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRunRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgWorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Runtime\PgDagWorkflowRuntime;
use FlexCrm\Modules\Workflows\Infrastructure\Runtime\TemporalWorkflowRuntime;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class WorkflowsDagAndTemporalSeamTest extends TestCase
{
    public function testPgDagRuntimeClaimsTokenWithSkipLockedTalliesQuorumAndEmitsCompleted(): void
    {
        $companyId = UuidV7::generate();
        $requesterId = UuidV7::generate();
        $approver1 = UuidV7::generate();
        $approver2 = UuidV7::generate();
        $defId = UuidV7::generate();
        $dealId = UuidV7::generate();

        $sqlLog = [];
        $tokenStore = [];
        $execStore = [];

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('statement')->willReturnCallback(function (string $sql, array $bindings = []) use (&$sqlLog, &$tokenStore, &$execStore): bool {
            $sqlLog[] = $sql;
            if (str_contains($sql, 'INSERT INTO workflows.executions')) {
                $execStore[$bindings[0]] = [
                    'id' => $bindings[0],
                    'company_id' => $bindings[1],
                    'definition_id' => $bindings[2],
                    'definition_version' => $bindings[3],
                    'entity_type' => $bindings[4],
                    'entity_id' => $bindings[5],
                    'requester_user_id' => $bindings[6],
                    'runtime_backend' => $bindings[7],
                    'external_run_id' => $bindings[8],
                    'state' => $bindings[9],
                    'causation_depth' => $bindings[10],
                    'correlation_id' => $bindings[11],
                ];
            } elseif (str_contains($sql, 'UPDATE workflows.executions')) {
                $execStore[$bindings[4]]['state'] = $bindings[0];
                $execStore[$bindings[4]]['context_json'] = $bindings[1];
            } elseif (str_contains($sql, 'INSERT INTO workflows.step_tokens')) {
                $tokenStore[$bindings[0]] = [
                    'id' => $bindings[0],
                    'company_id' => $bindings[1],
                    'execution_id' => $bindings[2],
                    'parent_token_id' => $bindings[3],
                    'node_id' => $bindings[4],
                    'node_type' => $bindings[5],
                    'status' => $bindings[6],
                    'arrived_branches' => $bindings[7],
                    'expected_branches' => $bindings[8],
                    'fencing_token' => $bindings[9],
                ];
            }

            return true;
        });

        $conn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$sqlLog, &$tokenStore, &$execStore): ?object {
            $sqlLog[] = $sql;
            if (str_contains($sql, 'FOR UPDATE SKIP LOCKED')) {
                foreach ($tokenStore as $tok) {
                    if ($tok['execution_id'] === $bindings[1] && $tok['status'] === 'active') {
                        return (object) $tok;
                    }
                }

                return null;
            }
            if (str_contains($sql, 'FROM workflows.executions')) {
                $row = $execStore[$bindings[1]] ?? null;

                return $row !== null ? (object) $row : null;
            }

            return null;
        });

        $pgExecRepo = new PgWorkflowExecutionRepository($conn);
        $ballotRepo = new InMemoryIntegrationBallotRepo();
        $pgDag = new PgDagWorkflowRuntime($pgExecRepo, $ballotRepo);

        $version = new WorkflowDefinitionVersion(
            id: UuidV7::generate(),
            companyId: $companyId,
            definitionId: $defId,
            versionNo: 1,
            status: 'published',
            runtimeBackend: 'pg_dag',
            graphJson: [
                'nodes' => [
                    ['id' => 'start', 'type' => 'start'],
                    ['id' => 'approve_deal', 'type' => 'approval', 'quorum_weight' => 2, 'approvers' => [
                        ['user_id' => $approver1, 'weight' => 2],
                        ['user_id' => $approver2, 'weight' => 1],
                    ]],
                    ['id' => 'end', 'type' => 'end'],
                ],
                'edges' => [
                    ['from' => 'start', 'to' => 'approve_deal'],
                    ['from' => 'approve_deal', 'to' => 'end'],
                ],
            ],
            graphHash: hash('sha256', 'v1'),
        );

        $defRepo = new InMemoryIntegrationDefRepo($version);
        $startAction = new StartWorkflowAction($defRepo, $pgDag);
        $ctxRequester = $this->makeContext($companyId, $requesterId);

        $started = $startAction->execute(new StartWorkflowInput($defId, 'sales.deal', $dealId), $ctxRequester);
        self::assertSame('pg_dag', $started->runtimeBackend);
        self::assertSame('waiting_approval', $started->state);

        // Verify FOR UPDATE SKIP LOCKED was executed
        $skipLockedUsed = array_filter($sqlLog, static fn (string $s): bool => str_contains($s, 'FOR UPDATE SKIP LOCKED'));
        self::assertNotEmpty($skipLockedUsed);

        // Submit weighted approval decision: approver2 (weight 1 < server-side quorum 2) leaves pending; approver1 (weight 2) completes
        $pendingForApprover2 = $ballotRepo->listPendingForApprover($companyId, $approver2);
        self::assertCount(1, $pendingForApprover2);
        $pendingForApprover1 = $ballotRepo->listPendingForApprover($companyId, $approver1);
        self::assertCount(1, $pendingForApprover1);

        $emittedEvents = [];
        $decide = new SubmitApprovalDecisionAction(
            ballots: $ballotRepo,
            executions: $pgExecRepo,
            sodEvaluator: new SodConflictEvaluator(),
            onExecutionCompleted: static function (WorkflowExecution $exec) use (&$emittedEvents): void {
                $emittedEvents[] = ['event' => 'workflows.execution.completed.v1', 'entity_id' => $exec->entityId];
            },
            definitions: $defRepo,
        );

        $lowWeightOutcome = $decide->execute(
            new SubmitApprovalDecisionInput($pendingForApprover2[0]->id, 'approved', 'Partial vote'),
            $this->makeContext($companyId, $approver2),
        );
        self::assertSame('pending', $lowWeightOutcome->quorumOutcome);
        self::assertSame('waiting_approval', $lowWeightOutcome->executionState);
        self::assertFalse($lowWeightOutcome->completedEventEmitted);

        $decided = $decide->execute(
            new SubmitApprovalDecisionInput($pendingForApprover1[0]->id, 'approved', 'Deal approved'),
            $this->makeContext($companyId, $approver1),
        );
        self::assertSame('approved', $decided->quorumOutcome);
        self::assertSame('completed', $decided->executionState);
        self::assertTrue($decided->completedEventEmitted);
        self::assertSame([['event' => 'workflows.execution.completed.v1', 'entity_id' => $dealId]], $emittedEvents);
    }

    public function testTemporalSeamUsesRejectDuplicatePolicy(): void
    {
        $companyId = UuidV7::generate();
        $defId = UuidV7::generate();
        $dealId = UuidV7::generate();
        $capturedOptions = [];
        $callOrder = [];

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('statement')->willReturnCallback(function (string $sql, array $bindings = []) use (&$callOrder): bool {
            if (str_contains($sql, 'INSERT INTO workflows.executions')) {
                $callOrder[] = $bindings[8] === null ? 'save_intent' : 'save_dispatched';
            }

            return true;
        });
        $execRepo = new PgWorkflowExecutionRepository($conn);

        $temporal = new TemporalWorkflowRuntime(
            executions: $execRepo,
            starterBridge: static function (array $payload) use (&$capturedOptions, &$callOrder): array {
                $callOrder[] = 'temporal_rpc';
                $capturedOptions = $payload;

                return ['workflow_id' => $payload['workflow_id'], 'run_id' => 'temporal-run-001'];
            },
        );

        $version = new WorkflowDefinitionVersion(
            id: UuidV7::generate(),
            companyId: $companyId,
            definitionId: $defId,
            versionNo: 2,
            status: 'published',
            runtimeBackend: 'temporal',
            graphJson: ['nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'end', 'type' => 'end']], 'edges' => [['from' => 'start', 'to' => 'end']]],
            graphHash: hash('sha256', 'temporal-v2'),
        );

        $startAction = new StartWorkflowAction(new InMemoryIntegrationDefRepo($version), $temporal);
        $out = $startAction->execute(
            new StartWorkflowInput($defId, 'sales.deal', $dealId),
            $this->makeContext($companyId, UuidV7::generate()),
        );

        self::assertSame('temporal', $out->runtimeBackend);
        self::assertSame('temporal-run-001', $out->externalRunId);
        self::assertSame(TemporalWorkflowRuntime::WORKFLOW_ID_REUSE_POLICY, $capturedOptions['id_reuse_policy']);
        self::assertSame(TemporalWorkflowRuntime::REUSE_POLICY_REJECT_DUPLICATE, $capturedOptions['id_reuse_policy_code']);
        // S05: execution intent row is persisted BEFORE Temporal RPC is invoked
        self::assertSame(['save_intent', 'temporal_rpc', 'save_dispatched'], $callOrder);

        // S04: inside an open DB transaction without an outbox intent enqueuer, Temporal RPC fails closed
        $txConn = $this->createStub(Connection::class);
        $txConn->method('transactionLevel')->willReturn(1);
        $txConn->method('statement')->willReturn(true);
        $rpcCalledInTx = false;
        $temporalInTx = new TemporalWorkflowRuntime(
            executions: new PgWorkflowExecutionRepository($txConn),
            starterBridge: static function () use (&$rpcCalledInTx): array {
                $rpcCalledInTx = true;

                return ['workflow_id' => 'wf', 'run_id' => 'r'];
            },
            db: $txConn,
        );
        try {
            $_res = (new StartWorkflowAction(new InMemoryIntegrationDefRepo($version), $temporalInTx))
                ->execute(new StartWorkflowInput($defId, 'sales.deal', $dealId), $this->makeContext($companyId, UuidV7::generate()));
            self::fail('Expected S04 RuntimeException when Temporal RPC is attempted inside an open transaction.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('S04 violation', $e->getMessage());
            self::assertFalse($rpcCalledInTx);
        }

        // S04/S05: inside an open DB transaction WITH an outbox intent enqueuer, intent is queued without RPC
        $queuedIntents = [];
        $temporalQueued = new TemporalWorkflowRuntime(
            executions: new PgWorkflowExecutionRepository($txConn),
            starterBridge: static function () use (&$rpcCalledInTx): array {
                $rpcCalledInTx = true;

                return ['workflow_id' => 'wf', 'run_id' => 'r'];
            },
            db: $txConn,
            intentEnqueuer: static function (string $kind, array $payload) use (&$queuedIntents): void {
                $queuedIntents[] = ['kind' => $kind, 'workflow_id' => $payload['workflow_id']];
            },
        );
        $queuedOut = (new StartWorkflowAction(new InMemoryIntegrationDefRepo($version), $temporalQueued))
            ->execute(new StartWorkflowInput($defId, 'sales.deal', $dealId), $this->makeContext($companyId, UuidV7::generate()));
        self::assertFalse($rpcCalledInTx);
        self::assertNull($queuedOut->externalRunId);
        self::assertCount(1, $queuedIntents);
        self::assertSame('temporal.start', $queuedIntents[0]['kind']);
    }

    #[DataProvider('unconfirmedTemporalStarts')]
    public function testTemporalStartKeepsItsIntentWithoutAConfirmedRunId(?\Closure $bridge, ?object $client, string $message): void
    {
        $companyId = UuidV7::generate();
        $ctx = $this->makeContext($companyId, UuidV7::generate());
        $repo = $this->createMock(WorkflowExecutionRepository::class);
        $repo->expects(self::once())->method('save')->willReturnCallback(static function (WorkflowExecution $execution) use ($ctx): WorkflowExecution {
            self::assertNull($execution->externalRunId);
            self::assertSame('pending_dispatch', $execution->context['temporal_intent_state']);
            self::assertSame($ctx->operationId->value, $execution->context['temporal_operation_id']);

            return $execution;
        });
        $runtime = new TemporalWorkflowRuntime(executions: $repo, temporalClient: $client, starterBridge: $bridge);
        $version = new WorkflowDefinitionVersion(
            id: UuidV7::generate(), companyId: $companyId, definitionId: UuidV7::generate(), versionNo: 1,
            status: 'published', runtimeBackend: 'temporal', graphJson: ['nodes' => [], 'edges' => []], graphHash: hash('sha256', 'temporal'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $_execution = $runtime->startExecution(
            $version, 'sales.deal', UuidV7::generate(), new CausationEnvelope(UuidV7::generate(), UuidV7::generate(), 0), $ctx,
            ['temporal_intent_state' => 'dispatched', 'temporal_operation_id' => 'caller-supplied'],
        );
    }

    public static function unconfirmedTemporalStarts(): iterable
    {
        yield 'no transport' => [null, null, 'Temporal start transport is unavailable'];
        yield 'missing bridge run ID' => [static fn (): array => [], null, 'Temporal start returned no run ID'];
        yield 'blank bridge run ID' => [static fn (): array => ['run_id' => ' '], null, 'Temporal start returned no run ID'];
        yield 'missing SDK execution receipt' => [null, new class {
            public function newUntypedWorkflowStub(): object { return new \stdClass(); }
            public function start(): object { return new \stdClass(); }
        }, 'Temporal start returned no run ID'];
    }

    public function testTemporalSignalAndCancelWaitForTransport(): void
    {
        $repo = $this->createMock(WorkflowExecutionRepository::class);
        $storedContext = [];
        $repo->method('save')->willReturnCallback(static function (WorkflowExecution $execution) use (&$storedContext): WorkflowExecution {
            $storedContext = $execution->context;

            return $execution;
        });
        $repo->expects(self::never())->method('updateState');
        $execution = new WorkflowExecution(
            id: UuidV7::generate(), companyId: UuidV7::generate(), definitionId: UuidV7::generate(), definitionVersion: 1,
            entityType: 'sales.deal', entityId: UuidV7::generate(), requesterUserId: UuidV7::generate(),
            runtimeBackend: 'temporal', externalRunId: 'existing-run',
        );
        $ctx = $this->makeContext($execution->companyId, $execution->requesterUserId);
        $runtime = new TemporalWorkflowRuntime($repo);
        try {
            $_result = $runtime->signalExecution($execution, 'continue', [], $ctx);
            self::fail('Expected missing signal transport to fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Temporal signal transport is unavailable.', $error->getMessage());
        }
        self::assertSame('pending_dispatch', $storedContext['temporal_signal_intents'][0]['status']);
        self::assertArrayNotHasKey('last_temporal_signal', $storedContext);
        try {
            $_result = $runtime->cancelExecution($execution, 'withdrawn', $ctx);
            self::fail('Expected missing cancel transport to fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Temporal cancel transport is unavailable.', $error->getMessage());
        }
        self::assertSame('pending_dispatch', $storedContext['temporal_cancel_intent']['status']);
        self::assertSame('running', $execution->state);

        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $intents = [];
        $queued = new TemporalWorkflowRuntime($repo, db: $db, intentEnqueuer: static function (string $kind) use (&$intents): void {
            $intents[] = $kind;
        });
        $signalled = $queued->signalExecution($execution, 'continue', [], $ctx);
        $cancelled = $queued->cancelExecution($signalled, 'withdrawn', $ctx);
        self::assertSame(['temporal.signal', 'temporal.cancel'], $intents);
        self::assertSame('queued_after_commit', $signalled->context['temporal_signal_intents'][1]['status']);
        self::assertArrayNotHasKey('last_temporal_signal', $signalled->context);
        self::assertSame('queued_after_commit', $cancelled->context['temporal_cancel_intent']['status']);
        self::assertSame('running', $cancelled->state);
        self::assertNull($cancelled->finishedAtIso);
    }

    public function testDryRunReceiptAndExplainWaitForLsnWithPrimaryFallbackAndPg19AntiLoopSql(): void
    {
        $companyId = UuidV7::generate();
        $accountId = UuidV7::generate();
        $ctx = $this->makeContext($companyId, UuidV7::generate(), $accountId);
        $now = 1_700_000_000;

        $dryRun = new DryRunAutomationRuleQuery(clockEpoch: static fn (): int => $now);
        $dryOut = $dryRun->execute(new DryRunAutomationRuleInput(
            name: 'Payment won',
            entityType: 'sales.deal',
            ruleKind: 'stage_trigger',
            triggerEvent: 'payment_received',
        ), $ctx);
        self::assertSame(900, $dryOut->ttlSeconds);

        $rules = new InMemoryIntegrationRuleRepo();
        $createRule = new CreateAutomationRuleAction($rules, clockEpoch: static fn (): int => $now + 60);
        $created = $createRule->execute(new CreateAutomationRuleInput(
            name: 'Payment won',
            entityType: 'sales.deal',
            ruleKind: 'stage_trigger',
            triggerEvent: 'payment_received',
            dryRunReceiptId: $dryOut->dryRunReceiptId,
        ), $ctx);
        self::assertSame('active', $created->status);

        // ExplainAutomationRunQuery: WAIT FOR LSN timeout -> queries primaryDb for run + step logs
        $runId = UuidV7::generate();
        $entityRef = 'sales.deal:'.UuidV7::generate();
        $corrId = UuidV7::generate();
        $causId = UuidV7::generate();
        $runRow = (object) [
            'id' => $runId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'rule_id' => $created->ruleId,
            'entity_ref' => $entityRef,
            'correlation_id' => $corrId,
            'causation_id' => $causId,
            'causation_depth' => 0,
            'idempotency_key' => 'explain-1',
            'status' => 'succeeded',
        ];
        $logRow = (object) [
            'id' => UuidV7::generate(),
            'account_id' => $accountId,
            'company_id' => $companyId,
            'run_id' => $runId,
            'step_idx' => 0,
            'robot_code' => 'core.change_stage',
            'status' => 'succeeded',
            'attempt' => 1,
            'duration_ms' => 12,
        ];
        $run = new AutomationRun(
            id: $runId,
            accountId: $accountId,
            companyId: $companyId,
            ruleId: $created->ruleId,
            entityRef: $entityRef,
            boardId: null,
            stageIdAtStart: null,
            stageTransitionId: null,
            correlationId: $corrId,
            causationId: $causId,
            causationDepth: 0,
            idempotencyKey: 'explain-1',
            status: AutomationRunStatus::Succeeded,
        );
        $runsRepo = new InMemoryIntegrationRunRepo($run);

        $replicaSql = [];
        $replica = $this->createStub(ConnectionInterface::class);
        $replica->method('selectOne')->willReturnCallback(function (string $sql) use (&$replicaSql): object {
            $replicaSql[] = $sql;

            return (object) ['status' => 'timeout'];
        });
        $primaryQueries = [];
        $primary = $this->createStub(ConnectionInterface::class);
        $primary->method('selectOne')->willReturnCallback(function (string $sql) use (&$primaryQueries, $runRow): ?object {
            $primaryQueries[] = $sql;

            return str_contains($sql, 'FROM workflows.automation_runs') ? $runRow : null;
        });
        $primary->method('select')->willReturnCallback(function (string $sql) use (&$primaryQueries, $logRow): array {
            $primaryQueries[] = $sql;

            return str_contains($sql, 'FROM workflows.automation_step_logs') ? [$logRow] : [];
        });

        $explain = new ExplainAutomationRunQuery($runsRepo, $replica, $primary);
        $explained = $explain->execute(new ExplainAutomationRunInput($runId, '0/1A2B3C4D'), $ctx);

        self::assertStringContainsString("WAIT FOR LSN '0/1A2B3C4D' WITH (TIMEOUT '1s', NO_THROW)", $replicaSql[0]);
        self::assertFalse($explained->lsnSynced);
        self::assertSame('primary_fallback', $explained->readSource);
        self::assertCount(2, $primaryQueries);
        self::assertCount(1, $explained->steps);
        self::assertSame('core.change_stage', $explained->steps[0]->robotCode);

        // Replica hit path: when WAIT FOR LSN succeeds, reads both run and step logs from replicaDb (0 primary queries)
        $replicaHit = $this->createStub(ConnectionInterface::class);
        $replicaHit->method('selectOne')->willReturnCallback(function (string $sql) use ($runRow): ?object {
            if (str_contains($sql, 'WAIT FOR LSN')) {
                return (object) ['status' => 'success'];
            }

            return str_contains($sql, 'FROM workflows.automation_runs') ? $runRow : null;
        });
        $replicaHit->method('select')->willReturn([$logRow]);
        $primaryUnused = $this->createStub(ConnectionInterface::class);
        $primaryUnused->method('selectOne')->willThrowException(new RuntimeException('Primary should not be called when replica satisfies LSN.'));

        $explainReplica = new ExplainAutomationRunQuery($runsRepo, $replicaHit, $primaryUnused);
        $explainedFromReplica = $explainReplica->execute(new ExplainAutomationRunInput($runId, '0/1A2B3C4D'), $ctx);
        self::assertTrue($explainedFromReplica->lsnSynced);
        self::assertSame('replica', $explainedFromReplica->readSource);
        self::assertCount(1, $explainedFromReplica->steps);

        // Verify PgAutomationRunRepository uses PG 19 ON CONFLICT (correlation_antiloop) DO SELECT FOR SHARE
        $pgRunSql = [];
        $pgConn = $this->createStub(ConnectionInterface::class);
        $pgConn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$pgRunSql): ?object {
            $pgRunSql[] = $sql;
            if (str_contains($sql, 'INSERT INTO workflows.automation_runs')) {
                return (object) ['id' => $bindings[0], 'status' => 'queued', 'idempotency_key' => $bindings[11]];
            }

            return null;
        });
        $pgRuns = new PgAutomationRunRepository($pgConn);
        $reserved = $pgRuns->reserveRun($run);
        self::assertTrue($reserved['created']);
        $insertSql = array_values(array_filter($pgRunSql, static fn (string $s): bool => str_contains($s, 'DO SELECT FOR SHARE')));
        self::assertCount(1, $insertSql);
        self::assertStringContainsString('ON CONFLICT (account_id, correlation_id, rule_id, entity_ref)', $insertSql[0]);
    }

    public function testPgAutomationRunRepositoryHandlesAllThreeUniqueIndexesAndCausationDepth8(): void
    {
        $companyId = UuidV7::generate();
        $accountId = UuidV7::generate();
        $ruleId = UuidV7::generate();
        $entityRef = 'sales.deal:'.UuidV7::generate();
        $corrId = UuidV7::generate();
        $existingRunId = UuidV7::generate();

        // 1. Repeat (account_id, correlation_id, rule_id, entity_ref) with DIFFERENT idempotency_key -> correlation_antiloop -> HaltedLoop
        $connAntiLoop = $this->createStub(ConnectionInterface::class);
        $connAntiLoop->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use ($existingRunId, $accountId, $companyId, $ruleId, $entityRef, $corrId): ?object {
            if (str_contains($sql, 'INSERT INTO workflows.automation_runs')) {
                return (object) [
                    'id' => $existingRunId,
                    'status' => 'succeeded',
                    'idempotency_key' => 'original-idem-key',
                ];
            }
            if (str_contains($sql, 'WHERE company_id = ?::uuid AND id = ?::uuid')) {
                return (object) [
                    'id' => $existingRunId,
                    'account_id' => $accountId,
                    'company_id' => $companyId,
                    'rule_id' => $ruleId,
                    'entity_ref' => $entityRef,
                    'correlation_id' => $corrId,
                    'causation_id' => UuidV7::generate(),
                    'causation_depth' => 1,
                    'idempotency_key' => 'original-idem-key',
                    'status' => 'succeeded',
                ];
            }

            return null;
        });

        $pgRepo = new PgAutomationRunRepository($connAntiLoop);
        $candidate = new AutomationRun(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            ruleId: $ruleId,
            entityRef: $entityRef,
            boardId: null,
            stageIdAtStart: null,
            stageTransitionId: UuidV7::generate(),
            correlationId: $corrId,
            causationId: UuidV7::generate(),
            causationDepth: 1,
            idempotencyKey: 'different-idem-key',
        );
        $res = $pgRepo->reserveRun($candidate);
        self::assertFalse($res['created']);
        self::assertSame('correlation_antiloop', $res['conflict_reason']);

        $rule = new AutomationRule(
            id: $ruleId,
            accountId: $accountId,
            companyId: $companyId,
            name: 'Anti-loop PG test',
            entityType: 'sales.deal',
            boardId: null,
            stageId: null,
            priority: 100,
            ruleKind: \FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind::StageRobots,
            triggerEvent: 'stage_entered',
        );
        $antiLoop = new AutomationAntiLoopService(
            runs: $pgRepo,
            rules: new InMemoryIntegrationRuleRepo(),
            slidingWindow: new RedisEntitySlidingWindow(),
            quotaPacer: new TarifflerQuotaPacer(),
        );
        $admit = $antiLoop->admit($rule, $candidate, new CausationEnvelope($corrId, UuidV7::generate(), 1));
        self::assertFalse($admit['admitted']);
        self::assertSame('correlation_antiloop', $admit['reason']);
        self::assertSame(AutomationRunStatus::HaltedLoop, $admit['status']);

        // 2. Duplicate stage_transition_id -> conflict_reason = stage_transition
        $stageTxId = UuidV7::generate();
        $connStage = $this->createStub(ConnectionInterface::class);
        $connStage->method('selectOne')->willReturnCallback(function (string $sql) use ($existingRunId, $accountId, $companyId, $ruleId, $entityRef, $corrId, $stageTxId): ?object {
            if (str_contains($sql, 'stage_transition_id = ?::uuid')) {
                return (object) [
                    'id' => $existingRunId,
                    'account_id' => $accountId,
                    'company_id' => $companyId,
                    'rule_id' => $ruleId,
                    'entity_ref' => $entityRef,
                    'stage_transition_id' => $stageTxId,
                    'correlation_id' => $corrId,
                    'causation_id' => UuidV7::generate(),
                    'causation_depth' => 0,
                    'idempotency_key' => 'stage-idem-1',
                    'status' => 'queued',
                ];
            }

            return null;
        });
        $stageRes = (new PgAutomationRunRepository($connStage))->reserveRun(new AutomationRun(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            ruleId: $ruleId,
            entityRef: $entityRef,
            boardId: null,
            stageIdAtStart: null,
            stageTransitionId: $stageTxId,
            correlationId: UuidV7::generate(),
            causationId: UuidV7::generate(),
            causationDepth: 0,
            idempotencyKey: 'stage-idem-2',
        ));
        self::assertFalse($stageRes['created']);
        self::assertSame('stage_transition', $stageRes['conflict_reason']);

        // 3. StartWorkflowAction allows causationDepth=8 (CHECK <= 8) and rejects causationDepth=9
        $defId = UuidV7::generate();
        $dealId = UuidV7::generate();
        $version = new WorkflowDefinitionVersion(
            id: UuidV7::generate(),
            companyId: $companyId,
            definitionId: $defId,
            versionNo: 1,
            status: 'published',
            runtimeBackend: 'pg_dag',
            graphJson: ['nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'end', 'type' => 'end']], 'edges' => [['from' => 'start', 'to' => 'end']]],
            graphHash: hash('sha256', 'depth8'),
        );
        $savedDepth = null;
        $depthConn = $this->createStub(ConnectionInterface::class);
        $depthConn->method('statement')->willReturnCallback(function (string $sql, array $bindings = []) use (&$savedDepth): bool {
            if (str_contains($sql, 'INSERT INTO workflows.executions')) {
                $savedDepth = $bindings[10];
            }

            return true;
        });
        $depthConn->method('selectOne')->willReturn(null);
        $startAction = new StartWorkflowAction(new InMemoryIntegrationDefRepo($version), new PgDagWorkflowRuntime(new PgWorkflowExecutionRepository($depthConn)));
        $depth8Out = $startAction->execute(new StartWorkflowInput($defId, 'sales.deal', $dealId, causationDepth: 8), $this->makeContext($companyId, UuidV7::generate()));
        self::assertSame(8, $savedDepth);
        self::assertSame('running', $depth8Out->state);

        try {
            $_res = $startAction->execute(new StartWorkflowInput($defId, 'sales.deal', $dealId, causationDepth: 9), $this->makeContext($companyId, UuidV7::generate()));
            self::fail('Expected 422 workflows.causation_depth_exceeded at causationDepth=9.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('workflows.causation_depth_exceeded', $problem->errorCode);
        }
    }

    private function makeContext(string $companyId, string $actorId, ?string $accountId = null): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId ?? UuidV7::generate()),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString($actorId),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 5_000_000_000,
            channel: 'in_process',
        );
    }
}

final readonly class InMemoryIntegrationDefRepo implements WorkflowDefinitionRepository
{
    public function __construct(private WorkflowDefinitionVersion $version) {}

    public function findById(string $companyId, string $definitionId): ?WorkflowDefinition { return null; }
    public function findByCode(string $companyId, string $code): ?WorkflowDefinition { return null; }
    public function listActive(string $companyId, ?string $entityType = null, int $limit = 50): array { return []; }
    public function findActiveVersion(string $companyId, string $definitionId): ?WorkflowDefinitionVersion
    {
        return $this->version->companyId === $companyId && $this->version->definitionId === $definitionId ? $this->version : null;
    }
    public function saveDefinitionWithDraftVersion(WorkflowDefinition $definition, WorkflowDefinitionVersion $version): WorkflowDefinitionVersion { return $version; }
}

final class InMemoryIntegrationBallotRepo implements ApprovalBallotRepository
{
    /** @var array<string, ApprovalBallot> */
    private array $items = [];

    public function findById(string $companyId, string $ballotId): ?ApprovalBallot
    {
        return $this->items[$ballotId] ?? null;
    }

    public function listByExecutionStep(string $companyId, string $executionId, string $stepKey): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (ApprovalBallot $b): bool => $b->executionId === $executionId && $b->stepKey === $stepKey,
        ));
    }

    public function listPendingForApprover(string $companyId, string $approverUserId, int $limit = 50): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (ApprovalBallot $b): bool => $b->approverUserId === $approverUserId && $b->decision === null,
        ));
    }

    public function save(ApprovalBallot $ballot): ApprovalBallot
    {
        $this->items[$ballot->id] = $ballot;

        return $ballot;
    }
}

final class InMemoryIntegrationRuleRepo implements AutomationRuleRepository
{
    /** @var array<string, AutomationRule> */
    private array $items = [];

    public function findById(string $companyId, string $ruleId): ?AutomationRule { return $this->items[$ruleId] ?? null; }
    public function listByCompany(string $companyId, ?string $entityType = null, ?string $boardId = null, ?string $stageId = null, ?string $status = null, int $limit = 100): array { return array_values($this->items); }
    public function findActiveForTrigger(string $companyId, string $entityType, string $triggerEvent, ?string $boardId = null, ?string $stageId = null): array { return array_values($this->items); }
    public function save(AutomationRule $rule): AutomationRule { $this->items[$rule->id] = $rule; return $rule; }
}

final class InMemoryIntegrationRunRepo implements AutomationRunRepository
{
    public function __construct(private AutomationRun $run) {}
    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun { return $this->run->id === $runId ? $this->run : null; }
    public function reserveRun(AutomationRun $candidate): array { return ['run' => $candidate, 'created' => true, 'conflict_reason' => null]; }
    public function updateStatus(string $companyId, string $runId, AutomationRunStatus $status, ?int $currentStepIdx = null, ?string $wakeupId = null, ?string $hitlTokenId = null, ?array $stepOutputs = null, ?string $finishedAtIso = null, ?string $callbackSecretHash = null): void {}
    public function appendStepLog(AutomationStepLog $log): void {}
    public function listStepLogs(string $companyId, string $runId): array { return []; }
}
