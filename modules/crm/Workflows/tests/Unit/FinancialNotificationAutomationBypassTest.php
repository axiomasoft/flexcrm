<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaReconciliationConsumer;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventAction;
use FlexCrm\Modules\Workflows\Application\Actions\DispatchAutomationEventInput;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\RobotRegistryService;
use FlexCrm\Modules\Workflows\Application\Services\TwoPhaseConditionEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots\CreateTaskRobot;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;
use FlexCrm\Modules\Workflows\Presentation\Manifest\WorkflowsModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

/**
 * Regression test for financial notification bypass prevention across Workflows & VerticalHost (Z300).
 *
 * Neighbor stubs explicitly marked:
 * - InMemoryRuleSpy / InMemoryRunSpy / SpyStageController: in-memory Workflows persistence & stage stubs.
 * - SpyExternalLinkRepo / Mock ConnectionInterface: VerticalHost DB & link persistence stubs (zero DB writes expected).
 */
final class FinancialNotificationAutomationBypassTest extends TestCase
{
    public function testManifestRemovesFinancialPaymentConsumerWhilePreservingOtherConsumers(): void
    {
        $manifest = new WorkflowsModuleManifest();
        $consumers = $manifest->eventConsumers();

        $byName = [];
        foreach ($consumers as $consumer) {
            $byName[$consumer->consumerName] = $consumer->eventType;
        }

        self::assertArrayNotHasKey('workflows.auto_aifina_payment', $byName);
        self::assertNotContains('aifina.payment.reconciled.v1', array_values($byName));

        self::assertSame([
            'workflows.auto_core_created' => 'core.entity.created.v1',
            'workflows.auto_core_updated' => 'core.entity.updated.v1',
            'workflows.auto_sales_stage' => 'sales.deal.stage_changed.v1',
            'workflows.auto_tasks_created' => 'tasks.task.created.v1',
            'workflows.auto_wf_completed' => 'workflows.execution.completed.v1',
            'workflows.signing_evidence_recorded' => 'files.signing.evidence_recorded.v1',
        ], $byName);
    }

