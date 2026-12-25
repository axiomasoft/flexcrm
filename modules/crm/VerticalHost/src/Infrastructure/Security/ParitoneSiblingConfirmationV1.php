<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Security;

use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;
use SensitiveParameter;

/**
 * Paritone v1 (`axioma.sibling-auth.v1`) Message 3 confirmation token codec & verifier.
 *
 * Strictly mirrors:
 * - `packages/paritone/spec/v1/sibling-auth.v1.json`
 * - `axioma_integrations::sibling::launch` (`erp-sdk@4f8a044b08d4`)
 * - `aifina_bridges::sibling::launch` & `aifina_api::middleware::authentication::wire`
 *
 * Kept separate from `Ed25519SiblingTokenIssuer` (Message 1 `launch_token` 60s and
 * Message 2 RFC 8707/8693 OBO `access_token` 900s) so existing SSO callers remain unchanged.
 */
final readonly class ParitoneSiblingConfirmationV1
{
    public const string SPEC_ID = 'axioma.sibling-auth.v1';
    public const string CANONICAL_HEADER = 'X-Axioma-Sibling-Token';
    public const string TRANSITION_ALIAS_HEADER = 'X-Sibling-Token';
    public const string ALG = 'EdDSA';
    public const string CRV = 'Ed25519';
    public const string TYP = 'axioma.sibling+jwt';
    public const int MAX_TOKEN_TTL_SEC = 45;
    public const int CLOCK_SKEW_SEC = 5;
    public const int JTI_RETENTION_SEC = 60;
    public const int JTI_RETENTION_MS = 60_000;
    public const string DEFAULT_ISSUER = 'urn:axioma:sibling';
    public const string DEFAULT_AUDIENCE = 'urn:axioma:aifina';
    public const string CURRENT_POLICY_EPOCH_HEADER = 'X-Axioma-Current-Policy-Epoch';

    /** @var list<string> */
    public const array REQUIRED_HEADER_FIELDS = ['alg', 'crv', 'kid', 'typ'];

    /** @var list<string> */
    public const array ACTOR_KINDS = ['human', 'ai', 'service'];

    private const array FORBIDDEN_PASSTHROUGH_CLAIM_KEYS = [
        'crm_session_token',
        'session_token',
        'session_id',
        'refresh_token',
        'cookie',
        'authorization',
    ];

    private const string UUID_V7_REGEX = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Extracts `X-Axioma-Sibling-Token` or transitional alias `X-Sibling-Token`.
     * Fails closed with `401 axioma.auth.unauthenticated` if both headers appear with differing values.
     *
     * @param array<string, string|list<string>> $headers
     */
    #[\NoDiscard]
    public static function extractTokenHeader(array $headers): ?string
    {
        $resolved = null;
        $targets = [
            strtolower(self::CANONICAL_HEADER),
            strtolower(self::TRANSITION_ALIAS_HEADER),
        ];

        foreach ($headers as $name => $rawValue) {
            if (! in_array(strtolower($name), $targets, true)) {
                continue;
            }
            $values = is_array($rawValue) ? $rawValue : [$rawValue];
            foreach ($values as $value) {
                if (! mb_check_encoding($value, 'UTF-8')) {
                    throw self::unauthenticated(sprintf('invalid UTF-8 in %s', $name));
                }
                if ($resolved === null) {
                    $resolved = $value;
                } elseif (! hash_equals($resolved, $value)) {
                    throw self::unauthenticated(
                        'conflicting X-Axioma-Sibling-Token and X-Sibling-Token headers',
                    );
                }
            }
        }

        return $resolved;
    }

    /**
     * Signs a compact Ed25519 JWS confirmation token with RFC 8785 JCS canonicalization.
     *
     * @param array<string, mixed> $claims
     */
    #[\NoDiscard]
    public function sign(
        #[SensitiveParameter]
        string $ed25519SecretKey,
        string $kid,
        array $claims,
    ): string {
        if (trim($kid) === '') {
            throw self::unauthenticated('missing signing kid');
        }
        $this->assertZeroSessionTokenPassthrough($claims);

        if (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $kp = sodium_crypto_sign_seed_keypair($ed25519SecretKey);
            $secretKey = sodium_crypto_sign_secretkey($kp);
        } elseif (strlen($ed25519SecretKey) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            $secretKey = $ed25519SecretKey;
        } else {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.invalid_ed25519_key',
                detail: 'ParitoneSiblingConfirmationV1 requires a 32-byte seed or 64-byte secret key.',
            );
        }

        $header = [
            'alg' => self::ALG,
            'crv' => self::CRV,
            'kid' => $kid,
            'typ' => self::TYP,
        ];

        $canonicalHeader = $this->canonicalizer->canonicalizeValue($header, true);
        $canonicalPayload = $this->canonicalizer->canonicalizeValue($claims, true);
        $signingInput = self::base64UrlEncode($canonicalHeader).'.'.self::base64UrlEncode($canonicalPayload);
        $sig = sodium_crypto_sign_detached($signingInput, $secretKey);

        return $signingInput.'.'.self::base64UrlEncode($sig);
    }

    /**
     * Verifies a compact Paritone v1 Ed25519 JWS token against pinned keys, policy, and clock window.
     *
     * @param array<string, string> $verifyingKeysByKid Map of `kid => raw 32-byte Ed25519 public key`.
     * @param list<string> $allowedIssuers
     * @return array{
     *   header: array{alg: string, crv: string, kid: string, typ: string},
     *   claims: array<string, mixed>,
     *   identity_kind: 'local'|'external',
     *   sibling_policy_epoch: int,
     *   exact_policy_epoch: ?int,
     *   min_policy_epoch: ?int,
     *   actor_kind: string
     * }
     */
    #[\NoDiscard]
    public function verify(
        string $token,
        array $verifyingKeysByKid,
        int $nowUnix,
        array $allowedIssuers = [self::DEFAULT_ISSUER],
        string $expectedAudience = self::DEFAULT_AUDIENCE,
    ): array {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw self::unauthenticated('malformed sibling JWS segments');
        }
        [$b64Header, $b64Payload, $b64Sig] = $segments;

        $rawHeader = self::base64UrlDecode($b64Header);
        $rawPayload = self::base64UrlDecode($b64Payload);
        $sig = self::base64UrlDecode($b64Sig);

        if ($rawHeader === null || $rawPayload === null || $sig === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw self::unauthenticated('invalid sibling JWS base64url encoding or signature length');
        }

        try {
            $canonicalHeader = $this->canonicalizer->canonicalize($rawHeader, true);
            /** @var mixed $header */
            $header = json_decode($canonicalHeader, true, 16, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw self::unauthenticated('invalid sibling JWS header JSON');
        }

        if (! is_array($header) || array_is_list($header)) {
            throw self::unauthenticated('sibling JWS header must be a JSON object');
        }

        $headerKeys = array_map(strval(...), array_keys($header));
        sort($headerKeys);
        $expectedHeaderKeys = self::REQUIRED_HEADER_FIELDS;
        sort($expectedHeaderKeys);
        if ($headerKeys !== $expectedHeaderKeys) {
            throw self::unauthenticated('unsupported sibling header fields');
        }

        $alg = $header['alg'] ?? null;
        $crv = $header['crv'] ?? null;
        $kid = $header['kid'] ?? null;
        $typ = $header['typ'] ?? null;
        if (
            $alg !== self::ALG
            || $crv !== self::CRV
            || $typ !== self::TYP
            || ! is_string($kid)
            || $kid === ''
        ) {
            throw self::unauthenticated('unsupported sibling header');
        }

        $publicKey = $verifyingKeysByKid[$kid] ?? null;
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw self::unauthenticated('unknown sibling key');
        }

        $signingInput = $b64Header.'.'.$b64Payload;
        if (! sodium_crypto_sign_verify_detached($sig, $signingInput, $publicKey)) {
            throw self::unauthenticated('invalid sibling signature');
        }

        try {
            $canonicalPayload = $this->canonicalizer->canonicalize($rawPayload, true);
            /** @var mixed $claims */
            $claims = json_decode($canonicalPayload, true, 32, JSON_THROW_ON_ERROR);
        } catch (DuplicateJsonKeyException|JsonException) {
            throw self::unauthenticated('invalid sibling payload JSON');
        }

        if (! is_array($claims) || array_is_list($claims)) {
            throw self::unauthenticated('sibling payload must be a JSON object');
        }

        $this->assertZeroSessionTokenPassthrough($claims);

        $hasCanonicalSiblingEpoch = array_key_exists('sibling_policy_epoch', $claims);
        $hasLegacySiblingEpoch = array_key_exists('crm_policy_epoch', $claims);
        if ($hasCanonicalSiblingEpoch === $hasLegacySiblingEpoch) {
            throw self::unauthenticated('sibling_policy_epoch missing or duplicated with crm_policy_epoch');
        }
        $siblingEpochRaw = $hasCanonicalSiblingEpoch ? $claims['sibling_policy_epoch'] : $claims['crm_policy_epoch'];
        if (! is_int($siblingEpochRaw) || $siblingEpochRaw < 0) {
            throw self::unauthenticated('invalid sibling_policy_epoch');
        }

        $hasCanonicalExact = array_key_exists('aifina_policy_epoch', $claims);
        $hasLegacyExact = array_key_exists('target_policy_epoch', $claims);
        if ($hasCanonicalExact && $hasLegacyExact) {
            throw self::unauthenticated('duplicate exact policy epoch');
        }
        $hasExact = $hasCanonicalExact || $hasLegacyExact;
        $exactEpoch = null;
        if ($hasExact) {
            $exactRaw = $hasCanonicalExact ? $claims['aifina_policy_epoch'] : $claims['target_policy_epoch'];
            if (! is_int($exactRaw) || $exactRaw < 0) {
                throw self::unauthenticated('invalid epoch conditions');
            }
            $exactEpoch = $exactRaw;
        }

        $hasCanonicalMin = array_key_exists('aifina_epoch_min', $claims);
        $hasLegacyMin = array_key_exists('target_epoch_min', $claims);
        if ($hasCanonicalMin && $hasLegacyMin) {
            throw self::unauthenticated('duplicate epoch minimum');
        }
        $hasMin = $hasCanonicalMin || $hasLegacyMin;
        $minEpoch = null;
        if ($hasMin) {
            $minRaw = $hasCanonicalMin ? $claims['aifina_epoch_min'] : $claims['target_epoch_min'];
            if (! is_int($minRaw) || $minRaw < 0) {
                throw self::unauthenticated('invalid epoch minimum');
            }
            $minEpoch = $minRaw;
        }

        if ($hasExact && $hasMin) {
            throw self::unauthenticated('invalid epoch conditions');
        }

        $iss = $claims['iss'] ?? null;
        $aud = $claims['aud'] ?? null;
        $jti = $claims['jti'] ?? null;
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $accountId = $claims['account_id'] ?? null;
        $companyId = $claims['company_id'] ?? null;
        $subjectId = $claims['subject_id'] ?? null;
        $activeRoleId = $claims['active_role_id'] ?? null;
        $actorKind = $claims['actor_kind'] ?? null;

        if (
            ! is_string($iss)
            || ! is_string($aud)
            || ! is_string($jti)
            || ! is_int($iat)
            || ! is_int($exp)
            || ! is_string($accountId)
            || ! is_string($companyId)
            || ! is_string($subjectId)
            || ! is_string($activeRoleId)
            || ! is_string($actorKind)
        ) {
            throw self::unauthenticated('missing or invalid required sibling claims');
        }

        $ttl = $exp - $iat;
        if (
            ! in_array($iss, $allowedIssuers, true)
            || $aud !== $expectedAudience
            || trim($jti) === ''
            || $ttl < 1
            || $ttl > self::MAX_TOKEN_TTL_SEC
            || $nowUnix < ($iat - self::CLOCK_SKEW_SEC)
            || $nowUnix > ($exp + self::CLOCK_SKEW_SEC)
        ) {
            throw self::unauthenticated('invalid sibling audience, issuer, JTI or validity window');
        }

        if (trim($activeRoleId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.permission_denied',
                detail: 'no unique active sibling authority',
                context: ['wire_code' => 'axioma.auth.permission_denied'],
                httpStatusOverride: 403,
            );
        }

        if (! in_array($actorKind, self::ACTOR_KINDS, true)) {
            throw self::unauthenticated('unknown actor kind');
        }

        if (str_starts_with($accountId, 'ten_')) {
            if (! $hasExact) {
                throw self::unauthenticated('local launch requires exact epoch');
            }
            if (! str_starts_with($companyId, 'org_') || ! str_starts_with($subjectId, 'usr_')) {
                throw self::unauthenticated('invalid local prefixed identifier');
            }
            $identityKind = 'local';
        } else {
            foreach ([$accountId, $companyId, $subjectId] as $id) {
                if (preg_match(self::UUID_V7_REGEX, $id) !== 1) {
                    throw self::unauthenticated('expected canonical UUIDv7');
                }
            }
            if ($canonicalPayload !== $rawPayload) {
                throw self::unauthenticated('noncanonical sibling payload');
            }
            $identityKind = 'external';
        }

        /** @var array<string, mixed> $claims */
        return [
            'header' => [
                'alg' => $alg,
                'crv' => $crv,
                'kid' => $kid,
                'typ' => $typ,
            ],
            'claims' => $claims,
            'identity_kind' => $identityKind,
            'sibling_policy_epoch' => $siblingEpochRaw,
            'exact_policy_epoch' => $exactEpoch,
            'min_policy_epoch' => $minEpoch,
            'actor_kind' => $actorKind,
        ];
    }

    /**
     * Checks signed exact or minimum policy epoch precondition against current local policy epoch.
     *
     * @param array{exact_policy_epoch: ?int, min_policy_epoch: ?int} $verified
     */
    public static function checkPolicyEpoch(array $verified, int $currentPolicyEpoch): void
    {
        $exact = $verified['exact_policy_epoch'];
        $min = $verified['min_policy_epoch'];
        if (($exact !== null && $exact !== $currentPolicyEpoch) || ($min !== null && $min > $currentPolicyEpoch)) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'sibling launch requires another local policy epoch',
                context: [
                    'wire_code' => 'axioma.auth.policy_epoch_stale',
                    'current_epoch' => $currentPolicyEpoch,
                    'header' => self::CURRENT_POLICY_EPOCH_HEADER,
                ],
                httpStatusOverride: 409,
            );
        }
    }

    /**
     * Atomically consumes a single-use `jti` across ALL HTTP methods/operations for 60 seconds.
     *
     * @param array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore
     */
    public static function consumeJtiSingleUse(
        array &$replayStore,
        string $jti,
        int $nowMs,
        string $method,
        string $targetPath,
        int $retentionMs = self::JTI_RETENTION_MS,
    ): void {
        foreach ($replayStore as $seenJti => $entry) {
            if ($entry['expires_at_ms'] <= $nowMs) {
                unset($replayStore[$seenJti]);
            }
        }

        if (isset($replayStore[$jti])) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_token_replayed',
                detail: 'sibling JTI already consumed',
                context: [
                    'wire_code' => 'axioma.auth.sibling_token_replayed',
                    'jti' => $jti,
                    'first_method' => $replayStore[$jti]['method'],
                    'first_target' => $replayStore[$jti]['target'],
                    'replay_method' => $method,
                    'replay_target' => $targetPath,
                ],
                httpStatusOverride: 401,
            );
        }

        $replayStore[$jti] = [
            'expires_at_ms' => $nowMs + $retentionMs,
            'method' => strtoupper($method),
            'target' => $targetPath,
        ];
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
                    detail: sprintf(
                        'Forbidden CRM session credential field "%s" in sibling confirmation token (Zero Token Passthrough).',
                        (string) $key,
                    ),
                    httpStatusOverride: 403,
                );
            }
            if (is_array($value)) {
                $this->assertZeroSessionTokenPassthrough($value);
            }
        }
    }

    private static function unauthenticated(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: 'auth.unauthenticated',
            detail: $detail,
            context: ['wire_code' => 'axioma.auth.unauthenticated'],
            httpStatusOverride: 401,
        );
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder === 0 ? $encoded : $encoded.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
