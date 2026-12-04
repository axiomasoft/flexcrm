<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Queries;

use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListRateCardsInput
{
    public function __construct(
        public ?string $providerFilter = null,
    ) {}
}

final readonly class AiModelRateCardItem
{
    public function __construct(
        public string $modelId,
        public string $provider,
        public int $inputCreditsPer1kTokensMinor,
        public int $outputCreditsPer1kTokensMinor,
        public int $cachedInputCreditsPer1kTokensMinor,
        public string $effectiveVersion,
    ) {}
}

final readonly class ListRateCardsOutput
{
    /**
     * @param list<AiModelRateCardItem> $rateCards
     */
    public function __construct(
        public array $rateCards,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'ai_metering.rate_cards.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List active ControLLM model rate cards and integer minor-unit credit pricing per 1k tokens.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/ai-metering/rate-cards')]
#[RequiresPermission('ai_metering.usage.read')]
final readonly class ListRateCardsQuery
{
    /**
     * @param list<AiModelRateCardItem> $rateCards
     */
    public function __construct(
        private array $rateCards = [],
    ) {}

    #[\NoDiscard]
    public function execute(ListRateCardsInput $in, OperationContext $ctx): ListRateCardsOutput
    {
        $source = $this->rateCards !== [] ? $this->rateCards : self::defaultRateCards();
        $filtered = [];

        foreach ($source as $card) {
            if ($in->providerFilter !== null && $in->providerFilter !== '' && $card->provider !== $in->providerFilter) {
                continue;
            }
            $filtered[] = $card;
        }

        return new ListRateCardsOutput(
            rateCards: $filtered,
            totalCount: count($filtered),
        );
    }

    /**
     * @return list<AiModelRateCardItem>
     */
    private static function defaultRateCards(): array
    {
        return [
            new AiModelRateCardItem(
                modelId: 'gemini-3-flash',
                provider: 'google',
                inputCreditsPer1kTokensMinor: 15,
                outputCreditsPer1kTokensMinor: 60,
                cachedInputCreditsPer1kTokensMinor: 4,
                effectiveVersion: 'v2-2026-12',
            ),
            new AiModelRateCardItem(
                modelId: 'gemini-3-pro',
                provider: 'google',
                inputCreditsPer1kTokensMinor: 125,
                outputCreditsPer1kTokensMinor: 500,
                cachedInputCreditsPer1kTokensMinor: 31,
                effectiveVersion: 'v2-2026-12',
            ),
            new AiModelRateCardItem(
                modelId: 'gigachat-pro-ru',
                provider: 'sber',
                inputCreditsPer1kTokensMinor: 80,
                outputCreditsPer1kTokensMinor: 240,
                cachedInputCreditsPer1kTokensMinor: 20,
                effectiveVersion: 'v2-2026-12',
            ),
        ];
    }
}
