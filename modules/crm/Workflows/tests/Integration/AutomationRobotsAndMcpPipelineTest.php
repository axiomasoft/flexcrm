<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventAction;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventInput;
use FlexCrm\Modules\Workflows\Application\Actions\HandleRobotCallbackAction;
use FlexCrm\Modules\Workflows\Application\Actions\HandleRobotCallbackInput;
use FlexCrm\Modules\Workflows\Application\Actions\ResumeAutomationHitlAction;
use FlexCrm\Modules\Workflows\Application\Actions\ResumeAutomationHitlInput;
use FlexCrm\Modules\Workflows\Application\Actions\ResumeAutomationWakeupAction;
use FlexCrm\Modules\Workflows\Application\Actions\ResumeAutomationWakeupInput;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\RobotRegistryService;
use FlexCrm\Modules\Workflows\Application\Services\TwoPhaseConditionEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\AiCreditBudgetGuard;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Contracts\ExternalEgressGateway;
use FlexCrm\Modules\Workflows\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\AiRunAgentRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\AssignResponsibleRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\ChangeStageRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\CreateTaskRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\GenerateDocumentRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\HttpRequestProxymaRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\PartnerAppRobotAdapter;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\SendChatMessageRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;
use FlexCrm\Modules\Workflows\Presentation\Manifest\WorkflowsModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Tools\Lint\NamingLintRunner;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class AutomationRobotsAndMcpPipelineTest extends TestCase
{
    public function testStageTriggerDelayedRecheckAndAiHitlResumePipeline(): void
    {
        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $stageStart = UuidV7::generate();
        $stageTarget = UuidV7::generate();
        $dealRef = 'sales.deal:'.UuidV7::generate();
        $ctx = $this->makeContext($companyId, $accountId);

        $rules = new PipelineRuleRepo();
        $runs = new PipelineRunRepo();
        $stageCtrl = new InMemoryStageController($stageStart, ['amount_minor' => 500_000, 'stage_id' => $stageStart]);
        $wakeups = new InMemoryWakeupScheduler();
        $budget = new InMemoryAiBudgetGuard();
        $tokenizedPrompts = [];

        $registry = new RobotRegistryService([
            new CreateTaskRobot(),
            new ChangeStageRobot($stageCtrl),
            new AssignResponsibleRobot(),
            new SendChatMessageRobot(),
            new GenerateDocumentRobot(),
            new HttpRequestProxymaRobot(new InMemoryEgressGateway()),
            new AiRunAgentRobot(
                budgetGuard: $budget,
                privacyTokenizer: static function (string $prompt) use (&$tokenizedPrompts): string {
                    $masked = str_replace('Ivan Petrov', '[[PII_PER_1]]', $prompt);
                    $tokenizedPrompts[] = $masked;

                    return $masked;
                },
            ),
            new PartnerAppRobotAdapter(new InMemoryEgressGateway()),
        ]);

        $antiLoop = new AutomationAntiLoopService($runs, $rules, new RedisEntitySlidingWindow(), new TarifflerQuotaPacer());
        $evaluator = new TwoPhaseConditionEvaluator();

        // 1. Positive: stage_trigger on payment_received transitions deal to target stage
        $triggerRule = new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            name: 'Move deal on payment',
            entityType: 'sales.deal',
            boardId: null,
            stageId: $stageTarget,
            priority: 10,
            ruleKind: AutomationRuleKind::StageTrigger,
            triggerEvent: 'payment_received',
        );
        $rules->save($triggerRule);

        $dispatch = new DispatchAutomationEventAction($rules, $runs, $evaluator, $antiLoop, $registry, $stageCtrl, $wakeups);
        $trigOut = $dispatch->execute(new DispatchAutomationEventInput(
            entityType: 'sales.deal',
            entityRef: $dealRef,
            triggerEvent: 'payment_received',
            stageId: $stageStart,
            snapshot: ['amount_minor' => 500_000],
        ), $ctx);

        self::assertCount(1, $trigOut->outcomes);
        self::assertSame('succeeded', $trigOut->outcomes[0]->status);
        self::assertSame($stageTarget, $stageCtrl->currentStageId($companyId, $dealRef));

        // 2. Positive: stage_robots with delay + recheck_after_delay=true + AiRunAgentRobot (152-FZ + HITL + resume)
        $stageCtrl->setStage($stageTarget);
        $robotRule = new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            name: 'Delayed AI + Task + Doc + Partner',
            entityType: 'sales.deal',
            boardId: null,
            stageId: $stageTarget,
            priority: 20,
            ruleKind: AutomationRuleKind::StageRobots,
            triggerEvent: 'stage_entered',
            conditionsAst: ['op' => 'gte', 'field' => 'amount_minor', 'value' => 100_000],
            recheckAfterDelay: true,
            abortOnStageExit: true,
            delaySpec: ['mode' => 'delay', 'delay_seconds' => 300],
            actionsSpec: [
                [
                    'robot_code' => 'ai.run_agent',
                    'auto_mode' => true,
                    'escalate_to_hitl' => true,
                    'estimated_credits' => 3,
                    'prompt' => 'Draft contract summary for Ivan Petrov',
                    'tools' => [['name' => 'external_send', 'openWorldHint' => true, 'destructiveHint' => false]],
                ],
                [
                    'robot_code' => 'core.generate_document',
                    'template_code' => 'deal_contract_v1',
                ],
                [
                    'robot_code' => 'app.acme_sign.send_envelope',
                    'delivery_mode' => 'async_waitpoint',
                    'callback_token' => 'cb-tok-123',
                ],
            ],
            maxAiCreditsPerRun: 10,
            dailyAiCreditCap: 100,
        );
        $rules->save($robotRule);

        $delayedOut = $dispatch->execute(new DispatchAutomationEventInput(
            entityType: 'sales.deal',
            entityRef: $dealRef,
            triggerEvent: 'stage_entered',
            stageId: $stageTarget,
            snapshot: ['amount_minor' => 500_000],
        ), $ctx);

        self::assertSame('waiting_wakeup', $delayedOut->outcomes[0]->status);
        $runId = (string) $delayedOut->outcomes[0]->runId;
        self::assertSame(sprintf('rule:%s:ent:%s', $robotRule->id, $dealRef), $wakeups->lastDedupeKey);

        // Resume wakeup -> Phase 2 recheck passes -> AiRunAgentRobot tokenizes PII, hits HITL pause
        $resumeWakeup = new ResumeAutomationWakeupAction($runs, $rules, $evaluator, $antiLoop, $registry, $stageCtrl);
        $wakeupOut = $resumeWakeup->execute(new ResumeAutomationWakeupInput($runId), $ctx);
        self::assertTrue($wakeupOut->proceeded);
        self::assertSame('waiting_hitl', $wakeupOut->status);
        self::assertSame(['Draft contract summary for [[PII_PER_1]]'], $tokenizedPrompts);

        $pausedRun = $runs->findById($companyId, $runId);
        self::assertNotNull($pausedRun?->hitlTokenId);

        // Resume HITL -> runs GenerateDocumentRobot -> pauses at PartnerApp async_waitpoint
        $resumeHitl = new ResumeAutomationHitlAction($runs, $rules, $antiLoop, $registry, $stageCtrl);
        $hitlOut = $resumeHitl->execute(new ResumeAutomationHitlInput($runId, (string) $pausedRun?->hitlTokenId, approved: true), $ctx);
        self::assertSame('waiting_callback', $hitlOut->status);

        $waitingCbRun = $runs->findById($companyId, $runId);
        self::assertNotSame('cb-tok-123', $waitingCbRun?->wakeupId);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $waitingCbRun?->wakeupId);
        self::assertSame(hash('sha256', 'cb-tok-123'), $waitingCbRun?->callbackSecretHash);

        // Negative: callback fails closed when callbackToken is wrong (403 automation.callback_token_mismatch)
        $callback = new HandleRobotCallbackAction($runs, $rules, $antiLoop, $registry, $stageCtrl);
        try {
            $_res = $callback->execute(new HandleRobotCallbackInput($runId, 'wrong-token', succeeded: true), $ctx);
            self::fail('Expected 403 automation.callback_token_mismatch for wrong token.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('automation.callback_token_mismatch', $problem->errorCode);
        }

        // Negative: callback fails closed when callbackSecretHash is null (S11 fail-closed)
        $savedHash = $waitingCbRun?->callbackSecretHash;
        if ($waitingCbRun !== null) {
            $waitingCbRun->callbackSecretHash = null;
        }
        try {
            $_res = $callback->execute(new HandleRobotCallbackInput($runId, 'cb-tok-123', succeeded: true), $ctx);
            self::fail('Expected 403 automation.callback_token_mismatch when callbackSecretHash is null.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('automation.callback_token_mismatch', $problem->errorCode);
        } finally {
            if ($waitingCbRun !== null) {
                $waitingCbRun->callbackSecretHash = $savedHash;
            }
        }

        // Handle partner robot callback with valid token -> finishes succeeded
        $cbOut = $callback->execute(new HandleRobotCallbackInput($runId, 'cb-tok-123', succeeded: true, outputPayload: ['signed' => true]), $ctx);
        self::assertSame('succeeded', $cbOut->status);
    }

    public function testManifestExposesTheCanonicalWorkflowOperationsAndMcpTools(): void
    {
        $root = dirname(__DIR__, 5);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
        }
        if (! class_exists(NamingLintRunner::class)) {
            require_once $root.'/tools/src/Lint/NamingLintRunner.php';
        }

        $manifest = new WorkflowsModuleManifest();
        $bridge = new SdkManifestBridge();
        $spec = $bridge->bridgeModuleManifest($manifest);

        self::assertSame('workflows', $spec->moduleSlug);
        self::assertSame(['workflows'], $spec->ownedSchemas);
        self::assertCount(14, $spec->operations);

        $toolsByOperation = [];
        foreach ($spec->operations as $operation) {
            if ($operation->mcp !== null) {
                $toolsByOperation[$operation->operationId] = $operation->mcp['name'];
            }
        }
        ksort($toolsByOperation);
        self::assertSame([
            'workflows.approvals.configure_ooo' => 'workflows_configure_ooo_delegation',
            'workflows.approvals.list_pending' => 'workflows_list_pending_approvals',
            'workflows.approvals.submit_decision' => 'workflows_submit_approval_decision',
            'workflows.definitions.create_draft' => 'workflows_create_draft_from_prompt',
            'workflows.definitions.list' => 'workflows_list_definitions',
            'workflows.executions.cancel' => 'workflows_cancel_execution',
            'workflows.executions.get_status' => 'workflows_get_execution_status',
            'workflows.executions.start' => 'workflows_start_workflow',
        ], $toolsByOperation);
    }

    private function makeContext(string $companyId, string $accountId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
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

final class PipelineRuleRepo implements AutomationRuleRepository
{
    /** @var array<string, AutomationRule> */
    private array $items = [];

    public function findById(string $companyId, string $ruleId): ?AutomationRule { return $this->items[$ruleId] ?? null; }
    public function listByCompany(string $companyId, ?string $entityType = null, ?string $boardId = null, ?string $stageId = null, ?string $status = null, int $limit = 100): array { return array_values($this->items); }
    public function findActiveForTrigger(string $companyId, string $entityType, string $triggerEvent, ?string $boardId = null, ?string $stageId = null): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (AutomationRule $r): bool => $r->companyId === $companyId && $r->entityType === $entityType && $r->triggerEvent === $triggerEvent && $r->status === 'active',
        ));
    }
    public function save(AutomationRule $rule): AutomationRule { $this->items[$rule->id] = $rule; return $rule; }
}