    public function testDirectDispatchBlocksFinancialSignalsBeforeRuleSelectionWithVerticalHostDisabled(): void
    {
        $accountId = UuidV7::generate();
        $companyA = UuidV7::generate();
        $companyB = UuidV7::generate();
        $stageStart = UuidV7::generate();
        $stagePaid = UuidV7::generate();
        $dealRef = 'sales.deal:'.UuidV7::generate();
        $ctxA = $this->makeContext($accountId, $companyA);

        $rules = new SpyAutomationRuleRepo();
        $runs = new SpyAutomationRunRepo();
        $stageCtrl = new SpyStageController($stageStart);
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'aifina.payment.reconciled.v1');
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'payment-settled');
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'invoice-created');
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'payment_received');

        $dispatch = $this->makeDispatchAction($rules, $runs, $stageCtrl);

        // Z300 matrix fed directly into Workflows (simulating VerticalHost disabled / direct outbox replay)
        $blockedInputs = [
            'incomplete_reconciled' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: ['account_id' => $accountId, 'company_id' => $companyA, 'event_type' => 'aifina.payment.reconciled.v1'],
            ),
            'unknown_status' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'event_type' => 'aifina.payment.reconciled.v1',
                    'payment_status' => 'mystery_status',
                ],
            ),
            'partial_status' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'event_type' => 'aifina.payment.reconciled.v1',
                    'payment_status' => 'PARTIAL',
                    'paid_minor' => '700000',
                    'due_minor' => '300000',
                    'currency' => 'RUB',
                ],
            ),
            'paid_first' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'event_type' => 'aifina.payment.reconciled.v1',
                    'payment_status' => 'paid',
                    'paid_minor' => '700000',
                    'currency' => 'RUB',
                ],
            ),
            'paid_repeat' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'event_type' => 'aifina.payment.reconciled.v1',
                    'payment_status' => 'paid',
                    'paid_minor' => '700000',
                    'currency' => 'RUB',
                ],
            ),
            'payment_settled_incomplete' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'payment-settled',
                stageId: $stageStart,
                snapshot: ['account_id' => $accountId, 'company_id' => $companyA, 'paidMinor' => '700000'],
            ),
            'invoice_created_no_currency' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'invoice-created',
                stageId: $stageStart,
                snapshot: ['account_id' => $accountId, 'company_id' => $companyA, 'invoice_entity_id' => 'doc_183'],
            ),
            'foreign_company_signal' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
                snapshot: ['account_id' => $accountId, 'company_id' => $companyB, 'payment_status' => 'paid'],
            ),
            'wrapped_in_payment_received_event_type' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'payment_received',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'event_type' => 'aifina.payment.reconciled.v1',
                    'payment_status' => 'paid',
                ],
            ),
            'wrapped_in_payment_received_refresh_source' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'payment_received',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'source' => 'signal_refresh_only',
                ],
            ),
            'wrapped_in_payment_received_webhook_source' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'payment_received',
                stageId: $stageStart,
                snapshot: [
                    'account_id' => $accountId,
                    'company_id' => $companyA,
                    'source' => 'aifina_webhook',
                ],
            ),
            'case_and_whitespace_variant' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: '  AiFina.Payment.Reconciled.V1  ',
                stageId: $stageStart,
                snapshot: ['payment_status' => 'paid'],
            ),
            'other_aifina_invoice_prefix' => new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.invoice.updated.v1',
                stageId: $stageStart,
                snapshot: ['currency' => 'RUB'],
            ),
        ];

        foreach ($blockedInputs as $label => $input) {
            $out = $dispatch->execute($input, $ctxA);
            self::assertSame([], $out->outcomes, sprintf('Expected 0 outcomes for %s', $label));
        }

        // Guard runs BEFORE rule lookup: 0 lookups, 0 runs, 0 stage transitions, 0 task logs
        self::assertSame(0, $rules->lookupCount);
        self::assertSame(0, $runs->reservedCount);
        self::assertSame(0, $stageCtrl->transitionCount);
        self::assertSame($stageStart, $stageCtrl->currentStageId($companyA, $dealRef));
        self::assertSame(0, $runs->stepLogCount);
    }

    public function testBothPathsWithVerticalHostEnabledProduceZeroTransitionsAndTasks(): void
    {
        $this->loadVerticalHostClasses();

        $accountId = UuidV7::generate();
        $companyA = UuidV7::generate();
        $companyB = UuidV7::generate();
        $stageStart = UuidV7::generate();
        $stagePaid = UuidV7::generate();
        $dealRef = 'sales.deal:'.UuidV7::generate();
        $ctxA = $this->makeContext($accountId, $companyA);

        $rules = new SpyAutomationRuleRepo();
        $runs = new SpyAutomationRunRepo();
        $stageCtrl = new SpyStageController($stageStart);
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'aifina.payment.reconciled.v1');
        $this->seedStageAndTaskRules($rules, $accountId, $companyA, $stagePaid, 'payment_received');
        $dispatch = $this->makeDispatchAction($rules, $runs, $stageCtrl);

        // Stubs for VerticalHost neighbor dependencies (no live PG needed)
        $db = self::createStub(ConnectionInterface::class);
        $links = new SpyExternalEntityLinkRepo();
        $claimed = [];
        $automationTriggers = [];
        $refreshRequests = [];

        $consumer = new AiFinaReconciliationConsumer(
            db: $db,
            entityLinks: $links,
            webhookSigningSecret: 'whsec_c57b_test_secret',
            webhookReplayFence: static function (string $acc, string $whId) use (&$claimed): bool {
                $key = $acc.':'.$whId;
                if (isset($claimed[$key])) {
                    return false;
                }
                $claimed[$key] = true;

                return true;
            },
            salesAutomationTrigger: static function (array $event) use (&$automationTriggers): void {
                $automationTriggers[] = $event;
            },
            clock: static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-27T08:00:00Z', new DateTimeZone('UTC')),
            f3PilotProfile: true,
            reconciliationRefreshRequester: static function (array $req) use (&$refreshRequests): void {
                $refreshRequests[] = $req;
            },
            knownScopeVerifier: static fn (string $acc, string $comp, ?string $pub): bool =>
                $acc === $accountId && $comp === $companyA && $pub === 'aifina',
            expectedPublisher: 'aifina',
        );

        $z300Events = [
            ['id' => 'wh_z300_incomplete', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_unknown', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'payment_status' => 'unknown_x', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_partial', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'payment_status' => 'PARTIAL', 'paid_minor' => '700000', 'due_minor' => '300000', 'currency' => 'RUB', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_paid_1', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'payment_status' => 'paid', 'paid_minor' => '700000', 'due_minor' => '300000', 'currency' => 'RUB', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_paid_2', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'payment_status' => 'paid', 'paid_minor' => '700000', 'due_minor' => '300000', 'currency' => 'RUB', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_inv_no_ccy', 'payload' => ['account_id' => $accountId, 'company_id' => $companyA, 'publisher' => 'aifina', 'event_type' => 'invoice-created', 'invoice_entity_id' => 'doc_183', 'local_entity_ref' => $dealRef], 'expect_refresh' => true],
            ['id' => 'wh_z300_foreign', 'payload' => ['account_id' => $accountId, 'company_id' => $companyB, 'publisher' => 'aifina', 'event_type' => 'aifina.payment.reconciled.v1', 'payment_status' => 'paid', 'local_entity_ref' => $dealRef], 'expect_refresh' => false],
        ];

        $now = 1_766_822_400;
        foreach ($z300Events as $case) {
            $raw = json_encode($case['payload'], JSON_THROW_ON_ERROR);
            $sig = 'v1,'.base64_encode(hash_hmac('sha256', sprintf('%s.%d.%s', $case['id'], $now, $raw), 'whsec_c57b_test_secret', true));
            $result = $consumer->consumeSignedWebhook($raw, [
                'webhook-id' => $case['id'],
                'webhook-timestamp' => (string) $now,
                'webhook-signature' => $sig,
            ], $now);

            self::assertSame(0, $result['effects_count']);
            self::assertFalse($result['link_upserted']);
            self::assertFalse($result['automation_triggered']);
            self::assertFalse($result['status_coerced_to_paid']);
            self::assertSame($case['expect_refresh'], $result['reconciliation_requested']);
            if (! $case['expect_refresh']) {
                self::assertSame('isolated', $result['status']);
            }

            // Replay the exact same payload directly into Workflows as well
            $wfOut = $dispatch->execute(new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: $case['payload']['event_type'],
                stageId: $stageStart,
                snapshot: $case['payload'],
            ), $ctxA);
            self::assertSame([], $wfOut->outcomes);
        }

        // Verify replay fence still denies duplicate webhook ID before any effects
        $dupPayload = $z300Events[3]['payload'];
        $dupRaw = json_encode($dupPayload, JSON_THROW_ON_ERROR);
        $dupSig = 'v1,'.base64_encode(hash_hmac('sha256', sprintf('%s.%d.%s', 'wh_z300_paid_1', $now, $dupRaw), 'whsec_c57b_test_secret', true));
        try {
            $_dup = $consumer->consumeSignedWebhook($dupRaw, [
                'webhook-id' => 'wh_z300_paid_1',
                'webhook-timestamp' => (string) $now,
                'webhook-signature' => $dupSig,
            ], $now);
            self::fail('Expected 409 aifina.webhook_replayed');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('aifina.webhook_replayed', $problem->errorCode);
        }

        self::assertSame(0, $links->upsertCount);
        self::assertSame([], $automationTriggers);
        self::assertCount(6, $refreshRequests);
        self::assertSame(0, $rules->lookupCount);
        self::assertSame(0, $runs->reservedCount);
        self::assertSame(0, $stageCtrl->transitionCount);
        self::assertSame(0, $runs->stepLogCount);
        self::assertSame($stageStart, $stageCtrl->currentStageId($companyA, $dealRef));
    }

    public function testConfirmedNonNotificationTriggersRemainActiveAndMissingCompanyFailsClosed(): void
    {
        $accountId = UuidV7::generate();
        $companyA = UuidV7::generate();
        $stageStart = UuidV7::generate();
        $stageNext = UuidV7::generate();
        $dealRef = 'sales.deal:'.UuidV7::generate();
        $ctxA = $this->makeContext($accountId, $companyA);

        $rules = new SpyAutomationRuleRepo();
        $runs = new SpyAutomationRunRepo();
        $stageCtrl = new SpyStageController($stageStart);
        $rules->save(new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyA,
            name: 'Confirmed stage trigger',
            entityType: 'sales.deal',
            boardId: null,
            stageId: $stageNext,
            priority: 10,
            ruleKind: AutomationRuleKind::StageTrigger,
            triggerEvent: 'sales.deal.stage_changed.v1',
        ));
        $dispatch = $this->makeDispatchAction($rules, $runs, $stageCtrl);

        // Positive: unrelated confirmed trigger continues to fire
        $ok = $dispatch->execute(new DispatchAutomationEventInput(
            entityType: 'sales.deal',
            entityRef: $dealRef,
            triggerEvent: 'sales.deal.stage_changed.v1',
            stageId: $stageStart,
            snapshot: ['amount_minor' => 500_000],
        ), $ctxA);
        self::assertCount(1, $ok->outcomes);
        self::assertSame('succeeded', $ok->outcomes[0]->status);
        self::assertSame(1, $stageCtrl->transitionCount);
        self::assertSame($stageNext, $stageCtrl->currentStageId($companyA, $dealRef));

        // Negative: missing active company fails closed with authorization error
        $noCompanyCtx = new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: null,
            companyMode: 'single',
            visibleCompanyIds: [],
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
        try {
            $_res = $dispatch->execute(new DispatchAutomationEventInput(
                entityType: 'sales.deal',
                entityRef: $dealRef,
                triggerEvent: 'aifina.payment.reconciled.v1',
                stageId: $stageStart,
            ), $noCompanyCtx);
            self::fail('Expected workflows.active_company_required.');
        } catch (DomainProblem $problem) {
            self::assertSame('workflows.active_company_required', $problem->errorCode);
        }
    }

    private function seedStageAndTaskRules(
        SpyAutomationRuleRepo $rules,
        string $accountId,
        string $companyId,
        string $targetStage,
        string $triggerEvent,
    ): void {
        $rules->save(new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            name: 'Stage change on '.$triggerEvent,
            entityType: 'sales.deal',
            boardId: null,
            stageId: $targetStage,
            priority: 10,
            ruleKind: AutomationRuleKind::StageTrigger,
            triggerEvent: $triggerEvent,
        ));
        $rules->save(new AutomationRule(
            id: UuidV7::generate(),
            accountId: $accountId,
            companyId: $companyId,
            name: 'Create task on '.$triggerEvent,
            entityType: 'sales.deal',
            boardId: null,
            stageId: $targetStage,
            priority: 20,
            ruleKind: AutomationRuleKind::StageRobots,
            triggerEvent: $triggerEvent,
            actionsSpec: [['robot_code' => 'core.create_task', 'title' => 'Close paid deal']],
        ));
    }

    private function makeDispatchAction(
        SpyAutomationRuleRepo $rules,
        SpyAutomationRunRepo $runs,
        SpyStageController $stageCtrl,
    ): DispatchAutomationEventAction {
        return new DispatchAutomationEventAction(
            rules: $rules,
            runs: $runs,
            evaluator: new TwoPhaseConditionEvaluator(),
            antiLoop: new AutomationAntiLoopService($runs, $rules, new RedisEntitySlidingWindow(), new TarifflerQuotaPacer()),
            robots: new RobotRegistryService([new CreateTaskRobot()]),
            stageController: $stageCtrl,
        );
    }

    private function makeContext(string $accountId, string $companyId): OperationContext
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

    private function loadVerticalHostClasses(): void
    {
        $root = dirname(__DIR__, 5);
        require_once $root.'/modules/crm/VerticalHost/src/Domain/Entities/ExternalEntityLink.php';
        require_once $root.'/modules/crm/VerticalHost/src/Domain/Contracts/ExternalEntityLinkRepository.php';
        require_once $root.'/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaReconciliationConsumer.php';
    }
}

