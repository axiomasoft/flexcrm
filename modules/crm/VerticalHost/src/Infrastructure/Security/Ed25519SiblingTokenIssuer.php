<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Security;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingTokenIssuer;
use JsonException;
use SensitiveParameter;

/**
 * Ed25519 (`EdDSA`) signer and verifier for single-use 60s `launch_token` and 900s RFC 8707 / RFC 8693
 * OBO `access_token` (`S02` RFC 8785 JCS canonicalization, `Zero Token Passthrough`).
 */
final readonly class Ed25519SiblingTokenIssuer implements SiblingTokenIssuer
{
    public const string ISSUER = 'https://identity.flex1.ru';
    public const string TYP_LAUNCH = 'flexcrm.sibling.launch+jwt';
    public const string TYP_OBO_ACCESS = 'at+jwt';

    private const array FORBIDDEN_PASSTHROUGH_CLAIM_KEYS = [
        'crm_session_token',
        'session_token',
        'session_id',
        'refresh_token',
        'cookie',
        'authorization',
    ];

    private string $secretKey;
    private string $publicKey;

    public function __construct(
        #[SensitiveParameter]
        string $ed25519SecretKey,
        private string $kid = 'ed25519:sibling-v1',
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {
        if (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $keypair = sodium_crypto_sign_seed_keypair($ed25519SecretKey);
            $this->secretKey = sodium_crypto_sign_secretkey($keypair);
            $this->publicKey = sodium_crypto_sign_publickey($keypair);
        } elseif (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $this->secretKey = $ed25519SecretKey;
            $this->publicKey = sodium_crypto_sign_publickey_from_secretkey($ed25519SecretKey);
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Configuration,
                errorCode: 'vertical_host.invalid_ed25519_key',
                detail: 'Ed25519SiblingTokenIssuer requires a 32-byte seed or 64-byte secret key.',
            );
        }
    }

    #[\NoDiscard]
    public static function generateForTesting(string $kid = 'ed25519:test-sibling-v1'): self
    {
        $kp = sodium_crypto_sign_keypair();

        return new self(sodium_crypto_sign_secretkey($kp), $kid);
    }

    #[\NoDiscard]
    public function keyId(): string
    {
        return $this->kid;
    }

    #[\NoDiscard]
    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey);
    }

    #[\NoDiscard]
    public function issueLaunchToken(array $claims): string
    {
        $this->assertZeroSessionTokenPassthrough($claims);

        return $this->signToken(self::TYP_LAUNCH, $claims);
    }

    #[\NoDiscard]
    public function verifyLaunchToken(string $token, string $expectedAudience, int $nowUnix): array
    {
        return $this->verifyToken($token, self::TYP_LAUNCH, $expectedAudience, $nowUnix);
    }

    #[\NoDiscard]
    public function issueOboAccessToken(array $claims): string
    {
        $this->assertZeroSessionTokenPassthrough($claims);

        return $this->signToken(self::TYP_OBO_ACCESS, $claims);
    }

    #[\NoDiscard]
    public function verifyOboAccessToken(string $token, string $expectedAudience, int $nowUnix): array
    {
        return $this->verifyToken($token, self::TYP_OBO_ACCESS, $expectedAudience, $nowUnix);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function signToken(string $typ, array $claims): string
    {
        $header = [
            'alg' => 'EdDSA',
            'kid' => $this->kid,
            'typ' => $typ,
        ];

        $canonicalHeader = $this->canonicalizer->canonicalizeValue($header, true);
        $canonicalPayload = $this->canonicalizer->canonicalizeValue($claims, true);

        $signingInput = $this->base64UrlEncode($canonicalHeader).'.'.$this->base64UrlEncode($canonicalPayload);
        $signature = sodium_crypto_sign_detached($signingInput, $this->secretKey);

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyToken(string $token, string $expectedTyp, string $expectedAudience, int $nowUnix): array
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw $this->unauthorized('auth.sibling_token_malformed', 'Malformed sibling Ed25519 JWT.');
        }

        [$b64Header, $b64Payload, $b64Sig] = $segments;
        $rawHeader = $this->base64UrlDecode($b64Header);
        $rawPayload = $this->base64UrlDecode($b64Payload);
        $signature = $this->base64UrlDecode($b64Sig);

        if ($rawHeader === null || $rawPayload === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw $this->unauthorized('auth.sibling_token_malformed', 'Invalid base64url encoding or Ed25519 signature length.');
        }

        $signingInput = $b64Header.'.'.$b64Payload;
        if (! sodium_crypto_sign_verify_detached($signature, $signingInput, $this->publicKey)) {
            throw $this->unauthorized('auth.sibling_token_bad_signature', 'Ed25519 signature verification failed.');
        }

        try {
            $canonicalHeader = $this->canonicalizer->canonicalize($rawHeader, true);
            $canonicalPayload = $this->canonicalizer->canonicalize($rawPayload, true);
            /** @var mixed $header */
            $header = json_decode($canonicalHeader, true, 32, JSON_THROW_ON_ERROR);
            /** @var mixed $claims */
            $claims = json_decode($canonicalPayload, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw $this->unauthorized('auth.sibling_token_malformed', 'Sibling JWT JSON failed strict RFC 8785 lexical validation.');
        }

        if (! is_array($header) || ! is_array($claims)) {
            throw $this->unauthorized('auth.sibling_token_malformed', 'Sibling JWT header and payload must be JSON objects.');
        }

        if (($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== $expectedTyp) {
            throw $this->unauthorized('auth.sibling_token_wrong_type', 'Unexpected sibling token algorithm or typ header.');
        }

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw $this->unauthorized('auth.sibling_token_wrong_issuer', 'Unexpected sibling token issuer.');
        }

        if (($claims['aud'] ?? null) !== $expectedAudience) {
            throw $this->unauthorized('auth.sibling_token_audience_mismatch', 'RFC 8707 audience mismatch on sibling token.');
        }

        $exp = $claims['exp'] ?? null;
        $iat = $claims['iat'] ?? null;
        if (! is_int($exp) || ! is_int($iat) || $nowUnix >= $exp) {
            throw $this->unauthorized('auth.sibling_token_expired', 'Sibling token has expired.');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /**
     * Enforces Zero Token Passthrough recursively across all nested claim maps.
     *
     * @param array<array-key, mixed> $node
     */
    private function assertZeroSessionTokenPassthrough(array $node): void
    {
        foreach ($node as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (in_array($normalizedKey, self::FORBIDDEN_PASSTHROUGH_CLAIM_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'auth.session_token_passthrough_forbidden',
                    detail: sprintf('Forbidden CRM session credential field "%s" in sibling token claims (Zero Token Passthrough).', (string) $key),
                    httpStatusOverride: 403,
                );
            }
            if (is_array($value)) {
                $this->assertZeroSessionTokenPassthrough($value);
            }
        }
    }

    private function unauthorized(string $code, string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 401,
        );
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder === 0 ? $encoded : $encoded.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
