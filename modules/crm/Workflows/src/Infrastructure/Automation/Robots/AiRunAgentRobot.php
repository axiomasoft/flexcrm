<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\AiCreditBudgetGuard;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * AI robot `ai.run_agent` enforcing:
 * 1. 152-FZ PII tokenization (`PrivacyGateway`) or `pii_mode = 'ru_attested_only'`
 * 2. Two-phase `ControLLM` credit reservation (`AiCreditBudgetGuard` -> `skipped_budget_exceeded`)
 * 3. Tool side-effect isolation (auto-mode forbids `openWorldHint: true` and `destructiveHint: true`,
 *    restricts writes to `allowed_write_fields`, or transitions to `waiting_hitl` via `ConfirmationGate`
 *    with manager/admin fallback when the target user is dismissed).
 */
final readonly class AiRunAgentRobot extends AbstractCoreRobot
{
    /**
     * @param (Closure(string): string)|null $privacyTokenizer
     * @param (Closure(array<string, mixed>, OperationContext): array<string, mixed>)|null $agentRunner
     * @param (Closure(string, string): string)|null $hitlTicketIssuer
     */
    public function __construct(
        private ?AiCreditBudgetGuard $budgetGuard = null,
        private ?Closure $privacyTokenizer = null,
        private ?Closure $agentRunner = null,
        private ?Closure $hitlTicketIssuer = null,
    ) {}

    public function code(): string
    {
        return 'ai.run_agent';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $autoMode = (bool) ($actionConfig['auto_mode'] ?? true);
        $piiMode = (string) ($actionConfig['pii_mode'] ?? 'tokenized_cloud');
        $prompt = (string) ($actionConfig['prompt'] ?? '');

        // 1. 152-FZ: tokenize PII before cloud LLM or enforce ru_attested_only
        if ($piiMode !== 'ru_attested_only') {
            if ($this->privacyTokenizer !== null) {
                $prompt = ($this->privacyTokenizer)($prompt);
            } else {
                // Built-in deterministic PII masking fallback for email/phone when no external tokenizer is bound
                $prompt = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[[PII_EMAIL_1]]', $prompt);
                $prompt = (string) preg_replace('/\+?[0-9][0-9\-\s()]{7,18}[0-9]/', '[[PII_PHONE_1]]', $prompt);
            }
        }

        // 2. Two-phase AI credit reservation (ControLLM)
        $requestedCredits = max(1, (int) ($actionConfig['estimated_credits'] ?? 1));
        $reservationId = null;
        if ($this->budgetGuard !== null) {
            $res = $this->budgetGuard->reserve(
                accountId: $run->accountId,
                companyId: $run->companyId,
                runId: $run->id,
                requestedCredits: $requestedCredits,
                maxPerRun: $rule->maxAiCreditsPerRun,
                dailyCap: $rule->dailyAiCreditCap,
            );
            if (! $res['reserved']) {
                return RobotStepResult::skippedBudgetExceeded($res['reason'] ?? 'AI credit budget exceeded.');
            }
            $reservationId = $res['reservation_id'];
        }

        // 3. Tool isolation in auto-mode: forbid openWorldHint=true & destructiveHint=true
        $requestedTools = is_array($actionConfig['tools'] ?? null) ? $actionConfig['tools'] : [];
        foreach ($requestedTools as $tool) {
            if (! is_array($tool)) {
                continue;
            }
            $openWorld = (bool) ($tool['openWorldHint'] ?? false);
            $destructive = (bool) ($tool['destructiveHint'] ?? false);

            if ($autoMode && ($openWorld || $destructive)) {
                if ((bool) ($actionConfig['escalate_to_hitl'] ?? false)) {
                    $assignee = $this->resolveHitlAssignee($actionConfig, $ctx->actorUserId->value);
                    $hitlTokenId = $this->hitlTicketIssuer !== null
                        ? ($this->hitlTicketIssuer)($run->id, $assignee)
                        : UuidV7::generate();

                    if ($reservationId !== null && $this->budgetGuard !== null) {
                        $this->budgetGuard->release($reservationId);
                    }

                    return RobotStepResult::waitingHitl(
                        hitlTokenId: $hitlTokenId,
                        maxWaitDurationSeconds: 300,
                        output: [
                            'reason' => 'hitl_required_for_risky_tool',
                            'tool_name' => (string) ($tool['name'] ?? 'unknown'),
                            'assigned_to' => $assignee,
                            'sanitized_prompt' => $prompt,
                        ],
                    );
                }

                if ($reservationId !== null && $this->budgetGuard !== null) {
                    $this->budgetGuard->release($reservationId);
                }

                return RobotStepResult::failed(
                    'automation.ai_forbidden_tool',
                    sprintf(
                        'Tool "%s" with openWorldHint/destructiveHint is forbidden in auto-mode without ConfirmationGate.',
                        (string) ($tool['name'] ?? 'unknown'),
                    ),
                );
            }
        }

        // 4. Enforce allowed_write_fields
        $allowedWriteFields = is_array($actionConfig['allowed_write_fields'] ?? null)
            ? array_map('strval', $actionConfig['allowed_write_fields'])
            : [];
        $proposedWrites = is_array($actionConfig['write_fields'] ?? null) ? $actionConfig['write_fields'] : [];
        foreach (array_keys($proposedWrites) as $fieldName) {
            if (! in_array((string) $fieldName, $allowedWriteFields, true)) {
                if ($reservationId !== null && $this->budgetGuard !== null) {
                    $this->budgetGuard->release($reservationId);
                }

                return RobotStepResult::failed(
                    'automation.ai_write_field_forbidden',
                    sprintf('AI agent is not permitted to write field "%s".', (string) $fieldName),
                );
            }
        }

        $agentOutput = $this->agentRunner !== null
            ? ($this->agentRunner)([
                'prompt' => $prompt,
                'pii_mode' => $piiMode,
                'entity_ref' => $run->entityRef,
                'write_fields' => $proposedWrites,
            ], $ctx)
            : ['sanitized_prompt' => $prompt, 'pii_mode' => $piiMode, 'written_fields' => array_keys($proposedWrites)];

        $consumed = (int) ($agentOutput['credits_consumed'] ?? $requestedCredits);
        if ($reservationId !== null && $this->budgetGuard !== null) {
            $this->budgetGuard->settle($reservationId, $consumed);
        }

        return RobotStepResult::succeeded($agentOutput, $consumed);
    }

    /**
     * @param array<string, mixed> $actionConfig
     */
    private function resolveHitlAssignee(array $actionConfig, string $fallbackActorId): string
    {
        $isDismissed = (bool) ($actionConfig['assignee_dismissed'] ?? false);
        if ($isDismissed) {
            return (string) ($actionConfig['fallback_manager_user_id'] ?? $actionConfig['fallback_admin_user_id'] ?? $fallbackActorId);
        }

        return (string) ($actionConfig['approver_user_id'] ?? $fallbackActorId);
    }
}