final class SpyAutomationRuleRepo implements AutomationRuleRepository
{
    public int $lookupCount = 0;

    /** @var array<string, AutomationRule> */
    private array $items = [];

    public function findById(string $companyId, string $ruleId): ?AutomationRule
    {
        return $this->items[$ruleId] ?? null;
    }

    public function listByCompany(string $companyId, ?string $entityType = null, ?string $boardId = null, ?string $stageId = null, ?string $status = null, int $limit = 100): array
    {
        return array_values($this->items);
    }

    public function findActiveForTrigger(string $companyId, string $entityType, string $triggerEvent, ?string $boardId = null, ?string $stageId = null): array
    {
        ++$this->lookupCount;

        return array_values(array_filter(
            $this->items,
            static fn (AutomationRule $r): bool => $r->companyId === $companyId && $r->entityType === $entityType && $r->triggerEvent === $triggerEvent && $r->status === 'active',
        ));
    }

    public function save(AutomationRule $rule): AutomationRule
    {
        $this->items[$rule->id] = $rule;

        return $rule;
    }
}

final class SpyAutomationRunRepo implements AutomationRunRepository
{
    public int $reservedCount = 0;
    public int $stepLogCount = 0;

    /** @var array<string, AutomationRun> */
    private array $byId = [];
    /** @var array<string, list<AutomationStepLog>> */
    private array $logs = [];

    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun
    {
        return $this->byId[$runId] ?? null;
    }

