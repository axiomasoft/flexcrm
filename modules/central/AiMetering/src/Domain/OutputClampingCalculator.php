<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Closure;
use ControLLM\Contracts\Data\CreditPolicy;
use ControLLM\Contracts\Data\DualValuation;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\NormalizedUsage;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\UpperBoundRequest;
use ControLLM\Contracts\Data\ValuationAmount;
use ControLLM\Contracts\Enums\ConversionMode;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator as ModelClamping;
use ControLLM\Tariffler\AiCreditsMeterDefinition;

final readonly class OutputClampingCalculator
{
    public function __construct(private ModelClamping $model, private DualValuationCalculator $valuation) {}

    /** @return array{output: int, reasoning: int, credits: string} */
    public function clamp(
        RateCardSnapshot $card, ModelSpec $model, int $prompt, int $output, ?int $reasoning,
        int $audioInput, int $audioOutput, string $maxCredits, string $creditsPerUsd,
    ): array {
        $caps = $model->capabilities;
        if ($reasoning === null || !$caps->supportsMaxOutputTokens
            || ($caps->supportsReasoning && !$caps->jointOutputAndReasoningCap && $caps->maxReasoningTokens === 0)
            || ($audioInput + $audioOutput > 0 && !$caps->supportsAudio)
            || $prompt >= $caps->maxContextTokens || $caps->maxOutputTokens < 1 || $output < 1) {
            throw new UnprovableUpperBoundException('The model cannot prove the requested generation bounds.');
        }
        $hardMax = min($caps->maxOutputTokens, $caps->maxContextTokens - $prompt);
        $plan = $this->model->clamp(new UpperBoundRequest(
            $model->provider, $model->model, $prompt, requestedMaxOutputTokens: $output,
            requestedMaxReasoningTokens: min($reasoning, $hardMax - 1), requestedCombinedCap: $hardMax,
        ), $model);
        $credits = fn (int $visible, int $hidden): string => $this->value(
            $card, $model->provider, $model->model, $prompt, $visible, $hidden,
            $audioInput, $audioOutput, $creditsPerUsd, estimated: true,
        )->amount->creditsMinor;
        if (BigInteger::of($credits(1, 0))->isGreaterThan($maxCredits)) {
            throw AiMeteringProblems::exhausted();
        }

        $reasoning = $this->affordable(0, $plan->effectiveMaxReasoningTokens, $maxCredits, fn (int $n): string => $credits(1, $n));
        $visible = $this->affordable(1, min($output, $hardMax - $reasoning), $maxCredits, fn (int $n): string => $credits($n, $reasoning));

        return ['output' => $visible, 'reasoning' => $reasoning, 'credits' => $credits($visible, $reasoning)];
    }

    public function value(
        RateCardSnapshot $card, string $provider, string $model, int $prompt, int $output,
        int $reasoning, int $audioInput, int $audioOutput, string $creditsPerUsd, bool $estimated = false,
    ): DualValuation {
        $usage = new NormalizedUsage(
            provider: $provider, model: $model, textInputTokens: $prompt, textOutputTokens: $output,
            reasoningTokens: $reasoning, audioInputMs: $this->valuation->ceilMs($audioInput, 60) * 1000,
            audioOutputMs: $this->valuation->ceilMs($audioOutput, 60) * 1000, usageConfirmed: !$estimated,
        );
        $policy = new CreditPolicy(
            'flexcrm.ai-credits',
            1,
            ConversionMode::FixedCreditsPerUsd,
            creditScale: AiCreditsMeterDefinition::SCALE,
            creditsPerUsdNumerator: $creditsPerUsd,
        );

        $entry = $card->entryFor($usage->provider, $usage->model);
        if ($entry === null) {
            throw new UnprovableUpperBoundException(sprintf(
                'Rate card "%s" has no entry for "%s:%s".',
                $card->cardId,
                $usage->provider,
                $usage->model,
            ));
        }

        $million = BigInteger::of(1_000_000);
        $minuteMs = BigInteger::of(60_000);

        $totalMicros = BigRational::zero()
            ->plus(BigRational::of($usage->textInputTokens)->multipliedBy($entry->textInputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->textOutputTokens)->multipliedBy($entry->textOutputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->cachedInputTokens)->multipliedBy($entry->cachedInputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->reasoningTokens)->multipliedBy($entry->reasoningMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->cacheWriteTokens)->multipliedBy($entry->cacheWriteMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->audioInputMs)->multipliedBy($entry->audioInputMicrosPerMinute)->dividedBy($minuteMs))
            ->plus(BigRational::of($usage->audioOutputMs)->multipliedBy($entry->audioOutputMicrosPerMinute)->dividedBy($minuteMs))
            ->plus(BigRational::of($usage->imageInputUnits)->multipliedBy($entry->imageInputMicrosPerUnit))
            ->plus(BigRational::of($usage->imageOutputUnits)->multipliedBy($entry->imageOutputMicrosPerUnit))
            ->plus(BigRational::of($usage->documentPages)->multipliedBy($entry->documentPageMicrosPerUnit))
            ->plus(BigRational::of($usage->embeddingTokens)->multipliedBy($entry->embeddingMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->requestCount)->multipliedBy($entry->perRequestSurchargeMicros));

        $ceil = static fn (BigRational $rational): BigInteger => $rational->getNumerator()->dividedBy(
            $rational->getDenominator(),
            RoundingMode::Ceiling,
        );

        $totalMicrosInt = (string) $ceil($totalMicros);
        $scaleFactor = BigInteger::ten()->power($policy->creditScale);
        $creditsRational = $totalMicros
            ->multipliedBy($policy->creditsPerUsdNumerator)
            ->multipliedBy($scaleFactor)
            ->dividedBy($policy->creditsPerUsdDenominator);

        return new DualValuation(
            amount: new ValuationAmount((string) $ceil($creditsRational), $policy->creditScale),
            providerCostMicros: $totalMicrosInt,
            usdCostMicros: $totalMicrosInt,
            estimated: $estimated,
        );
    }

    /** @param Closure(int): string $price */
    private function affordable(int $low, int $high, string $cap, Closure $price): int
    {
        while ($low < $high) {
            $mid = $low + intdiv($high - $low + 1, 2);
            if (BigInteger::of($price($mid))->isGreaterThan($cap)) {
                $high = $mid - 1;
            } else {
                $low = $mid;
            }
        }

        return $low;
    }
}
