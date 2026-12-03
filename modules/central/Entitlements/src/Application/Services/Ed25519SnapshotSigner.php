<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;
use SensitiveParameter;

/**
 * Compact RFC 8785 JCS + Ed25519 signer and verifier for `EntitlementSnapshot v2` (`< 16 KiB`,
 * zero user lists, `ttl = 300s`, `stale_until = 900s`) and ADR-N39 `custody_proof` v2:
 * `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch`
 * (`S02`, `ADR-N20`, `ADR-N39`).
 */
final readonly class Ed25519SnapshotSigner
{
    public const int SCHEMA_VERSION = 2;
    public const int MAX_SNAPSHOT_BYTES = 16384;
    public const int DEFAULT_TTL_SECONDS = 300;
    public const int DEFAULT_STALE_UNTIL_SECONDS = 900;
    public const string SNAPSHOT_DOMAIN_PREFIX = 'flexcrm:entitlement_snapshot:v2:';
    public const string CUSTODY_PROOF_PREFIX = 'seat_custody:v2:';

    /** @var list<string> */
    public const array VALID_BILLING_STATES = [
        'active',
        'trial',
        'grace_over_quota',
        'past_due_grace',
        'suspended_unpaid',
    ];

    /** @var list<string> */
    public const array VALID_SLOT_STATES = [
        'active',
        'grace_over_quota',
        'over_quota_enforced',
        'suspended_unpaid',
    ];

    /** @var list<string> */
    public const array VALID_LICENSING_MODES = [
        'per_seat_subset',
        'per_seat_standalone',
        'account_flat',
        'hybrid_base_plus_seats',
        'free',
        'included_in_tariff',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_USER_LIST_KEYS = [
        'users',
        'user_ids',
        'assignments',
        'seat_assignments',
        'members',
        'seat_holders',
    ];

    private const string SLOT_KEY_PATTERN = '/\A(?:app|addon|pack):[a-z][a-z0-9_]{1,47}\z/';
    private const string FEATURE_KEY_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.enabled\z/';
    private const string LIMIT_KEY_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.(?:limit|days)\z/';
    private const string PLAN_CODE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\z/';
    private const string KEY_ID_PATTERN = '/\A[A-Za-z0-9:._-]{4,64}\z/';
    private const string BASE64URL_SIG_PATTERN = '/\A[A-Za-z0-9_-]{86,88}\z/';

    public function __construct(
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * Builds, canonicalizes (RFC 8785 JCS, zero float), size-checks (`< 16 KiB`),
     * and signs an `EntitlementSnapshot v2` conforming to `entitlement-snapshot.v2.schema.json`.
     *
     * @param array{
     *     slot_key: 'plan:base',
     *     plan_code: string,
     *     purchased_seats: int,
     *     grace_excess_seats: int,
     *     pool_epoch: int,
     *     grace_ends_at: ?string
     * } $basePlan
     * @param array<string, array{
     *     licensing_mode: string,
     *     purchased_seats: ?int,
     *     grace_excess_seats: int,
     *     pool_epoch: int,
     *     state: string,
     *     grace_ends_at: ?string
     * }> $slots
     * @param array<string, bool> $features
     * @param array<string, int|null> $limits
     * @return array{
     *     payload: array<string, mixed>,
     *     jcs_json: string,
     *     payload_sha256: string,
     *     signature_ed25519: string,
     *     signature_hex: string,
     *     size_bytes: int
     * }
     */
    #[\NoDiscard]
    public function signSnapshot(
        string $accountId,
        int $incarnation,
        int $snapshotRevision,
        int $policyEpoch,
        string $billingState,
        array $basePlan,
        array $slots,
        array $features,
        array $limits,
        string $keyId,
        #[SensitiveParameter] string $secretKey,
        ?DateTimeImmutable $issuedAt = null,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        int $staleUntilSeconds = self::DEFAULT_STALE_UNTIL_SECONDS,
    ): array {
        $this->assertValidUuid($accountId, 'account_id');
        if ($incarnation < 1 || $snapshotRevision < 1 || $policyEpoch < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_snapshot_epochs',
                detail: 'Snapshot incarnation, snapshot_revision, and policy_epoch must be >= 1.',
            );
        }
        if ($ttlSeconds < 1 || $staleUntilSeconds < $ttlSeconds) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_snapshot_ttl',
                detail: 'Snapshot stale_until window must be >= ttlSeconds >= 1.',
            );
        }
        if (!in_array($billingState, self::VALID_BILLING_STATES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_billing_state',
                detail: sprintf('Unsupported billing_state "%s".', $billingState),
            );
        }
        if (preg_match(self::KEY_ID_PATTERN, $keyId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_signing_key',
                detail: 'Snapshot signing key_id is malformed.',
            );
        }
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_signing_key',
                detail: 'Ed25519 secret key must be 64 bytes.',
            );
        }

        $this->validateBasePlan($basePlan);
        $this->validateSlots($slots);
        $this->validateFeatures($features);
        $this->validateLimits($limits);

        $nowUtc = ($issuedAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        $unsignedEnvelope = [
            'schema_version' => self::SCHEMA_VERSION,
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            'snapshot_revision' => $snapshotRevision,
            'policy_epoch' => $policyEpoch,
            'issued_at' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $nowUtc->modify(sprintf('+%d seconds', $ttlSeconds))->format('Y-m-d\TH:i:s\Z'),
            'stale_until' => $nowUtc->modify(sprintf('+%d seconds', $staleUntilSeconds))->format('Y-m-d\TH:i:s\Z'),
            'billing_state' => $billingState,
            'base_plan' => $basePlan,
            'slots' => $slots === [] ? (object) [] : $slots,
            'features' => $features === [] ? (object) [] : $features,
            'limits' => $limits === [] ? (object) [] : $limits,
            'key_id' => $keyId,
        ];

        $this->assertNoUserLists($unsignedEnvelope);
        ZeroFloatAssertion::assertNoFloatsRecursive($unsignedEnvelope);

        $unsignedJcs = $this->jcs->canonicalizeValue($unsignedEnvelope, zeroFloat: true);
        $rawSig = sodium_crypto_sign_detached(self::SNAPSHOT_DOMAIN_PREFIX.$unsignedJcs, $secretKey);
        $signatureBase64Url = self::base64UrlEncode($rawSig);

        $fullEnvelope = $unsignedEnvelope + [
            'signature_ed25519' => $signatureBase64Url,
        ];

        $jcsJson = $this->jcs->canonicalizeValue($fullEnvelope, zeroFloat: true);
        $sizeBytes = strlen($jcsJson);
        if ($sizeBytes >= self::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: sprintf(
                    'EntitlementSnapshot v2 exceeds strict 16 KiB budget (%d >= %d bytes).',
                    $sizeBytes,
                    self::MAX_SNAPSHOT_BYTES,
                ),
                context: ['size_bytes' => $sizeBytes, 'max_bytes' => self::MAX_SNAPSHOT_BYTES],
            );
        }

        /** @var array<string, mixed> $decodedPayload */
        $decodedPayload = json_decode($jcsJson, true, 512, JSON_THROW_ON_ERROR);

        return [
            'payload' => $decodedPayload,
            'jcs_json' => $jcsJson,
            'payload_sha256' => hash('sha256', $jcsJson),
            'signature_ed25519' => $signatureBase64Url,
            'signature_hex' => bin2hex($rawSig),
            'size_bytes' => $sizeBytes,
        ];
    }

    /**
     * Strictly verifies a raw JSON `EntitlementSnapshot v2`:
     * 1. Rejects duplicate JSON keys and floating-point numbers (`S02`).
     * 2. Enforces `< 16 KiB` size budget and schema structure.
     * 3. Verifies Ed25519 signature over RFC 8785 JCS payload without `signature_ed25519`.
     * 4. Enforces `now < stale_until` (fail-closed on stale snapshot).
     *
     * @param array<string, string> $publicKeysByKid Map of `key_id => 32-byte raw or 64-char hex Ed25519 public key`
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function verifySnapshotJson(
        string $rawJson,
        array $publicKeysByKid,
        ?DateTimeImmutable $now = null,
    ): array {
        if (strlen($rawJson) >= self::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'EntitlementSnapshot v2 exceeds strict 16 KiB budget.',
            );
        }

        try {
            $canonicalJson = $this->jcs->canonicalize($rawJson, zeroFloat: true);
        } catch (DuplicateJsonKeyException $duplicate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.duplicate_json_key',
                detail: 'EntitlementSnapshot v2 contains duplicate JSON keys (S02).',
                httpStatusOverride: 403,
                previous: $duplicate,
            );
        } catch (JsonException $jsonError) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_json',
                detail: 'EntitlementSnapshot v2 is not valid RFC 8785 zero-float JSON.',
                previous: $jsonError,
            );
        }

        if (strlen($canonicalJson) >= self::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'Canonical EntitlementSnapshot v2 exceeds strict 16 KiB budget.',
            );
        }

        /** @var mixed $decoded */
        $decoded = json_decode($canonicalJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_json',
                detail: 'EntitlementSnapshot v2 must be a JSON object.',
            );
        }

        $requiredKeys = [
            'schema_version',
            'account_id',
            'incarnation',
            'snapshot_revision',
            'policy_epoch',
            'issued_at',
            'expires_at',
            'stale_until',
            'billing_state',
            'base_plan',
            'slots',
            'features',
            'limits',
            'key_id',
            'signature_ed25519',
        ];
        foreach ($requiredKeys as $requiredKey) {
            if (!array_key_exists($requiredKey, $decoded)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('EntitlementSnapshot v2 missing required field "%s".', $requiredKey),
                );
            }
        }

        if ($decoded['schema_version'] !== self::SCHEMA_VERSION) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'EntitlementSnapshot schema_version must equal 2.',
            );
        }

        $this->assertNoUserLists($decoded);

        $keyId = $decoded['key_id'];
        $sigEncoded = $decoded['signature_ed25519'];
        if (!is_string($keyId) || !is_string($sigEncoded) || preg_match(self::BASE64URL_SIG_PATTERN, $sigEncoded) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 signature metadata is malformed.',
            );
        }

        $rawPublicKey = $this->resolvePublicKey($publicKeysByKid, $keyId);
        $rawSig = self::base64UrlDecode($sigEncoded);
        if ($rawSig === null || strlen($rawSig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 signature bytes are invalid.',
            );
        }

        $unsigned = $decoded;
        unset($unsigned['signature_ed25519']);
        // Preserve empty JSON objects for slots/features/limits to match signing canonicalization.
        foreach (['slots', 'features', 'limits'] as $mapField) {
            if (is_array($unsigned[$mapField]) && $unsigned[$mapField] === []) {
                $unsigned[$mapField] = (object) [];
            }
        }

        $unsignedJcs = $this->jcs->canonicalizeValue($unsigned, zeroFloat: true);
        if (!sodium_crypto_sign_verify_detached($rawSig, self::SNAPSHOT_DOMAIN_PREFIX.$unsignedJcs, $rawPublicKey)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 Ed25519 signature verification failed.',
            );
        }

        $staleUntilRaw = $decoded['stale_until'];
        if (!is_string($staleUntilRaw) || $staleUntilRaw === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'EntitlementSnapshot v2 stale_until must be an ISO-8601 timestamp.',
            );
        }

        try {
            $staleUntil = new DateTimeImmutable($staleUntilRaw);
        } catch (\Throwable $e) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'EntitlementSnapshot v2 stale_until is not parseable.',
                previous: $e,
            );
        }

        $nowUtc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        if ($nowUtc >= $staleUntil) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.snapshot_stale',
                detail: 'EntitlementSnapshot v2 has passed stale_until and failed closed.',
                retryable: true,
                httpStatusOverride: 503,
                legacyCode: 'entitlement_snapshot_stale',
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Canonical ADR-N39 `custody_proof` v2 message:
     * `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch`
     */
    public static function canonicalCustodyMessage(
        string $accountId,
        string $slotKey,
        string $userId,
        string $assignmentId,
        int $poolEpoch,
    ): string {
        if ($poolEpoch < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_custody_input',
                detail: 'pool_epoch must be >= 1 when building custody_proof v2.',
            );
        }

        return sprintf(
            '%s%s:%s:%s:%s:%d',
            self::CUSTODY_PROOF_PREFIX,
            $accountId,
            $slotKey,
            $userId,
            $assignmentId,
            $poolEpoch,
        );
    }

    /**
     * Signs an ADR-N39 `custody_proof` v2 and returns exact 64 raw signature bytes (`bytea`).
     */
    #[\NoDiscard]
    public function signCustodyProof(
        string $accountId,
        string $slotKey,
        string $userId,
        string $assignmentId,
        int $poolEpoch,
        #[SensitiveParameter] string $secretKey,
    ): string {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_signing_key',
                detail: 'Ed25519 secret key must be 64 bytes for custody_proof signing.',
            );
        }

        $message = self::canonicalCustodyMessage($accountId, $slotKey, $userId, $assignmentId, $poolEpoch);

        return sodium_crypto_sign_detached($message, $secretKey);
    }

    /**
     * Verifies a 64-byte raw binary `custody_proof` v2 against the Control Plane Ed25519 public key.
     */
    #[\NoDiscard]
    public function verifyCustodyProof(
        string $accountId,
        string $slotKey,
        string $userId,
        string $assignmentId,
        int $poolEpoch,
        string $custodyProof,
        string $publicKey,
    ): bool {
        if (strlen($custodyProof) !== SODIUM_CRYPTO_SIGN_BYTES || $poolEpoch < 1) {
            return false;
        }

        $rawPub = self::normalizePublicKey($publicKey);
        if ($rawPub === null) {
            return false;
        }

        $message = self::canonicalCustodyMessage($accountId, $slotKey, $userId, $assignmentId, $poolEpoch);

        return sodium_crypto_sign_verify_detached($custodyProof, $message, $rawPub);
    }

    public static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder > 0 ? $encoded.str_repeat('=', 4 - $remainder) : $encoded;
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    public static function normalizePublicKey(string $publicKey): ?string
    {
        if (strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $publicKey;
        }
        if (strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES * 2 && ctype_xdigit($publicKey)) {
            $bin = hex2bin($publicKey);

            return is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bin : null;
        }

        return null;
    }

    /**
     * @param array<string, string> $publicKeysByKid
     */
    private function resolvePublicKey(array $publicKeysByKid, string $keyId): string
    {
        $configured = $publicKeysByKid[$keyId] ?? null;
        if (!is_string($configured)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.unknown_signing_key',
                detail: sprintf('Unknown entitlement snapshot signing key "%s".', $keyId),
            );
        }

        $rawPub = self::normalizePublicKey($configured);
        if ($rawPub === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.unknown_signing_key',
                detail: sprintf('Malformed Ed25519 public key configured for "%s".', $keyId),
            );
        }

        return $rawPub;
    }

    private function assertValidUuid(string $value, string $field): void
    {
        if (
            !UuidV7::isValid($value)
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) !== 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_uuid',
                detail: sprintf('Field "%s" must be a valid UUID.', $field),
            );
        }
    }

    /**
     * @param array<string, mixed> $basePlan
     */
    private function validateBasePlan(array $basePlan): void
    {
        if (($basePlan['slot_key'] ?? null) !== 'plan:base') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'base_plan.slot_key must equal "plan:base".',
            );
        }
        $planCode = $basePlan['plan_code'] ?? null;
        if (!is_string($planCode) || preg_match(self::PLAN_CODE_PATTERN, $planCode) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'base_plan.plan_code is invalid.',
            );
        }
        $purchased = $basePlan['purchased_seats'] ?? null;
        $grace = $basePlan['grace_excess_seats'] ?? null;
        $epoch = $basePlan['pool_epoch'] ?? null;
        if (!is_int($purchased) || $purchased < 1 || !is_int($grace) || $grace < 0 || !is_int($epoch) || $epoch < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'base_plan seat counters or pool_epoch are invalid.',
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $slots
     */
    private function validateSlots(array $slots): void
    {
        foreach ($slots as $slotKey => $slot) {
            if (!is_string($slotKey) || preg_match(self::SLOT_KEY_PATTERN, $slotKey) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_slot_key',
                    detail: sprintf('Invalid snapshot slot key "%s".', (string) $slotKey),
                );
            }
            if (!in_array($slot['licensing_mode'] ?? null, self::VALID_LICENSING_MODES, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('Invalid licensing_mode for slot "%s".', $slotKey),
                );
            }
            if (!in_array($slot['state'] ?? null, self::VALID_SLOT_STATES, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('Invalid slot state for slot "%s".', $slotKey),
                );
            }
            $purchased = $slot['purchased_seats'] ?? null;
            if ($purchased !== null && (!is_int($purchased) || $purchased < 0)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('Invalid purchased_seats for slot "%s".', $slotKey),
                );
            }
            if (!is_int($slot['grace_excess_seats'] ?? null) || $slot['grace_excess_seats'] < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('Invalid grace_excess_seats for slot "%s".', $slotKey),
                );
            }
            if (!is_int($slot['pool_epoch'] ?? null) || $slot['pool_epoch'] < 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: sprintf('Invalid pool_epoch for slot "%s".', $slotKey),
                );
            }
        }
    }

    /**
     * @param array<string, bool> $features
     */
    private function validateFeatures(array $features): void
    {
        foreach ($features as $featureKey => $enabled) {
            if (!is_string($featureKey) || preg_match(self::FEATURE_KEY_PATTERN, $featureKey) !== 1 || !is_bool($enabled)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_feature_key',
                    detail: sprintf('Invalid Class A feature entry "%s".', (string) $featureKey),
                );
            }
        }
    }

    /**
     * @param array<string, int|null> $limits
     */
    private function validateLimits(array $limits): void
    {
        foreach ($limits as $limitKey => $value) {
            if (!is_string($limitKey) || preg_match(self::LIMIT_KEY_PATTERN, $limitKey) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_limit_key',
                    detail: sprintf('Invalid Class C limit key "%s".', (string) $limitKey),
                );
            }
            if ($value !== null && (!is_int($value) || $value < 0)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.invalid_limit_value',
                    detail: sprintf('Limit "%s" must be null or a non-negative integer.', $limitKey),
                );
            }
        }
    }

    /**
     * Enforces zero per-user lists inside `EntitlementSnapshot v2`.
     *
     * @param array<array-key, mixed> $node
     */
    private function assertNoUserLists(array $node): void
    {
        foreach ($node as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_USER_LIST_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entitlements.snapshot_user_list_forbidden',
                    detail: sprintf('EntitlementSnapshot v2 must never contain user list field "%s".', $key),
                );
            }
            if (is_array($value)) {
                $this->assertNoUserLists($value);
            }
        }
    }
}