    public function reserveRun(AutomationRun $candidate): array
    {
        ++$this->reservedCount;
        $this->byId[$candidate->id] = $candidate;

        return ['run' => $candidate, 'created' => true, 'conflict_reason' => null];
    }

    /** @phpstan-ignore missingType.iterableValue */
    public function updateStatus(string $companyId, string $runId, AutomationRunStatus $status, ?int $currentStepIdx = null, ?string $wakeupId = null, ?string $hitlTokenId = null, ?array $stepOutputs = null, ?string $finishedAtIso = null, ?string $callbackSecretHash = null): void
    {
        $run = $this->byId[$runId];
        $run->status = $status;
        if ($currentStepIdx !== null) {
            $run->currentStepIdx = $currentStepIdx;
        }
        if ($wakeupId !== null) {
            $run->wakeupId = $wakeupId;
        }
        if ($hitlTokenId !== null) {
            $run->hitlTokenId = $hitlTokenId;
        }
        if ($stepOutputs !== null) {
            $run->stepOutputs = $stepOutputs;
        }
        if ($callbackSecretHash !== null) {
            $run->callbackSecretHash = $callbackSecretHash;
        }
        $run->finishedAtIso = $finishedAtIso;
    }

    public function appendStepLog(AutomationStepLog $log): void
    {
        ++$this->stepLogCount;
        $this->logs[$log->runId][] = $log;
    }

    public function listStepLogs(string $companyId, string $runId): array
    {
        return $this->logs[$runId] ?? [];
    }
}

final class SpyStageController implements EntityStageController
{
    public int $transitionCount = 0;

    public function __construct(private string $stageId) {}

    public function loadSnapshot(string $companyId, string $entityRef): array
    {
        return ['stage_id' => $this->stageId];
    }

    public function currentStageId(string $companyId, string $entityRef): string
    {
        return $this->stageId;
    }

    public function transitionStage(string $companyId, string $entityRef, string $targetStageId, CausationEnvelope $envelope, OperationContext $ctx): bool
    {
        ++$this->transitionCount;
        $this->stageId = $targetStageId;

        return true;
    }
}

final class SpyExternalEntityLinkRepo implements ExternalEntityLinkRepository
{
    public int $upsertCount = 0;

    public function upsert(ExternalEntityLink $link): ExternalEntityLink
    {
        ++$this->upsertCount;

        return $link;
    }

    public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
    {
        return [];
    }

    public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
    {
        return [];
    }
}
