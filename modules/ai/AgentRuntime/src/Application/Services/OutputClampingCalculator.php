<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Deterministic zero-float `max_output_tokens` clamping calculator for Step 3 of the
 * 7-step `ControLLM` financial barrier (`AgentHubMeteredModelTransport`).
 *
 * Uses strictly integer minor-unit arithmetic (`0` `float`, `ADR-N22`/`S02`).
 */
final readonly class OutputClampingCalculator
{
    public const int DEFAULT_SAFETY_MARGIN_TOKENS = 64;

    /**
     * Clamps `max_output_tokens` against model hard cap, context window headroom,
     * available tenant credit minor units, and optional policy ceiling.
     *
     * @return array{
     *   clamped_max_output_tokens: int,
     *   requested_max_output_tokens: int,
     *   was_clamped: bool,
     *   limiting_factor: string,
     *   reserved_input_minor: int,
     *   reserved_output_minor: int,
     *   total_reserved_minor: int
     * }
     */
    #[\NoDiscard]
    public function clamp(
        int $requestedMaxOutputTokens,
        int $modelHardCapTokens,
        int $contextWindowTokens,
        int $estimatedInputTokens,
        int $availableCreditMinor,
        int $outputTokenPriceMinorPer1k,
        int $inputTokenPriceMinorPer1k = 0,
        int $safetyMarginTokens = self::DEFAULT_SAFETY_MARGIN_TOKENS,
        ?int $policyMaxOutputTokens = null,
    ): array {
        if ($requestedMaxOutputTokens < 1 || $modelHardCapTokens < 1 || $contextWindowTokens < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_output_clamping_bounds',
                detail: 'OutputClampingCalculator requires positive requested, model hard cap, and context window token bounds.',
                httpStatusOverride: 422,
            );
        }

        if ($estimatedInputTokens < 0 || $safetyMarginTokens < 0 || $availableCreditMinor < 0
            || $outputTokenPriceMinorPer1k < 0 || $inputTokenPriceMinorPer1k < 0
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_output_clamping_bounds',
                detail: 'OutputClampingCalculator forbids negative token, safety margin, credit, or price bounds.',
                httpStatusOverride: 422,
            );
        }

        if ($policyMaxOutputTokens !== null && $policyMaxOutputTokens < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_output_clamping_bounds',
                detail: 'policyMaxOutputTokens must be >= 1 when specified.',
                httpStatusOverride: 422,
            );
        }

        $windowHeadroom = $contextWindowTokens - $estimatedInputTokens - $safetyMarginTokens;
        if ($windowHeadroom < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.context_window_exhausted',
                detail: sprintf(
                    'Estimated input tokens (%d) + safety margin (%d) exceed model context window (%d).',
                    $estimatedInputTokens,
                    $safetyMarginTokens,
                    $contextWindowTokens,
                ),
                httpStatusOverride: 422,
            );
        }

        $reservedInputMinor = $inputTokenPriceMinorPer1k === 0
            ? 0
            : intdiv(($estimatedInputTokens * $inputTokenPriceMinorPer1k) + 999, 1000);

        $remainingCreditForOutput = $availableCreditMinor - $reservedInputMinor;
        if ($outputTokenPriceMinorPer1k > 0 && $remainingCreditForOutput <= 0) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.insufficient_output_budget',
                detail: 'Remaining tenant AI credit budget cannot cover input reservation plus output tokens.',
                httpStatusOverride: 402,
            );
        }

        $budgetCapTokens = $outputTokenPriceMinorPer1k > 0
            ? intdiv($remainingCreditForOutput * 1000, $outputTokenPriceMinorPer1k)
            : PHP_INT_MAX;

        if ($budgetCapTokens < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.insufficient_output_budget',
                detail: 'Remaining tenant AI credit budget is insufficient for at least 1 output token.',
                httpStatusOverride: 402,
            );
        }

        $effectiveCeiling = $modelHardCapTokens;
        $limitingFactor = 'model_hard_cap';

        if ($windowHeadroom < $effectiveCeiling) {
            $effectiveCeiling = $windowHeadroom;
            $limitingFactor = 'context_window_headroom';
        }

        if ($budgetCapTokens < $effectiveCeiling) {
            $effectiveCeiling = $budgetCapTokens;
            $limitingFactor = 'credit_budget';
        }

        if ($policyMaxOutputTokens !== null && $policyMaxOutputTokens < $effectiveCeiling) {
            $effectiveCeiling = $policyMaxOutputTokens;
            $limitingFactor = 'policy_ceiling';
        }

        $clamped = $requestedMaxOutputTokens <= $effectiveCeiling
            ? $requestedMaxOutputTokens
            : $effectiveCeiling;

        if ($clamped === $requestedMaxOutputTokens) {
            $limitingFactor = 'requested';
        }

        $reservedOutputMinor = $outputTokenPriceMinorPer1k === 0
            ? 0
            : intdiv(($clamped * $outputTokenPriceMinorPer1k) + 999, 1000);

        return [
            'clamped_max_output_tokens' => $clamped,
            'requested_max_output_tokens' => $requestedMaxOutputTokens,
            'was_clamped' => $clamped < $requestedMaxOutputTokens,
            'limiting_factor' => $limitingFactor,
            'reserved_input_minor' => $reservedInputMinor,
            'reserved_output_minor' => $reservedOutputMinor,
            'total_reserved_minor' => $reservedInputMinor + $reservedOutputMinor,
        ];
    }
}
