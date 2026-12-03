<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use ControLLM\Contracts\Data\RateCardSnapshot;
use DateTimeImmutable;
use FlexCrm\Modules\AiMetering\Application\Ports\RateCards;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\SignedRateCard;
use Illuminate\Config\Repository;
use Illuminate\Database\Query\Builder;
use stdClass;

final readonly class PostgresRateCards implements RateCards
{
    public function __construct(private MeteringDatabase $database, private SignedRateCard $signatures, private Repository $config) {}

    public function active(string $provider, string $model): array
    {
        $row = $this->cards($provider, $model)
            ->whereRaw('valid_period @> pg_catalog.statement_timestamp()')->first();
        if ($row === null) {
            throw AiMeteringProblems::unavailable();
        }

        return ['id' => $row->id, 'snapshot' => $this->verify($row, $provider, $model)];
    }

    public function pinned(string $id, string $provider, string $model, string $digest): RateCardSnapshot
    {
        $row = $this->cards($provider, $model)->where('id', $id)->first();
        if ($row === null) {
            throw AiMeteringProblems::unavailable();
        }
        $snapshot = $this->verify($row, $provider, $model);
        if (!hash_equals($digest, $snapshot->snapshotSha256)) {
            throw AiMeteringProblems::unavailable();
        }

        return $snapshot;
    }

    private function cards(string $provider, string $model): Builder
    {
        return $this->database->connection()->table('ai_metering.cllm_rate_cards')->useWritePdo()
            ->where('provider_model_key', $provider.':'.$model)
            ->select('*')->selectRaw('lower(valid_period)::text AS valid_from, upper(valid_period)::text AS valid_until');
    }

    private function verify(stdClass $row, string $provider, string $model): RateCardSnapshot
    {
        $key = $this->config->array('controllm.rate_card_keys')[$row->signing_key_id] ?? null;
        if (!is_string($key)) {
            throw AiMeteringProblems::unavailable();
        }
        $card = $this->signatures->verify($row->payload_jcs, $row->signing_key_id, $row->ed25519_sig, $key);
        $entry = $card->entryFor($provider, $model);
        if ($entry === null || $entry->provider !== $provider || $entry->model !== $model || $entry->providerCurrency !== 'USD'
            || $card->validFrom != new DateTimeImmutable($row->valid_from) || $card->validUntil != new DateTimeImmutable($row->valid_until)
            || (string) $entry->textInputMicrosPerMillion !== (string) $row->input_micros_per_1m
            || (string) $entry->textOutputMicrosPerMillion !== (string) $row->output_micros_per_1m
            || (string) $entry->reasoningMicrosPerMillion !== (string) $row->reasoning_micros_per_1m) {
            throw AiMeteringProblems::unavailable();
        }

        return $card;
    }
}
