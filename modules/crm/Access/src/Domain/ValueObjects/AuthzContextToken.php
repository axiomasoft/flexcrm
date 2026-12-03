<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;
use Throwable;

/**
 * Compact signed authorization context snapshot (`~950 B`) stored in Redis Cluster slot `{authz:<accountId>}` (`ADR-N16`, `S02`, `S11`).
 *
 * Wire format: `base64url(zlib_compress(JCS(AuthzContextPayload))) . "." . base64url(Ed25519_Sign(payloadBytes))`.
 */
final readonly class AuthzContextToken
{
    public const int DEFAULT_MAX_UNCOMPRESSED_BYTES = 65_536;

    /**
     * @param list<string> $effectivePermissions
     * @param array<string, string> $dataScopes
     * @param array<string, array<string, string>> $flsPolicyMap
     * @param list<string> $visibleCompanyIds
     * @param list<string> $licensedSlots
     * @param list<string> $readVerticals
     * @param list<string> $writeVerticals
     */
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $actorId,
        public string $activeRoleId,
        public EpochVector $epochs,
        public array $effectivePermissions,
        public array $dataScopes,
        public array $flsPolicyMap,
        public array $visibleCompanyIds,
        public ?string $orgScopeLtree,
        public array $licensedSlots,
        public array $readVerticals,
        public array $writeVerticals,
        public int $issuedAt,
        public int $expiresAt,
        public string $encodedToken,
    ) {}

    /**
     * Canonicalizes payload with RFC 8785 JCS, compresses with zlib, and signs raw compressed bytes with Ed25519.
     *
     * @param array{
     *     account_id: string,
     *     company_id: string,
     *     actor_id: string,
     *     active_role_id: string,
     *     rev_epoch: int,
     *     policy_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     catalog_hash: string,
     *     effective_permissions: list<string>,
     *     data_scopes: array<string, string>,
     *     fls_policy_map: array<string, array<string, string>>,
     *     visible_company_ids: list<string>,
     *     org_scope_ltree: ?string,
     *     licensed_slots: list<string>,
     *     read_verticals: list<string>,
     *     write_verticals: list<string>,
     *     issued_at?: int,
     *     expires_at?: int
     * } $payload
     */
    public static function encodeAndSign(
        array $payload,
        #[\SensitiveParameter]
        string $ed25519SecretKey,
        int $compressionLevel = 6,
    ): self {
        if (strlen($ed25519SecretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.signing_key_invalid',
                detail: 'Ed25519 secret key must be 64 bytes.',
            );
        }

        $epochs = EpochVector::fromArray($payload);
        $now = time();
        $issuedAt = (int) ($payload['issued_at'] ?? $now);
        $expiresAt = (int) ($payload['expires_at'] ?? ($issuedAt + 300));

        $normalized = [
            'account_id' => (string) $payload['account_id'],
            'company_id' => (string) $payload['company_id'],
            'actor_id' => (string) $payload['actor_id'],
            'active_role_id' => (string) $payload['active_role_id'],
            'rev_epoch' => $epochs->revEpoch,
            'policy_epoch' => $epochs->policyEpoch,
            'role_epoch' => $epochs->roleEpoch,
            'app_seat_epoch' => $epochs->appSeatEpoch,
            'catalog_hash' => $epochs->catalogHash,
            'effective_permissions' => array_values($payload['effective_permissions']),
            'data_scopes' => $payload['data_scopes'],
            'fls_policy_map' => $payload['fls_policy_map'],
            'visible_company_ids' => array_values($payload['visible_company_ids']),
            'org_scope_ltree' => $payload['org_scope_ltree'],
            'licensed_slots' => array_values($payload['licensed_slots']),
            'read_verticals' => array_values($payload['read_verticals']),
            'write_verticals' => array_values($payload['write_verticals']),
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];

        $canonicalJson = (new JcsCanonicalizer())->canonicalizeValue($normalized, zeroFloat: true);
        $compressed = gzcompress($canonicalJson, $compressionLevel);
        if (!is_string($compressed)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.token_compression_failed',
                detail: 'Unable to compress AuthzContextToken payload.',
            );
        }

        $signature = sodium_crypto_sign_detached($compressed, $ed25519SecretKey);
        $token = self::base64UrlEncode($compressed).'.'.self::base64UrlEncode($signature);

        return new self(
            accountId: $normalized['account_id'],
            companyId: $normalized['company_id'],
            actorId: $normalized['actor_id'],
            activeRoleId: $normalized['active_role_id'],
            epochs: $epochs,
            effectivePermissions: $normalized['effective_permissions'],
            dataScopes: $normalized['data_scopes'],
            flsPolicyMap: $normalized['fls_policy_map'],
            visibleCompanyIds: $normalized['visible_company_ids'],
            orgScopeLtree: $normalized['org_scope_ltree'],
            licensedSlots: $normalized['licensed_slots'],
            readVerticals: $normalized['read_verticals'],
            writeVerticals: $normalized['write_verticals'],
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            encodedToken: $token,
        );
    }

    /**
     * Fail-closed Ed25519 signature verification and RFC 8785 decoding (`S02`, `S11`).
     */
    public static function verifyAndDecode(
        string $token,
        string $ed25519PublicKey,
        ?int $nowTimestamp = null,
        int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
    ): self {
        if (strlen($ed25519PublicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw self::invalidToken('Invalid Ed25519 verification key length.');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw self::invalidToken('Malformed AuthzContextToken structure.');
        }

        $compressed = self::base64UrlDecode($parts[0]);
        $signature = self::base64UrlDecode($parts[1]);

        if ($compressed === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw self::invalidToken('Malformed AuthzContextToken encoding or signature size.');
        }

        if (!sodium_crypto_sign_verify_detached($signature, $compressed, $ed25519PublicKey)) {
            throw self::invalidToken('AuthzContextToken Ed25519 signature verification failed.');
        }

        $json = @gzuncompress($compressed, $maxUncompressedBytes);
        if (!is_string($json) || $json === '') {
            throw self::invalidToken('AuthzContextToken decompression failed or exceeded safety cap.');
        }

        try {
            // S02: Strict RFC 8785 parse rejects duplicate keys and malformed JSON.
            (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true);
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException|Throwable) {
            throw self::invalidToken('AuthzContextToken JSON payload failed RFC 8785 validation.');
        }

        if (!is_array($decoded)) {
            throw self::invalidToken('AuthzContextToken payload must be a JSON object.');
        }

        foreach (['account_id', 'company_id', 'actor_id', 'active_role_id'] as $requiredString) {
            if (!is_string($decoded[$requiredString] ?? null) || $decoded[$requiredString] === '') {
                throw self::invalidToken(sprintf('AuthzContextToken missing required claim "%s".', $requiredString));
            }
        }

        try {
            $epochs = EpochVector::fromArray($decoded);
        } catch (Throwable) {
            throw self::invalidToken('AuthzContextToken epoch vector is invalid.');
        }

        $issuedAt = is_int($decoded['issued_at'] ?? null) ? $decoded['issued_at'] : 0;
        $expiresAt = is_int($decoded['expires_at'] ?? null) ? $decoded['expires_at'] : 0;
        $now = $nowTimestamp ?? time();
        if ($expiresAt <= 0 || $now > $expiresAt) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'access.context_token_expired',
                detail: 'AuthzContextToken has expired.',
            );
        }

        return new self(
            accountId: $decoded['account_id'],
            companyId: $decoded['company_id'],
            actorId: $decoded['actor_id'],
            activeRoleId: $decoded['active_role_id'],
            epochs: $epochs,
            effectivePermissions: self::stringList($decoded['effective_permissions'] ?? []),
            dataScopes: self::stringMap($decoded['data_scopes'] ?? []),
            flsPolicyMap: self::flsMap($decoded['fls_policy_map'] ?? []),
            visibleCompanyIds: self::stringList($decoded['visible_company_ids'] ?? []),
            orgScopeLtree: is_string($decoded['org_scope_ltree'] ?? null) ? $decoded['org_scope_ltree'] : null,
            licensedSlots: self::stringList($decoded['licensed_slots'] ?? []),
            readVerticals: self::stringList($decoded['read_verticals'] ?? []),
            writeVerticals: self::stringList($decoded['write_verticals'] ?? []),
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            encodedToken: $token,
        );
    }

    public function toString(): string
    {
        return $this->encodedToken;
    }

    public function byteLength(): int
    {
        return strlen($this->encodedToken);
    }

    public function hasPermission(string $permissionKey): bool
    {
        return in_array($permissionKey, $this->effectivePermissions, true);
    }

    public function hasLicensedSlot(string $slotKey): bool
    {
        return in_array($slotKey, $this->licensedSlots, true);
    }

    private static function invalidToken(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authentication,
            errorCode: 'access.context_token_invalid',
            detail: $detail,
        );
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $padLen = (4 - (strlen($encoded) % 4)) % 4;
        $decoded = base64_decode(strtr($encoded.str_repeat('=', $padLen), '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function flsMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $perm => $fields) {
            if (is_string($perm) && is_array($fields)) {
                $out[$perm] = self::stringMap($fields);
            }
        }

        return $out;
    }
}