final class PipelineRunRepo implements AutomationRunRepository
{
    /** @var array<string, AutomationRun> */
    private array $byId = [];
    /** @var array<string, list<AutomationStepLog>> */
    private array $logs = [];

    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun { return $this->byId[$runId] ?? null; }
    public function reserveRun(AutomationRun $candidate): array { $this->byId[$candidate->id] = $candidate; return ['run' => $candidate, 'created' => true, 'conflict_reason' => null]; }
    public function updateStatus(string $companyId, string $runId, AutomationRunStatus $status, ?int $currentStepIdx = null, ?string $wakeupId = null, ?string $hitlTokenId = null, ?array $stepOutputs = null, ?string $finishedAtIso = null, ?string $callbackSecretHash = null): void
    {
        $run = $this->byId[$runId];
        $run->status = $status;
        if ($currentStepIdx !== null) { $run->currentStepIdx = $currentStepIdx; }
        if ($wakeupId !== null) { $run->wakeupId = $wakeupId; }
        if ($hitlTokenId !== null) { $run->hitlTokenId = $hitlTokenId; }
        if ($stepOutputs !== null) { $run->stepOutputs = $stepOutputs; }
        if ($callbackSecretHash !== null) { $run->callbackSecretHash = $callbackSecretHash; }
        $run->finishedAtIso = $finishedAtIso;
    }
    public function appendStepLog(AutomationStepLog $log): void { $this->logs[$log->runId][] = $log; }
    public function listStepLogs(string $companyId, string $runId): array { return $this->logs[$runId] ?? []; }
}

