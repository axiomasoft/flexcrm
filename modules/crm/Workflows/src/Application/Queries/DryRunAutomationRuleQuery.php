<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\TwoPhaseConditionEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class DryRunAutomationRuleInput
{
    public function __construct(
        public string $name,
        public string $entityType,
        public string $ruleKind,
        public string $triggerEvent,
        public string $conditionsAstJson = '{"op":"always_true"}',
        public string $actionsSpecJson = '[]',
        public ?string $sampleEntityRef = null,
    ) {}
}

final readonly class DryRunAutomationRuleOutput
{
    /**
     * @param list<string> $plannedRobots
     */
    public function __construct(
        public string $dryRunReceiptId,
        public int $ttlSeconds,
        public bool $conditionsMatched,
        public array $plannedRobots,
        public int $estimatedAiCredits,
        public string $expiresAtIso,
    ) {}
}

#[Operation(
    id: 'automation.rules.dry_run',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Dry-run an automation rule AST & robot actions and issue a 15-minute dry_run_receipt_id.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/automation/rules/dry-run')]
#[ExposeWire(path: '/internal/v1/workflows/automation/dry-run-rule', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'automation_dry_run_rule',
    description: 'Simulate a stage automation rule before creation and obtain a 15-minute dry_run_receipt_id.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.automation.view')]
#[RequiresEntitlement(featureKey: 'workflows.automation.enabled', appSlot: 'plan:base')]
final readonly class DryRunAutomationRuleQuery
{
    public const int RECEIPT_TTL_SECONDS = 900;

    /**
     * @param (Closure(): int)|null $clockEpoch
     * @param (Closure(string, string, int): void)|null $receiptRecorder
     */
    public function __construct(
        private TwoPhaseConditionEvaluator $evaluator = new TwoPhaseConditionEvaluator(),
        private ?EntityStageController $stageController = null,
        private ?Closure $clockEpoch = null,
        private ?Closure $receiptRecorder = null,
        private string $hmacSecret = 'flexcrm-automation-dryrun-key',
    ) {}

    #[\NoDiscard]
    public function execute(DryRunAutomationRuleInput $input, OperationContext $ctx): DryRunAutomationRuleOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        if (AutomationRuleKind::tryFrom($input->ruleKind) === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.invalid_rule_kind',
                detail: sprintf('Unsupported automation ruleKind "%s".', $input->ruleKind),
            );
        }

        $ast = json_decode($input->conditionsAstJson, true);
        $actions = json_decode($input->actionsSpecJson, true);
        if (! is_array($ast) || ! is_array($actions)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.invalid_spec_json',
                detail: 'conditionsAstJson and actionsSpecJson must be valid JSON.',
            );
        }

        $snapshot = [];
        if ($input->sampleEntityRef !== null && $this->stageController !== null) {
            $snapshot = $this->stageController->loadSnapshot($companyId, $input->sampleEntityRef);
        }

        $eval = $this->evaluator->evaluatePhaseOne($ast, $snapshot);
        $plannedRobots = [];
        $estimatedCredits = 0;
        foreach ($actions as $step) {
            if (! is_array($step)) {
                continue;
            }
            $code = (string) ($step['robot_code'] ?? '');
            if ($code !== '') {
                $plannedRobots[] = $code;
            }
            if ($code === 'ai.run_agent') {
                $estimatedCredits += max(1, (int) ($step['estimated_credits'] ?? 1));
            }
        }

        $now = $this->clockEpoch !== null ? ($this->clockEpoch)() : time();
        $expiresAt = $now + self::RECEIPT_TTL_SECONDS;
        $specHash = self::computeSpecHash(
            companyId: $companyId,
            name: $input->name,
            entityType: $input->entityType,
            ruleKind: $input->ruleKind,
            triggerEvent: $input->triggerEvent,
            conditionsAstJson: $input->conditionsAstJson,
            actionsSpecJson: $input->actionsSpecJson,
        );
        $receiptId = self::mintSignedReceipt($companyId, $specHash, $expiresAt, $this->hmacSecret);

        if ($this->receiptRecorder !== null) {
            ($this->receiptRecorder)($receiptId, $companyId, $expiresAt);
        }

        return new DryRunAutomationRuleOutput(
            dryRunReceiptId: $receiptId,
            ttlSeconds: self::RECEIPT_TTL_SECONDS,
            conditionsMatched: $eval['matched'],
            plannedRobots: $plannedRobots,
            estimatedAiCredits: $estimatedCredits,
            expiresAtIso: gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
        );
    }

    #[\NoDiscard]
    public static function computeSpecHash(
        string $companyId,
        string $name,
        string $entityType,
        string $ruleKind,
        string $triggerEvent,
        string $conditionsAstJson = '{"op":"always_true"}',
        string $actionsSpecJson = '[]',
    ): string {
        $jcs = new JcsCanonicalizer();
        try {
            $canonicalConditions = $jcs->canonicalize($conditionsAstJson);
            $canonicalActions = $jcs->canonicalize($actionsSpecJson);
        } catch (JsonException|DuplicateJsonKeyException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.invalid_spec_json',
                detail: 'conditionsAstJson and actionsSpecJson must be valid canonical JSON without duplicate keys.',
                previous: $e,
            );
        }

        return hash('sha256', implode('|', [
            $companyId,
            $name,
            $entityType,
            $ruleKind,
            $triggerEvent,
            $canonicalConditions,
            $canonicalActions,
        ]));
    }

    #[\NoDiscard]
    public static function mintSignedReceipt(string $companyId, string $specHash, int $expiresAtEpoch, string $secret): string
    {
        $nonce = bin2hex(random_bytes(16));
        $payload = $companyId.'|'.$specHash.'|'.$expiresAtEpoch.'|'.$nonce;
        $sig = hash_hmac('sha256', $payload, $secret);

        return 'dry_'.$expiresAtEpoch.'_'.substr($specHash, 0, 12).'_'.$nonce.'_'.$sig;
    }

    #[\NoDiscard]
    public static function verifySignedReceipt(
        string $receiptId,
        string $companyId,
        string $specHash,
        int $nowEpoch,
        string $secret,
    ): bool {
        if ($secret === '') {
            return false;
        }

        $parts = explode('_', $receiptId);
        if (count($parts) !== 5 || $parts[0] !== 'dry' || ! ctype_digit($parts[1])) {
            return false;
        }

        $expiresAt = (int) $parts[1];
        if ((string) $expiresAt !== $parts[1] || $expiresAt < $nowEpoch) {
            return false;
        }

        $specPrefix = $parts[2];
        $nonce = $parts[3];
        $providedSig = $parts[4];
        if (
            $nonce === ''
            || $providedSig === ''
            || strlen($specPrefix) !== 12
            || ! hash_equals(substr($specHash, 0, 12), $specPrefix)
        ) {
            return false;
        }

        $payload = $companyId.'|'.$specHash.'|'.$expiresAt.'|'.$nonce;
        $expectedSig = hash_hmac('sha256', $payload, $secret);

        return hash_equals($expectedSig, $providedSig);
    }
}
