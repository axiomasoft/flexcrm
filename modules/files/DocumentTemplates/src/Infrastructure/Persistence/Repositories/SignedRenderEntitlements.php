<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use Illuminate\Contracts\Redis\Factory;
use stdClass;
use Throwable;

final readonly class SignedRenderEntitlements implements RenderEntitlements
{
    private const string FEATURE = 'vaulter.doc_templates_pdf';
    private const string STORAGE = 'storage.active_bytes';

    public function __construct(
        private Factory $redis,
        private JcsCanonicalizer $jcs,
        private ConnectionHygiene $hygiene,
        private FileSecrets $keys,
    ) {}

    public function storageLimit(string $account, int $minimumEpoch = 1): ?string
    {
        $this->hygiene->assertIdle();
        try {
            $values = $this->redis->connection('central')->mget([
                'ent:epoch:v1:'.$account,
                'ent:kill:v1:'.$account.':'.self::FEATURE,
                'ent:kill:v1:'.$account.':'.self::STORAGE,
                'ent:snap:v1:'.$account,
            ]);
            $claims = $this->verify($values, $account, $minimumEpoch);
        } catch (Throwable) {
            throw DocumentTemplatesProblems::fromCode('entitlement_snapshot_unavailable', 503);
        }
        // Every actor is subject to the feature decision, including account administrators.
        if (($values[1] ?? null) === '1') {
            throw DocumentTemplatesProblems::fromCode('tariff_feature_disabled', 403);
        }
        if ($claims === null) {
            throw DocumentTemplatesProblems::fromCode('entitlement_snapshot_unavailable', 503);
        }
        if (($claims->features->{self::FEATURE} ?? false) !== true) {
            throw DocumentTemplatesProblems::fromCode('tariff_feature_disabled', 403);
        }
        if (($values[2] ?? null) === '1') {
            throw DocumentTemplatesProblems::fromCode('quota_storage_exceeded', 402);
        }
        $limits = $claims->limits ?? null;
        if (!$limits instanceof stdClass || !property_exists($limits, self::STORAGE)) {
            throw DocumentTemplatesProblems::fromCode('storage_quota_unavailable', 503);
        }
        $limit = $limits->{self::STORAGE};
        if ($limit !== null && (!is_string($limit) || preg_match('/\A[0-9]+\z/', $limit) !== 1)) {
            throw DocumentTemplatesProblems::fromCode('storage_quota_unavailable', 503);
        }

        return $limit;
    }

    private function verify(mixed $values, string $account, int $minimumEpoch): ?stdClass
    {
        if (!is_array($values) || count($values) !== 4) {
            return null;
        }
        [$epoch, $featureKill, $storageKill, $body] = $values;
        if (!is_string($epoch) || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1
            || (int) $epoch < $minimumEpoch || (int) $epoch > 9_007_199_254_740_991
            || !in_array($featureKill, [false, null, '1'], true) || !in_array($storageKill, [false, null, '1'], true)
            || !is_string($body) || strlen($body) > 1_048_576 || $this->jcs->canonicalize($body, zeroFloat: true) !== $body) {
            return null;
        }
        $claims = json_decode($body, flags: JSON_THROW_ON_ERROR);
        if (!$claims instanceof stdClass || ($claims->schema_version ?? null) !== 1 || ($claims->signing_alg ?? null) !== 'Ed25519'
            || ($claims->account_id ?? null) !== $account || ($claims->policy_epoch ?? null) !== (int) $epoch
            || !is_string($claims->key_id ?? null) || !is_string($claims->signature_ed25519 ?? null)
            || !$this->isCurrent($claims)) {
            return null;
        }
        $ring = json_decode($this->jcs->canonicalize($this->keys->read('keys.json'), zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        $key = $ring->keys->{$claims->key_id} ?? null;
        $public = is_string($key->public_key ?? null) ? base64_decode($key->public_key, true) : false;
        $signature = base64_decode($claims->signature_ed25519, true);
        if (!in_array($key->status ?? null, ['active', 'verify_only'], true)
            || $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        unset($claims->signature_ed25519);
        $payload = $this->jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);

        return sodium_crypto_sign_verify_detached($signature, 'flexcrm:entitlement_snapshot:v1:'.$payload, $public) ? $claims : null;
    }

    private function isCurrent(stdClass $claims): bool
    {
        $issued = is_string($claims->issued_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $claims->issued_at) : false;
        $expires = is_string($claims->expires_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $claims->expires_at) : false;
        $now = time();

        return $issued !== false && $expires !== false && $issued->getTimestamp() <= $now
            && $expires->getTimestamp() > $now && $expires->getTimestamp() === $issued->getTimestamp() + 300;
    }
}
