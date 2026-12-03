<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Services;

use Brick\Math\BigInteger;
use ControLLM\Contracts\Data\DualValuation;
use ControLLM\Contracts\Data\ModelCapabilities;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\OutputClampingCalculator;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use Illuminate\Config\Repository;
use InvalidArgumentException;
use stdClass;

final readonly class QuoteCredits
{
    public function __construct(
        private RateCards $cards, private OutputClampingCalculator $clamping, private Repository $config, private MeteringLedger $ledger,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function build(array $input, stdClass $route): array
    {
        $provider = $this->modelName($input['provider'] ?? null);
        $model = $this->modelName($input['model'] ?? null);
        $prompt = ProviderReceipt::counter($input['prompt_tokens'] ?? null);
        $output = ProviderReceipt::counter($input['max_output_tokens'] ?? null);
        $audioInput = ProviderReceipt::counter($input['max_audio_input_ms'] ?? 0);
        $audioOutput = ProviderReceipt::counter($input['max_audio_output_ms'] ?? 0);
        $reasoning = isset($input['max_reasoning_tokens']) ? ProviderReceipt::counter($input['max_reasoning_tokens']) : null;
        $max = $this->creditAmount($input['max_credits_per_run'] ?? null);
        if ($route->monthly_credit_cap !== null) {
            $usage = $this->ledger->monthlyUsage($route->id);
            $remaining = BigInteger::of($route->monthly_credit_cap)->minus($usage['committed'])->minus($usage['held']);
            if (!$remaining->isPositive()) {
                throw AiMeteringProblems::exhausted();
            }
            $max = (string) BigInteger::min($max, $remaining);
        }
        $conversion = $this->creditAmount($this->config->get('controllm.credits_per_usd'));
        if ($conversion === '0') {
            throw AiMeteringProblems::unavailable();
        }

        $raw = $this->config->array('controllm.model_limits')[$provider.':'.$model] ?? null;
        if (!is_array($raw)) {
            throw new UnprovableUpperBoundException('Model limits are unavailable.');
        }
        $supportsReasoning = ($raw['supports_reasoning'] ?? null) === true;
        $spec = new ModelSpec($provider, $model, new ModelCapabilities(
            maxContextTokens: ProviderReceipt::counter($raw['max_context_tokens'] ?? null),
            maxOutputTokens: ProviderReceipt::counter($raw['hard_max_output_tokens'] ?? null),
            supportsMaxOutputTokens: ($raw['supports_max_output_tokens'] ?? true) === true,
            supportsReasoning: $supportsReasoning,
            maxReasoningTokens: ProviderReceipt::counter($raw['max_reasoning_tokens'] ?? 0),
            jointOutputAndReasoningCap: ($raw['joint_output_and_reasoning_cap'] ?? null) === true,
            supportsAudio: ($raw['supports_audio'] ?? null) === true,
        ));
        if (!array_key_exists('max_reasoning_tokens', $input) && !$supportsReasoning) {
            $reasoning = 0;
        }
        $card = $this->cards->active($provider, $model);
        $plan = $this->clamping->clamp($card['snapshot'], $spec, $prompt, $output, $reasoning, $audioInput, $audioOutput, $max, $conversion);

        return [
            'wire' => [
                'clamped_max_output_tokens' => $plan['output'],
                'clamped_max_reasoning_tokens' => $plan['reasoning'],
                'reserved_credits_minor' => $plan['credits'],
                'rate_card_id' => $card['id'], 'provider' => $provider, 'model' => $model,
                'credits_per_usd' => $conversion, 'max_audio_input_ms' => $audioInput, 'max_audio_output_ms' => $audioOutput,
            ],
            'rate_card_digest' => $card['snapshot']->snapshotSha256,
            'valid_until' => $card['snapshot']->validUntil->format('Y-m-d\TH:i:s.uP'),
            'prompt_tokens' => $prompt,
            'route_id' => $route->id,
            'pool_id' => $route->tariffler_pool_id,
            'monthly_credit_cap' => $route->monthly_credit_cap,
        ];
    }

    /** @param array<string, mixed> $plan */
    public function value(array $plan, ProviderReceipt $receipt): DualValuation
    {
        $quote = $plan['wire'];
        $card = $this->cards->pinned($quote['rate_card_id'], $quote['provider'], $quote['model'], $plan['rate_card_digest']);

        return $this->clamping->value($card, $quote['provider'], $quote['model'], $receipt->prompt, $receipt->completion,
            $receipt->reasoning, $receipt->audioInput, $receipt->audioOutput, $quote['credits_per_usd']);
    }

    private function creditAmount(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,27}|10000000000000000000000000000)\z/', $value)) {
            throw new InvalidArgumentException('Credits must be an exact nonnegative decimal string.');
        }

        return $value;
    }

    private function modelName(mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 128 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid provider or model name.');
        }

        return $value;
    }
}
