<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Identity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\Identity\Contracts\SigningKeys;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use JsonException;
use RuntimeException;

final readonly class Ed25519TokenCodec implements SignedIdentityTokens
{
    public function __construct(
        private SigningKeys $keys,
        private JcsCanonicalizer $jcs,
        private string $issuer,
    ) {}

    /** Load mounted keys before beginning any SQL transaction. */
    public function prepare(): array
    {
        ['kid' => $kid, 'key' => $seed] = $this->keys->signingKey();
        $pair = null;
        try {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            if ($this->keys->publicKey($kid) !== sodium_crypto_sign_publickey($pair)) {
                throw new RuntimeException('Ed25519 key rotation has no matching verification key.');
            }

            return ['kid' => $kid, 'key' => sodium_crypto_sign_secretkey($pair)];
        } finally {
            sodium_memzero($seed);
            if (is_string($pair)) {
                sodium_memzero($pair);
            }
        }
    }

    public function seal(array $key, string $type, array $claims): string
    {
        $header = ['alg' => 'EdDSA', 'kid' => $key['kid'], 'typ' => $type];
        $claims['jti'] ??= UuidV7::generate();
        $claims = ['iss' => $this->issuer] + $claims;
        $input = $this->encode($header).'.'.$this->encode($claims);
        $secret = $key['key'];
        try {
            $signature = sodium_crypto_sign_detached($input, $secret);
        } finally {
            if (is_string($secret)) {
                sodium_memzero($secret);
            }
        }

        return $input.'.'.sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function open(string $token, string $type): array
    {
        if (strlen($token) > 16384 || preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $token, $parts) !== 1) {
            throw self::invalid();
        }
        try {
            $header = $this->decode($parts[1]);
            if (count($header) !== 3 || ($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== $type
                || !is_string($header['kid'] ?? null) || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $header['kid']) !== 1
            ) {
                throw self::invalid();
            }
            $signature = $this->unbase64($parts[3]);
            if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                throw self::invalid();
            }
            try {
                $key = $this->keys->publicKey($header['kid']);
            } catch (RuntimeException|JsonException) {
                throw IdentityProblems::forCode('identity_proof_unavailable', 503);
            }
            if ($key === null || !sodium_crypto_sign_verify_detached($signature, $parts[1].'.'.$parts[2], $key)) {
                throw self::invalid();
            }
            $claims = $this->decode($parts[2]);
            if (($claims['iss'] ?? null) !== $this->issuer) {
                throw self::invalid();
            }

            return $claims;
        } catch (JsonException|\SodiumException) {
            throw self::invalid();
        }
    }

    private function encode(array $object): string
    {
        return sodium_bin2base64($this->jcs->canonicalize(json_encode($object, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private function decode(string $encoded): array
    {
        $json = $this->unbase64($encoded);
        $canonical = $this->jcs->canonicalize($json, true);
        if (!str_starts_with($canonical, '{') || $canonical !== $json) {
            throw self::invalid();
        }

        return json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
    }

    private function unbase64(string $encoded): string
    {
        $decoded = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if (sodium_bin2base64($decoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) !== $encoded) {
            throw self::invalid();
        }

        return $decoded;
    }

    private static function invalid(): DomainProblem
    {
        return IdentityProblems::forCode('invalid_assertion', 401);
    }
}
