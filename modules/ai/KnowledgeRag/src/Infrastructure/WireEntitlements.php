<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\{WireOperation, WireOutcome};
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Infrastructure\Wire\McpWireClient;
use RuntimeException;
use stdClass;

final readonly class WireEntitlements
{
    public function __construct(private McpWireClient $wire, private JcsCanonicalizer $jcs) {}

    /** @return list<string> */
    public function features(McpCallContext $context): array
    {
        $identity = $context->principal->identity;
        $result = $this->wire->call($context, 'central',
            new WireOperation('cp.entitlements.get_signed_snapshot', 'GET', "/internal/v1/entitlements/{$identity->accountId}/snapshot",
                mutation: false, accountLevel: true), new stdClass());
        $snapshot = $result->data;
        if ($result->outcome !== WireOutcome::Applied || !$snapshot instanceof stdClass
            || ($snapshot->account_id ?? null) !== $identity->accountId
            || !($snapshot->features ?? null) instanceof stdClass
            || !is_string($snapshot->expires_at ?? null) || new DateTimeImmutable($snapshot->expires_at) <= new DateTimeImmutable()
            || ($snapshot->signing_alg ?? null) !== 'Ed25519' || ($snapshot->schema_version ?? null) !== 1
            || !is_string($snapshot->key_id ?? null) || !is_string($snapshot->signature_ed25519 ?? null)) {
            throw new RuntimeException('Catalog entitlement proof is unavailable.');
        }
        $encodedKey = config('knowkit.catalog_signing_keys', [])[$snapshot->key_id] ?? null;
        $key = is_string($encodedKey) ? base64_decode(strtr($encodedKey, '-_', '+/'), true) : false;
        $signature = base64_decode(strtr($snapshot->signature_ed25519, '-_', '+/'), true);
        $unsigned = clone $snapshot;
        unset($unsigned->signature_ed25519);
        $canonical = $this->jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), zeroFloat: true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, 'flexcrm:entitlement_snapshot:v1:'.$canonical, $key)) {
            throw new RuntimeException('Catalog entitlement signature is invalid.');
        }

        return array_keys(array_filter(get_object_vars($snapshot->features), static fn ($flag): bool => $flag === true));
    }
}
