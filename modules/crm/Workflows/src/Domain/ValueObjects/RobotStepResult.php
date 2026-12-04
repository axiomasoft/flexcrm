<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\ValueObjects;

use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;

/**
 * Immutable result returned by every `RobotHandler::execute()`.
 */
final readonly class RobotStepResult
{
    /**
     * @param array<string, mixed> $output
     */
    public function __construct(
        public StepOutcomeState $state,
        public array $output = [],
        public ?string $waitTokenId = null,
        public ?int $maxWaitDurationSeconds = null,
        public ?string $errorCode = null,
        public ?string $errorDetail = null,
        public int $creditsConsumed = 0,
    ) {}

    /**
     * @param array<string, mixed> $output
     */
    #[\NoDiscard]
    public static function succeeded(array $output = [], int $creditsConsumed = 0): self
    {
        return new self(
            state: StepOutcomeState::Succeeded,
            output: $output,
            creditsConsumed: $creditsConsumed,
        );
    }

    /**
     * @param array<string, mixed> $output
     */
    #[\NoDiscard]
    public static function waitingHitl(string $hitlTokenId, int $maxWaitDurationSeconds = 300, array $output = []): self
    {
        return new self(
            state: StepOutcomeState::WaitingHitl,
            output: $output,
            waitTokenId: $hitlTokenId,
            maxWaitDurationSeconds: $maxWaitDurationSeconds,
        );
    }

    /**
     * @param array<string, mixed> $output
     */
    #[\NoDiscard]
    public static function waitingCallback(string $callbackTokenId, int $maxWaitDurationSeconds = 3600, array $output = []): self
    {
        return new self(
            state: StepOutcomeState::WaitingCallback,
            output: $output,
            waitTokenId: $callbackTokenId,
            maxWaitDurationSeconds: $maxWaitDurationSeconds,
        );
    }

    #[\NoDiscard]
    public static function skippedBudgetExceeded(string $detail = 'AI credit budget exceeded.'): self
    {
        return new self(
            state: StepOutcomeState::SkippedBudgetExceeded,
            errorCode: 'automation.ai_budget_exceeded',
            errorDetail: $detail,
        );
    }

    #[\NoDiscard]
    public static function failed(string $errorCode, string $errorDetail): self
    {
        return new self(
            state: StepOutcomeState::Failed,
            errorCode: $errorCode,
            errorDetail: $errorDetail,
        );
    }
}
