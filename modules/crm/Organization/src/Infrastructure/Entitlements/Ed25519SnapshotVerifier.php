<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Entitlements;

use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifierInterface;
use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

final class Ed25519SnapshotVerifier implements SignedSnapshotVerifierInterface
{
    private const string DOMAIN = 'flexcrm:entitlement_snapshot:v1:';
    private const array POLICY = ['account_billing_state', 'grace_state', 'org_mode', 'grace_until', 'slots', 'features', 'limits'];

    private ?stdClass $keyring = null;

    public function __construct(
        private readonly JcsCanonicalizer $jcs,
        private readonly FileSecrets $publicKeys,
        private readonly LoggerInterface $log,
    ) {}

    /** Load the shared public keys before opening a SQL transaction. */
    public function preload(string $accountId): void
    {
        try {
            $this->keyring = $this->readKeys();
        } catch (InvalidArgumentException|JsonException|RuntimeException) {
            throw $this->unverifiable($accountId, 'keyring_unavailable');
        }
    }

    private function readKeys(): stdClass
    {
        $document = json_decode(
            $this->jcs->canonicalize($this->publicKeys->read('keys.json'), zeroFloat: true),
            false,
            flags: JSON_THROW_ON_ERROR,
        );
        if (!$document instanceof stdClass || !($document->keys ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('keyring_document');
        }

        return $document;
    }

    public function verifyEnvelope(string $accountId, string $envelope): stdClass
    {
        try {
            $this->assertCanonical($envelope);
            $document = json_decode($envelope, false, flags: JSON_THROW_ON_ERROR);
            $encoded = $document->signature_ed25519 ?? null;
            if (!is_string($encoded) || preg_match('/\A(?:[A-Za-z0-9+\/]{86}==|[A-Za-z0-9_-]{86})\z/', $encoded) !== 1) {
                throw new InvalidArgumentException('signature_encoding');
            }
            $signature = base64_decode(strtr($encoded, '-_', '+/'), true);
            if ($signature === false) {
                throw new InvalidArgumentException('signature_encoding');
            }
            unset($document->signature_ed25519);
            $payload = $this->encode($document);
        } catch (InvalidArgumentException|JsonException $failure) {
            throw $this->unverifiable($accountId, 'malformed_envelope');
        }

        return $this->verify($accountId, $payload, bin2hex($signature));
    }

    public function verify(string $accountId, string $payload, string $signatureHex, ?string $keyId = null): stdClass
    {
        return $this->verifySignature($accountId, $payload, $signatureHex, $keyId, null);
    }

    /** Verify against the keyring prepared for this organization operation. */
    public function verifyPreloaded(string $accountId, string $payload, string $signatureHex, string $keyId): stdClass
    {
        $keys = $this->keyring ?? throw $this->unverifiable($accountId, 'keyring_unavailable');

        return $this->verifySignature($accountId, $payload, $signatureHex, $keyId, $keys);
    }

    private function verifySignature(string $accountId, string $payload, string $signatureHex, ?string $keyId, ?stdClass $keys): stdClass
    {
        try {
            $this->assertCanonical($payload);
            $claims = json_decode($payload, false, flags: JSON_THROW_ON_ERROR);
            if (!$claims instanceof stdClass || count(get_object_vars($claims)) !== 16
                || ($claims->account_id ?? null) !== $accountId || preg_match(WireContext::UUID_V7, $accountId) !== 1
                || ($claims->schema_version ?? null) !== 1 || ($claims->signing_alg ?? null) !== 'Ed25519'
                || !is_int($claims->policy_epoch ?? null) || $claims->policy_epoch < 1
                || !is_string($id = $claims->key_id ?? null)
                || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{3,127}\z/', $id) !== 1
                || ($keyId !== null && $id !== $keyId)
                || preg_match('/\A[0-9a-f]{128}\z/', $signatureHex) !== 1) {
                throw new InvalidArgumentException('snapshot_metadata');
            }
            $ring = $keys ?? $this->readKeys();
            $key = $ring->keys->{$id} ?? null;
            $encoded = $key->public_key ?? null;
            $publicKey = is_string($encoded) ? base64_decode($encoded, true) : false;
            if (!in_array($key->status ?? null, ['active', 'verify_only'], true) || $publicKey === false
                || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !sodium_crypto_sign_verify_detached(hex2bin($signatureHex), self::DOMAIN.$payload, $publicKey)) {
                throw new InvalidArgumentException('signature_or_key');
            }
            $this->verifyPolicy($claims);

            return $claims;
        } catch (InvalidArgumentException|JsonException|RuntimeException $failure) {
            throw $this->unverifiable($accountId, $failure instanceof InvalidArgumentException ? $failure->getMessage() : 'malformed_snapshot');
        }
    }

    public function unverifiable(string $accountId, string $reason): WireError
    {
        $this->log->critical('Entitlement verification failed', ['priority' => 'P1', 'account_id' => $accountId, 'reason' => $reason]);

        return new WireError('entitlement_unverifiable', 403, 'The entitlement snapshot could not be verified.');
    }

    public function encode(stdClass $document): string
    {
        return $this->jcs->canonicalize(json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true);
    }

    private function assertCanonical(string $json): void
    {
        if (strlen($json) > 1_048_576 || $this->jcs->canonicalize($json, zeroFloat: true) !== $json) {
            throw new InvalidArgumentException('noncanonical_json');
        }
    }

    private function verifyPolicy(stdClass $claims): void
    {
        $issued = $this->timestamp($claims->issued_at ?? null);
        if ($this->timestamp($claims->expires_at ?? null) !== $issued + 300
            || $this->timestamp($claims->read_stale_until ?? null) !== $issued + 900
            || !($claims->features ?? null) instanceof stdClass || !($claims->limits ?? null) instanceof stdClass
            || !($claims->slots ?? null) instanceof stdClass || !isset($claims->slots->{'base:plan'})
            || !in_array($claims->account_billing_state ?? null, ['active', 'trial', 'grace_over_quota', 'read_only_suspended', 'archived_export_only'], true)
            || !in_array($claims->grace_state ?? null, ['none', 'grace_over_quota', 'restricted'], true)
            || !in_array($claims->org_mode ?? null, ['single', 'holding'], true)) {
            throw new InvalidArgumentException('snapshot_policy');
        }
        $fields = array_intersect_key(get_object_vars($claims), array_flip(self::POLICY));
        if (count($fields) !== count(self::POLICY)
            || JcsDigest::ofCanonical($this->encode((object) $fields))->value !== ($claims->policy_digest ?? null)) {
            throw new InvalidArgumentException('policy_digest');
        }
        if ($claims->grace_until !== null) {
            $this->timestamp($claims->grace_until);
        }
        foreach ($claims->features as $key => $allowed) {
            if (!$this->policyKey($key) || !is_bool($allowed)) {
                throw new InvalidArgumentException('feature_rule');
            }
        }
        foreach ($claims->limits as $key => $limit) {
            if (!$this->policyKey($key) || ($limit !== null && (!is_string($limit)
                || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1))) {
                throw new InvalidArgumentException('limit_rule');
            }
        }
        foreach ($claims->slots as $name => $slot) {
            $version = $slot->plan_version ?? null;
            if (!$slot instanceof stdClass || strlen($name) > 64 || preg_match('/\A(?:base|app|addon):[a-z][a-z0-9_]+\z/', $name) !== 1
                || !is_string($version) || strlen($version) < 2 || strlen($version) > 120
                || preg_match('/\A[a-z][a-z0-9_.-]*(?:@[A-Za-z0-9_.-]+)?\z/', $version) !== 1
                || !in_array($slot->state ?? null, ['active', 'grace', 'suspended', 'revoked'], true)
                || array_diff_key(get_object_vars($slot), array_flip(['state', 'plan_version', 'effective_from', 'effective_until'])) !== []) {
                throw new InvalidArgumentException('slot_rule');
            }
            if (property_exists($slot, 'effective_from')) {
                $this->timestamp($slot->effective_from);
            }
            if (isset($slot->effective_until)) {
                $this->timestamp($slot->effective_until);
            }
        }
    }

    private function policyKey(string $key): bool
    {
        return strlen($key) <= 120 && preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]+)+\z/', $key) === 1;
    }

    private function timestamp(mixed $value): int
    {
        $date = is_string($value) && !str_contains($value, "\0") ? DateTimeImmutable::createFromFormat(DATE_ATOM, str_replace('Z', '+00:00', $value)) : false;
        if ($date === false || $date->format(DATE_ATOM) !== str_replace('Z', '+00:00', $value)) {
            throw new InvalidArgumentException('snapshot_time');
        }

        return $date->getTimestamp();
    }
}
