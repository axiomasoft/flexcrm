<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final readonly class SignedSheetEntitlements implements SheetEntitlementReader
{
    public function __construct(
        private Factory $redis,
        private JcsCanonicalizer $jcs,
        private FileSecrets $secrets,
    ) {}

    public function allows(string $account): bool
    {
        return $this->current($account)['allowed'] ?? false;
    }

    /** @return array{epoch: int, allowed: bool}|null */
    public function current(string $account): ?array
    {
        if (!Str::isUuid($account)) {
            return null;
        }
        try {
            $feature = TariffEntitlementRestriction::FEATURE;
            $values = $this->redis->connection('central')->mget([
                'ent:epoch:v1:'.$account, 'ent:kill:v1:'.$account.':'.$feature, 'ent:snap:v1:'.$account,
            ]);
            if (!is_array($values)) {
                return null;
            }
            $values = array_values($values);
            if (count($values) !== 3) {
                return null;
            }
            [$epoch, $kill, $body] = $values;
            if (!is_string($epoch) || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1 || (int) $epoch > 9_007_199_254_740_991) {
                return null;
            }
            if ($kill === '1') {
                return ['epoch' => (int) $epoch, 'allowed' => false];
            }
            if (($kill !== null && $kill !== false) || !is_string($body) || strlen($body) > 1_048_576
                || $body !== $this->jcs->canonicalize($body, zeroFloat: true)) {
                return null;
            }
            $claims = json_decode($body, flags: JSON_THROW_ON_ERROR);
            if (!$claims instanceof stdClass || ($claims->schema_version ?? null) !== 1 || ($claims->signing_alg ?? null) !== 'Ed25519'
                || ($claims->account_id ?? null) !== $account || ($claims->policy_epoch ?? null) !== (int) $epoch
                || !is_string($claims->key_id ?? null) || !is_string($claims->signature_ed25519 ?? null)
                || !($claims->features ?? null) instanceof stdClass || !$this->isCurrent($claims)
                || !$this->verify($claims)) {
                return null;
            }

            return ['epoch' => (int) $epoch, 'allowed' => ($claims->features->{$feature} ?? false) === true];
        } catch (Throwable) {
            return null;
        }
    }

    private function isCurrent(stdClass $claims): bool
    {
        $issued = is_string($claims->issued_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $claims->issued_at) : false;
        $expires = is_string($claims->expires_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $claims->expires_at) : false;
        $now = time();

        return $issued !== false && $expires !== false && $issued->getTimestamp() <= $now
            && $expires->getTimestamp() > $now && $expires->getTimestamp() === $issued->getTimestamp() + 300;
    }

    private function verify(stdClass $claims): bool
    {
        $ring = json_decode($this->jcs->canonicalize($this->secrets->read('keys.json'), zeroFloat: true), flags: JSON_THROW_ON_ERROR);
        $key = $ring->keys->{$claims->key_id} ?? null;
        $public = is_string($key->public_key ?? null) ? base64_decode($key->public_key, true) : false;
        $signature = base64_decode($claims->signature_ed25519, true);
        if (!in_array($key->status ?? null, ['active', 'verify_only'], true)
            || $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        unset($claims->signature_ed25519);
        $payload = $this->jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);

        return sodium_crypto_sign_verify_detached($signature, 'flexcrm:entitlement_snapshot:v1:'.$payload, $public);
    }
}
