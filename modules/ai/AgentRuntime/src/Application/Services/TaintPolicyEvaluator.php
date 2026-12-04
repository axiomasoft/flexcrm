<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TaintLevel;

/**
 * Confused-Deputy Taint Gate policy evaluator (`ADR-N32`, `03 §4.1`).
 *
 * Whenever `run_taint_level ∉ {TRUSTED_SYSTEM, TRUSTED_ACTOR, INTERNAL_STRUCTURED}`,
 * autonomous execution (`mutate_auto`) is hardware-blocked for all 6 sensitive egress/escalation
 * categories and forcibly routed into `ConfirmationGate` with `taintEscalated = true`
 * requiring explicit human taint acknowledgement (`explicit_taint_ack = true`).
 */
final readonly class TaintPolicyEvaluator
{
    /** @var list<string> */
    public const array SENSITIVE_TAINT_CATEGORIES = [
        'external_egress',
        'send_external_message',
        'bulk_export',
        'permission_grant',
        'share_public',
        'url_preview_fetch',
    ];

    /** @var list<string> */
    public const array ALLOWED_RISK_MODES = [
        'read',
        'mutate_auto',
        'mutate_hitl',
    ];

    public function isSensitiveCategory(string $taintCategory): bool
    {
        return in_array($taintCategory, self::SENSITIVE_TAINT_CATEGORIES, true);
    }

    /**
     * Maps an ingress/context source kind to its minimum lattice taint level (fail-closed to `UNTRUSTED_EXTERNAL`).
     */
    #[\NoDiscard]
    public function resolveSourceTaint(string $sourceKind): TaintLevel
    {
        return match (strtolower(trim($sourceKind))) {
            'system_prompt', 'system_policy', 'policy' => TaintLevel::TrustedSystem,
            'direct_actor_prompt', 'actor_prompt', 'actor_input' => TaintLevel::TrustedActor,
            'internal_structured', 'catalog_enum', 'quarantined_extraction' => TaintLevel::InternalStructured,
            'crm_deal', 'crm_task', 'deal_description', 'task_description',
            'knowkit_chunk', 'vaulter_document', 'messenger_message',
            'internal_text', 'internal_note' => TaintLevel::UntrustedInternalText,
            'external_email', 'email', 'external_webhook', 'webhook',
            'omnichannel', 'web_form', 'external_lead', 'external_text' => TaintLevel::UntrustedExternal,
            default => TaintLevel::UntrustedExternal,
        };
    }

    /**
     * Evaluates whether a tool call under `$runTaintLevel` must be blocked from `mutate_auto`
     * and escalated to `ConfirmationGate` (`taintEscalated = true`).
     *
     * @return array{
     *   run_taint_level: string,
     *   risk_mode: string,
     *   taint_category: string,
     *   taint_escalated: bool,
     *   auto_execution_blocked: bool,
     *   requires_confirmation_gate: bool,
     *   requires_explicit_taint_ack: bool,
     *   effective_risk_mode: string,
     *   reason_code: ?string
     * }
     */
    #[\NoDiscard]
    public function evaluate(
        TaintLevel $runTaintLevel,
        string $riskMode,
        string $taintCategory,
    ): array {
        if (! in_array($riskMode, self::ALLOWED_RISK_MODES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_tool_risk_mode',
                detail: sprintf('Unsupported MCP tool risk_mode "%s".', $riskMode),
                httpStatusOverride: 422,
            );
        }

        $isSensitive = $this->isSensitiveCategory($taintCategory);
        $taintEscalated = $runTaintLevel->isUntrusted()
            && $isSensitive
            && ($riskMode !== 'read' || $taintCategory === 'url_preview_fetch');

        $autoExecutionBlocked = $taintEscalated && $riskMode === 'mutate_auto';
        $requiresConfirmationGate = $riskMode === 'mutate_hitl' || $taintEscalated;
        $effectiveRiskMode = $requiresConfirmationGate ? 'mutate_hitl' : $riskMode;

        return [
            'run_taint_level' => $runTaintLevel->value,
            'risk_mode' => $riskMode,
            'taint_category' => $taintCategory,
            'taint_escalated' => $taintEscalated,
            'auto_execution_blocked' => $autoExecutionBlocked,
            'requires_confirmation_gate' => $requiresConfirmationGate,
            'requires_explicit_taint_ack' => $taintEscalated,
            'effective_risk_mode' => $effectiveRiskMode,
            'reason_code' => $taintEscalated ? 'ai.confused_deputy_taint_escalated' : null,
        ];
    }

    /**
     * Convenience wrapper accepting canonical taint string (for cross-module Closure wiring).
     *
     * @return array{
     *   run_taint_level: string,
     *   risk_mode: string,
     *   taint_category: string,
     *   taint_escalated: bool,
     *   auto_execution_blocked: bool,
     *   requires_confirmation_gate: bool,
     *   requires_explicit_taint_ack: bool,
     *   effective_risk_mode: string,
     *   reason_code: ?string
     * }
     */
    #[\NoDiscard]
    public function evaluateCanonical(
        string $runTaintLevel,
        string $riskMode,
        string $taintCategory,
    ): array {
        return $this->evaluate(
            TaintLevel::fromCanonical($runTaintLevel),
            $riskMode,
            $taintCategory,
        );
    }
}
