<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Domain;

use ControLLM\Catalog\Ed25519SnapshotVerifier;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Exceptions\InvalidRateCardSignatureException;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;

final readonly class SignedRateCard
{
    public function __construct(private Ed25519SnapshotVerifier $verifier, private JcsCanonicalizer $jcs) {}

    public function verify(string $payload, string $keyId, string $signature, string $publicKey): RateCardSnapshot
    {
        if ($this->jcs->canonicalize($payload, zeroFloat: true) !== $payload || !preg_match('/\A[a-f0-9]{128}\z/', $signature)) {
            throw new InvalidRateCardSignatureException('Invalid signed rate card encoding.');
        }
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $entries = [];
        foreach ($data['entries'] ?? [] as $entry) {
            $entries[] = new RateCardEntry(
                provider: $entry['provider'], model: $entry['model'], providerCurrency: $entry['provider_currency'],
                textInputMicrosPerMillion: $entry['text_input_micros_per_million'],
                textOutputMicrosPerMillion: $entry['text_output_micros_per_million'],
                cachedInputMicrosPerMillion: $entry['cached_input_micros_per_million'],
                reasoningMicrosPerMillion: $entry['reasoning_micros_per_million'],
                cacheWriteMicrosPerMillion: $entry['cache_write_micros_per_million'],
                audioInputMicrosPerMinute: $entry['audio_input_micros_per_minute'],
                audioOutputMicrosPerMinute: $entry['audio_output_micros_per_minute'],
                imageInputMicrosPerUnit: $entry['image_input_micros_per_unit'],
                imageOutputMicrosPerUnit: $entry['image_output_micros_per_unit'],
                documentPageMicrosPerUnit: $entry['document_page_micros_per_unit'],
                embeddingMicrosPerMillion: $entry['embedding_micros_per_million'],
                perRequestSurchargeMicros: $entry['per_request_surcharge_micros'],
            );
        }
        $snapshot = new RateCardSnapshot(
            $data['card_id'], $data['issuer'], $keyId, new DateTimeImmutable($data['valid_from']),
            new DateTimeImmutable($data['valid_until']), $entries, signature: base64_encode(hex2bin($signature)),
        );
        $rebuilt = $this->jcs->canonicalize(json_encode($snapshot->unsignedPayload(), JSON_THROW_ON_ERROR), zeroFloat: true);
        if ($entries === [] || $rebuilt !== $payload || !$this->verifier->verify($snapshot, $publicKey)) {
            throw new InvalidRateCardSignatureException('The Ed25519 rate card could not be verified.');
        }

        return $snapshot;
    }
}