final class InMemoryStageController implements EntityStageController
{
    /** @param array<string, mixed> $snapshot */
    public function __construct(private string $stageId, private array $snapshot) {}
    public function setStage(string $stageId): void { $this->stageId = $stageId; $this->snapshot['stage_id'] = $stageId; }
    public function loadSnapshot(string $companyId, string $entityRef): array { return $this->snapshot; }
    public function currentStageId(string $companyId, string $entityRef): ?string { return $this->stageId; }
    public function transitionStage(string $companyId, string $entityRef, string $targetStageId, CausationEnvelope $envelope, OperationContext $ctx): bool
    {
        $this->setStage($targetStageId);

        return true;
    }
}

final class InMemoryWakeupScheduler implements WakeupScheduler
{
    public ?string $lastDedupeKey = null;

    public function schedule(string $companyId, string $entityRef, string $wakeupType, string $dedupeKey, DateTimeImmutable $fireAtUtc, array $payload, OperationContext $ctx): string
    {
        $this->lastDedupeKey = $dedupeKey;

        return UuidV7::generate();
    }

    public function cancelByDedupeKey(string $companyId, string $dedupeKey): bool { return true; }
}

final class InMemoryAiBudgetGuard implements AiCreditBudgetGuard
{
    public function reserve(string $accountId, string $companyId, string $runId, int $requestedCredits, int $maxPerRun, int $dailyCap): array
    {
        return ['reserved' => true, 'reservation_id' => 'res-'.UuidV7::generate(), 'reason' => null];
    }
    public function settle(string $reservationId, int $consumedCredits): void {}
    public function release(string $reservationId): void {}
}

final class InMemoryEgressGateway implements ExternalEgressGateway
{
    public function send(string $accountId, string $method, string $url, array $headers, string $body, int $timeoutMs = 5000): array
    {
        return ['status_code' => 200, 'body' => '{"ok":true}'];
    }
}
