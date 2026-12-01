<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use Illuminate\Contracts\Redis\Factory;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

final readonly class CollaborationTariffPolicy
{
    public function __construct(private Factory $redis, private JcsCanonicalizer $jcs, private FileSecrets $keys) {}

    /** @return array{epoch: int, allowed: bool}|null */
    public function current(string $account): ?array
    {
        if (!PermissionScope::isUuid($account)) {
            return null;
        }
        $feature = CollaborationTariffRestriction::FEATURE;
        try {
            $values = $this->redis->connection('central')->mget([
                'ent:epoch:v1:'.$account, 'ent:kill:v1:'.$account.':'.$feature, 'ent:snap:v1:'.$account,
            ]);
            if (!is_array($values) || count($values) !== 3) {
                return null;
            }
            [$epoch, $blocked, $envelope] = $values;
            if (!is_string($epoch) || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1 || (int) $epoch > FourVector::MAX_COUNTER) {
                return null;
            }
            if ($blocked === '1') {
                return ['epoch' => (int) $epoch, 'allowed' => false];
            }
            if (($blocked !== null && $blocked !== false) || !is_string($envelope)) {
                return null;
            }
            $claims = $this->verify($envelope, $account, (int) $epoch);
            if ($claims !== null) {
                return ['epoch' => (int) $epoch, 'allowed' => ($claims->features->{$feature} ?? false) === true];
            }
        } catch (InvalidArgumentException|JsonException|RuntimeException|\RedisException|\ValueError) {
            return null;
        }

        return null;
    }

    private function verify(string $envelope, string $account, int $epoch): ?stdClass
    {
        if (strlen($envelope) > 1_048_576 || $this->jcs->canonicalize($envelope, zeroFloat: true) !== $envelope) {
            return null;
        }
        $claims = json_decode($envelope, false, flags: JSON_THROW_ON_ERROR);
        if (!$claims instanceof stdClass || ($claims->schema_version ?? null) !== 1 || ($claims->signing_alg ?? null) !== 'Ed25519'
            || ($claims->account_id ?? null) !== $account || ($claims->policy_epoch ?? null) !== $epoch
            || !is_string($keyId = $claims->key_id ?? null) || !is_string($encoded = $claims->signature_ed25519 ?? null)
            || !($claims->features ?? null) instanceof stdClass
            || !is_string($issuedAt = $claims->issued_at ?? null) || !is_string($expiresAt = $claims->expires_at ?? null)) {
            return null;
        }
        $issued = DateTimeImmutable::createFromFormat(DATE_ATOM, $issuedAt);
        $expires = DateTimeImmutable::createFromFormat(DATE_ATOM, $expiresAt);
        $now = time();
        if ($issued === false || $expires === false || $issued->getTimestamp() > $now
            || $expires->getTimestamp() <= $now || $expires->getTimestamp() !== $issued->getTimestamp() + 300) {
            return null;
        }
        $ring = json_decode($this->jcs->canonicalize($this->keys->read('keys.json'), zeroFloat: true), false, flags: JSON_THROW_ON_ERROR);
        $key = $ring->keys->{$keyId} ?? null;
        $public = is_string($key->public_key ?? null) ? base64_decode($key->public_key, true) : false;
        $signature = base64_decode($encoded, true);
        if (!in_array($key->status ?? null, ['active', 'verify_only'], true) || $public === false
            || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        unset($claims->signature_ed25519);
        $payload = $this->jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);

        return sodium_crypto_sign_verify_detached($signature, 'flexcrm:entitlement_snapshot:v1:'.$payload, $public) ? $claims : null;
    }
}
