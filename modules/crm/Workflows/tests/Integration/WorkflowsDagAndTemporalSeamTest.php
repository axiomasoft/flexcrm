<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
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
use FlexCrm\Modules\Workflows\Application\Services\SodConflictEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\ApprovalBallot;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinition;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowDefinitionVersion;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgAutomationRunRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg\PgWorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Runtime\PgDagWorkflowRuntime;
use FlexCrm\Modules\Workflows\Infrastructure\Runtime\TemporalWorkflowRuntime;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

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
                    ['id' => 'approve_deal', 'type' => 'approval', 'approvers' => [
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

        // Submit weighted approval decision by approver1 (weight 2 >= quorum 2) -> completes & emits workflows.execution.completed.v1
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
        );

        $decided = $decide->execute(
            new SubmitApprovalDecisionInput($pendingForApprover1[0]->id, 'approved', 'Deal approved', quorumWeight: 2),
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

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('statement')->willReturn(true);
        $execRepo = new PgWorkflowExecutionRepository($conn);

        $temporal = new TemporalWorkflowRuntime(
            executions: $execRepo,
            starterBridge: static function (array $payload) use (&$capturedOptions): array {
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

        // ExplainAutomationRunQuery: WAIT FOR LSN timeout -> primary_fallback
        $runId = UuidV7::generate();
        $run = new AutomationRun(
            id: $runId,
            accountId: $accountId,
            companyId: $companyId,
            ruleId: $created->ruleId,
            entityRef: 'sales.deal:'.UuidV7::generate(),
            boardId: null,
            stageIdAtStart: null,
            stageTransitionId: null,
            correlationId: UuidV7::generate(),
            causationId: UuidV7::generate(),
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
        $primary = $this->createStub(ConnectionInterface::class);

        $explain = new ExplainAutomationRunQuery($runsRepo, $replica, $primary);
        $explained = $explain->execute(new ExplainAutomationRunInput($runId, '0/1A2B3C4D'), $ctx);

        self::assertStringContainsString("WAIT FOR LSN '0/1A2B3C4D' WITH (TIMEOUT '1s', NO_THROW)", $replicaSql[0]);
        self::assertFalse($explained->lsnSynced);
        self::assertSame('primary_fallback', $explained->readSource);

        // Verify PgAutomationRunRepository uses PG 19 ON CONFLICT DO SELECT FOR SHARE
        $pgRunSql = [];
        $pgConn = $this->createStub(ConnectionInterface::class);
        $pgConn->method('selectOne')->willReturnCallback(function (string $sql, array $bindings = []) use (&$pgRunSql): object {
            $pgRunSql[] = $sql;

            return (object) ['id' => $bindings[0], 'status' => 'queued'];
        });
        $pgRuns = new PgAutomationRunRepository($pgConn);
        $reserved = $pgRuns->reserveRun($run);
        self::assertTrue($reserved['created']);
        self::assertStringContainsString('DO SELECT FOR SHARE', $pgRunSql[0]);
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
    public function updateStatus(string $companyId, string $runId, AutomationRunStatus $status, ?int $currentStepIdx = null, ?string $wakeupId = null, ?string $hitlTokenId = null, ?array $stepOutputs = null, ?string $finishedAtIso = null): void {}
    public function appendStepLog(AutomationStepLog $log): void {}
    public function listStepLogs(string $companyId, string $runId): array { return []; }
}
