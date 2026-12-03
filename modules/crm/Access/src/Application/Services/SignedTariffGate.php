<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use JsonException;
use Throwable;

/**
 * Cryptographic Tenant-Plane `EntitlementSnapshot v2` & ADR-N39 `custody_proof` v2 verifier
 * implementing `TariffGatePort` (`ADR-N20`, `ADR-N21`, `ADR-N23`, `ADR-N39`, `S02`, `S11`).
 *
 * Security invariants:
 * - Holds ONLY Control Plane Ed25519 public keys (NEVER private keys in `apps/crm`).
 * - Rejects duplicate JSON keys and floating-point numbers via RFC 8785 JCS (`S02`).
 * - Fails closed when `now >= stale_until` (`503 entitlements.snapshot_stale`).
 * - Verifies ADR-N39 `custody_proof` v2:
 *   `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch`
 *   matching `snapshot.slots[slot].pool_epoch` (anti-replay, zero fragile `seat_ordinal <= purchased + grace` check).
 * - Selective Day 14 read-only enforcement: blocks `Mutate` ONLY when `seat.status === 'read_only_excess'`
 *   or `slot.state === 'suspended_unpaid'` (or `billing_state === 'suspended_unpaid'`), so paid `active` seats
 *   continue writing uninterrupted while excess seats run in degraded read-only mode.
 *
 * @phpstan-import-type AppSeatAssignmentRecord from AppSeatProjectionRepository
 */
final class SignedTariffGate implements TariffGatePort
{
    public const int MAX_SNAPSHOT_BYTES = 16384;
    public const string SNAPSHOT_DOMAIN_PREFIX = 'flexcrm:entitlement_snapshot:v2:';
    public const string CUSTODY_PROOF_PREFIX = 'seat_custody:v2:';
    public const string INTENT_READ = 'read';
    public const string INTENT_MUTATE = 'mutate';
    public const string BASE_SLOT_KEY = 'plan:base';

    private const string BASE64URL_SIG_PATTERN = '/\A[A-Za-z0-9_-]{86,88}\z/';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $requestSnapshotCache = null;

    /**
     * @param array<string, string> $publicKeysByKid Map of `key_id => 32-byte raw or 64-char hex Ed25519 public key`
     * @param Closure(string): ?string $snapshotJsonResolver Loads raw `EntitlementSnapshot v2` JSON for `$accountId`
     * @param ?AppSeatProjectionRepository $seatProjections Fallback tenant DB repository (`access.acc_app_seat_assignments`)
     * @param ?Closure(string, string, string, int): ?AppSeatAssignmentRecord $seatCacheReader Fast-path Redis reader `(accountId, userId, slotKey, poolEpoch)`
     * @param ?Closure(): DateTimeImmutable $clock Optional deterministic UTC clock
     */
    public function __construct(
        private readonly array $publicKeysByKid,
        private readonly Closure $snapshotJsonResolver,
        private readonly ?AppSeatProjectionRepository $seatProjections = null,
        private readonly ?Closure $seatCacheReader = null,
        private readonly ?Closure $clock = null,
        private readonly JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function withinRequest(Closure $work): mixed
    {
        $previous = $this->requestSnapshotCache;
        $this->requestSnapshotCache = [];
        try {
            return $work($this);
        } finally {
            $this->requestSnapshotCache = $previous;
        }
    }

    public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
    {
        try {
            $decision = $this->requireFeature($accountId, $featureKey, $write, $minimumEpoch);

            return $decision->allowed;
        } catch (Throwable) {
            return false;
        }
    }

    public function requireFeature(
        string $accountId,
        string $featureKey,
        bool $write = false,
        int $minimumEpoch = 1,
    ): EntitlementDecision {
        $snapshot = $this->loadVerifiedSnapshot($accountId);
        $policyEpoch = (int) $snapshot['policy_epoch'];
        if ($policyEpoch < $minimumEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.snapshot_stale',
                detail: sprintf('Entitlement snapshot policy_epoch %d is behind required %d.', $policyEpoch, $minimumEpoch),
                retryable: true,
                httpStatusOverride: 503,
                legacyCode: 'entitlement_snapshot_stale',
            );
        }

        $billingState = (string) $snapshot['billing_state'];
        $stale = $this->isInStaleGraceWindow($snapshot);

        if ($featureKey === self::BASE_SLOT_KEY) {
            /** @var array<string, mixed> $basePlan */
            $basePlan = $snapshot['base_plan'];
            if ((int) ($basePlan['purchased_seats'] ?? 0) < 1) {
                throw new DomainProblem(
                    category: ProblemCategory::EntitlementRequired,
                    errorCode: 'entitlements.tariff_slot_required',
                    detail: 'Base plan slot is not active for this account.',
                    context: ['slot' => self::BASE_SLOT_KEY],
                    httpStatusOverride: 403,
                    legacyCode: 'tariff_feature_disabled',
                );
            }
            if ($write && $billingState === 'suspended_unpaid') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.over_quota_read_only',
                    detail: 'Account is suspended_unpaid; mutations are blocked.',
                    context: ['slot' => self::BASE_SLOT_KEY, 'billing_state' => $billingState],
                    httpStatusOverride: 403,
                );
            }

            return new EntitlementDecision(policyEpoch: $policyEpoch, stale: $stale, allowed: true);
        }

        if (preg_match('/\A(?:app|addon|pack):[a-z][a-z0-9_]{1,47}\z/', $featureKey) === 1) {
            /** @var array<string, array<string, mixed>> $slots */
            $slots = is_array($snapshot['slots'] ?? null) ? $snapshot['slots'] : [];
            $slot = $slots[$featureKey] ?? null;
            if (!is_array($slot)) {
                throw new DomainProblem(
                    category: ProblemCategory::EntitlementRequired,
                    errorCode: 'entitlements.tariff_slot_required',
                    detail: sprintf('Tariff slot "%s" is not active for this account.', $featureKey),
                    context: ['slot' => $featureKey],
                    httpStatusOverride: 403,
                    legacyCode: 'tariff_feature_disabled',
                );
            }

            $slotState = (string) ($slot['state'] ?? 'suspended_unpaid');
            if ($write && ($slotState === 'suspended_unpaid' || $billingState === 'suspended_unpaid')) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.over_quota_read_only',
                    detail: sprintf('Slot "%s" is suspended_unpaid; mutations are blocked.', $featureKey),
                    context: ['slot' => $featureKey, 'slot_state' => $slotState],
                    httpStatusOverride: 403,
                );
            }

            return new EntitlementDecision(policyEpoch: $policyEpoch, stale: $stale, allowed: true);
        }

        /** @var array<string, bool> $features */
        $features = is_array($snapshot['features'] ?? null) ? $snapshot['features'] : [];
        if (($features[$featureKey] ?? false) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_feature_disabled',
                detail: sprintf('Feature "%s" is disabled by the active tariff.', $featureKey),
                context: ['feature' => $featureKey],
                httpStatusOverride: 403,
                legacyCode: 'tariff_feature_disabled',
            );
        }

        if ($write && $billingState === 'suspended_unpaid') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.over_quota_read_only',
                detail: 'Account is suspended_unpaid; mutations are blocked.',
                httpStatusOverride: 403,
            );
        }

        return new EntitlementDecision(policyEpoch: $policyEpoch, stale: $stale, allowed: true);
    }

    public function limitFor(
        string $accountId,
        string $quotaKey,
        bool $write = false,
        int $minimumEpoch = 1,
        bool $localEntityCap = false,
    ): ?string {
        $snapshot = $this->loadVerifiedSnapshot($accountId);
        $policyEpoch = (int) $snapshot['policy_epoch'];
        if ($policyEpoch < $minimumEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.snapshot_stale',
                detail: 'Entitlement snapshot is behind required policy_epoch.',
                retryable: true,
                httpStatusOverride: 503,
                legacyCode: 'entitlement_snapshot_stale',
            );
        }

        /** @var array<string, int|null> $limits */
        $limits = is_array($snapshot['limits'] ?? null) ? $snapshot['limits'] : [];
        if (!array_key_exists($quotaKey, $limits)) {
            return null;
        }

        $value = $limits[$quotaKey];

        return $value === null ? null : (string) $value;
    }

    /**
     * Full ADR-N39 hot-path cryptographic check for per-user seat access (`plan:base` or `app:<slug>`):
     * 1. Verifies RFC 8785 JCS + Ed25519 `EntitlementSnapshot v2` (rejects duplicate JSON keys, checks `now < stale_until`).
     * 2. Verifies `billing_state` and slot presence in `snapshot.slots` / `base_plan`.
     * 3. Reads seat assignment from `{ent:<accountId>}:seats:<pool_epoch>` (fallback -> `access.acc_app_seat_assignments`)
     *    and verifies `seat.pool_epoch === snapshot.slot.pool_epoch` + Ed25519 `custody_proof` v2 over
     *    `"seat_custody:v2:{account_id}:{slot_key}:{user_id}:{assignment_id}:{pool_epoch}"`.
     * 4. If `requires_base_seat` (`per_seat_subset` / `hybrid_base_plus_seats`), also verifies valid `plan:base` custody_proof.
     * 5. Selective read-only degradation (ADR-N39): blocks `Mutate` ONLY when `seat.status === 'read_only_excess'`
     *    or `slot.state === 'suspended_unpaid'` (or `billing_state === 'suspended_unpaid'`).
     *    No fragile `seat_ordinal <= purchased_seats + grace_excess_seats` check.
     *
     * @return array{
     *     allowed: bool,
     *     is_read_only_degraded: bool,
     *     slot_key: string,
     *     seat_status: string,
     *     slot_state: string,
     *     pool_epoch: int,
     *     policy_epoch: int,
     *     cp_allocation_id: string,
     *     seat_ordinal: int
     * }
     */
    #[\NoDiscard]
    public function requireAppSeat(
        string $accountId,
        string $actorId,
        string $appSlot,
        string $intent = self::INTENT_READ,
    ): array {
        if (!in_array($intent, [self::INTENT_READ, self::INTENT_MUTATE], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_access_intent',
                detail: sprintf('Unsupported AccessIntent "%s".', $intent),
            );
        }

        // Step 1: Verify Ed25519 JCS snapshot (S02 duplicate key rejection) and freshness (now < stale_until).
        $snapshot = $this->loadVerifiedSnapshot($accountId);
        $policyEpoch = (int) $snapshot['policy_epoch'];
        $billingState = (string) $snapshot['billing_state'];

        // Step 2: Resolve target slot metadata from verified snapshot.
        $slotMeta = $this->resolveSlotMetadata($snapshot, $appSlot);
        $slotState = $slotMeta['state'];
        $poolEpoch = $slotMeta['pool_epoch'];
        $requiresBaseSeat = $slotMeta['requires_base_seat'];

        // Step 3: Load seat assignment (Redis fast-path -> PG fallback) and verify Ed25519 custody_proof v2.
        $seat = $this->loadAndVerifyUserSeat($accountId, $actorId, $appSlot, $poolEpoch);

        // Step 4: If slot requires a base seat, verify valid plan:base custody_proof for the same actor.
        if ($requiresBaseSeat && $appSlot !== self::BASE_SLOT_KEY) {
            /** @var array<string, mixed> $basePlan */
            $basePlan = $snapshot['base_plan'];
            $baseEpoch = (int) $basePlan['pool_epoch'];
            $this->loadAndVerifyUserSeat($accountId, $actorId, self::BASE_SLOT_KEY, $baseEpoch, isBaseDependency: true);
        }

        // Step 5 (ADR-N39): Block Mutate ONLY when seat.status === 'read_only_excess'
        // or slot.state === 'suspended_unpaid' (or account billing_state === 'suspended_unpaid').
        // Paid `active` seats remain fully writable even when slot.state === 'over_quota_enforced'!
        $isDegraded = $seat['status'] === 'read_only_excess'
            || $slotState === 'suspended_unpaid'
            || $billingState === 'suspended_unpaid';

        if ($isDegraded && $intent === self::INTENT_MUTATE) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.over_quota_read_only',
                detail: sprintf(
                    'Mutations on slot "%s" are blocked (seat_status=%s, slot_state=%s).',
                    $appSlot,
                    $seat['status'],
                    $slotState,
                ),
                context: [
                    'slot_key' => $appSlot,
                    'seat_status' => $seat['status'],
                    'slot_state' => $slotState,
                    'billing_state' => $billingState,
                ],
                httpStatusOverride: 403,
                legacyCode: 'over_quota_read_only',
            );
        }

        return [
            'allowed' => true,
            'is_read_only_degraded' => $isDegraded,
            'slot_key' => $appSlot,
            'seat_status' => $seat['status'],
            'slot_state' => $slotState,
            'pool_epoch' => $poolEpoch,
            'policy_epoch' => $policyEpoch,
            'cp_allocation_id' => $seat['cp_allocation_id'],
            'seat_ordinal' => $seat['seat_ordinal'],
        ];
    }

    /**
     * Resolves effective seat/slot enforcement state for `OverQuotaReadOnlyRestriction` (ADR-N39):
     * returns `'read_only_excess'` or `'suspended_unpaid'` ONLY when writes must be blocked for this user,
     * and `'active'` when the user holds a paid `active` seat (even under `over_quota_enforced`).
     */
    public function resolveEffectiveSeatWriteState(string $accountId, string $actorId, string $slotKey): string
    {
        $snapshot = $this->loadVerifiedSnapshot($accountId);
        $billingState = (string) $snapshot['billing_state'];
        if ($billingState === 'suspended_unpaid') {
            return 'suspended_unpaid';
        }

        $slotMeta = $this->resolveSlotMetadata($snapshot, $slotKey);
        if ($slotMeta['state'] === 'suspended_unpaid') {
            return 'suspended_unpaid';
        }

        if ($slotMeta['requires_seat_assignment']) {
            $seat = $this->loadAndVerifyUserSeat($accountId, $actorId, $slotKey, $slotMeta['pool_epoch']);

            return $seat['status'];
        }

        return $slotMeta['state'];
    }

    /**
     * Standalone ADR-N39 `custody_proof` v2 verifier using configured public keys.
     */
    public function verifyCustodyProof(
        string $accountId,
        string $slotKey,
        string $userId,
        string $assignmentId,
        int $poolEpoch,
        string $custodyProof,
        string $signingKid,
    ): bool {
        if (strlen($custodyProof) !== SODIUM_CRYPTO_SIGN_BYTES || $poolEpoch < 1) {
            return false;
        }

        $rawPub = $this->resolvePublicKeyOrNull($signingKid);
        if ($rawPub === null) {
            return false;
        }

        $message = sprintf(
            '%s%s:%s:%s:%s:%d',
            self::CUSTODY_PROOF_PREFIX,
            $accountId,
            $slotKey,
            $userId,
            $assignmentId,
            $poolEpoch,
        );

        return sodium_crypto_sign_verify_detached($custodyProof, $message, $rawPub);
    }

    /**
     * Loads and cryptographically verifies the `EntitlementSnapshot v2` JSON for `$accountId`.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function loadVerifiedSnapshot(string $accountId): array
    {
        if ($this->requestSnapshotCache !== null && isset($this->requestSnapshotCache[$accountId])) {
            return $this->requestSnapshotCache[$accountId];
        }

        $rawJson = ($this->snapshotJsonResolver)($accountId);
        if (!is_string($rawJson) || $rawJson === '') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.snapshot_unavailable',
                detail: 'EntitlementSnapshot v2 is unavailable; failing closed.',
                retryable: true,
                httpStatusOverride: 503,
            );
        }

        $verified = $this->verifySnapshotJson($rawJson);
        if (($verified['account_id'] ?? null) !== $accountId) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_tenant_binding',
                detail: 'EntitlementSnapshot v2 account_id does not match target tenant.',
                httpStatusOverride: 403,
            );
        }

        if ($this->requestSnapshotCache !== null) {
            $this->requestSnapshotCache[$accountId] = $verified;
        }

        return $verified;
    }

    /**
     * Verifies raw `EntitlementSnapshot v2` JSON (S02 duplicate key rejection, `< 16 KiB`, Ed25519, `now < stale_until`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function verifySnapshotJson(string $rawJson): array
    {
        if (strlen($rawJson) >= self::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'EntitlementSnapshot v2 exceeds 16 KiB size ceiling.',
                httpStatusOverride: 403,
            );
        }

        try {
            $canonical = $this->jcs->canonicalize($rawJson, zeroFloat: true);
        } catch (DuplicateJsonKeyException $duplicate) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.duplicate_json_key',
                detail: 'EntitlementSnapshot v2 contains duplicate JSON keys (S02).',
                httpStatusOverride: 403,
                previous: $duplicate,
            );
        } catch (JsonException $jsonError) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_json',
                detail: 'EntitlementSnapshot v2 failed RFC 8785 zero-float JSON parsing.',
                httpStatusOverride: 403,
                previous: $jsonError,
            );
        }

        if (strlen($canonical) >= self::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'Canonical EntitlementSnapshot v2 exceeds 16 KiB size ceiling.',
                httpStatusOverride: 403,
            );
        }

        /** @var mixed $decoded */
        $decoded = json_decode($canonical, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || ($decoded['schema_version'] ?? null) !== 2) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'EntitlementSnapshot must be schema_version 2.',
                httpStatusOverride: 403,
            );
        }

        $keyId = $decoded['key_id'] ?? null;
        $sigB64 = $decoded['signature_ed25519'] ?? null;
        if (!is_string($keyId) || !is_string($sigB64) || preg_match(self::BASE64URL_SIG_PATTERN, $sigB64) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 signature metadata is missing or malformed.',
                httpStatusOverride: 403,
            );
        }

        $rawPub = $this->resolvePublicKeyOrNull($keyId);
        $rawSig = self::base64UrlDecode($sigB64);
        if ($rawPub === null || $rawSig === null || strlen($rawSig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 signing key or signature bytes are invalid.',
                httpStatusOverride: 403,
            );
        }

        $unsigned = $decoded;
        unset($unsigned['signature_ed25519']);
        foreach (['slots', 'features', 'limits'] as $mapKey) {
            if (is_array($unsigned[$mapKey] ?? null) && $unsigned[$mapKey] === []) {
                $unsigned[$mapKey] = (object) [];
            }
        }

        $unsignedJcs = $this->jcs->canonicalizeValue($unsigned, zeroFloat: true);
        if (!sodium_crypto_sign_verify_detached($rawSig, self::SNAPSHOT_DOMAIN_PREFIX.$unsignedJcs, $rawPub)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_signature',
                detail: 'EntitlementSnapshot v2 Ed25519 signature verification failed.',
                httpStatusOverride: 403,
            );
        }

        $staleUntilRaw = $decoded['stale_until'] ?? null;
        if (!is_string($staleUntilRaw) || $staleUntilRaw === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_schema',
                detail: 'EntitlementSnapshot v2 missing stale_until timestamp.',
                httpStatusOverride: 403,
            );
        }

        $staleUntil = new DateTimeImmutable($staleUntilRaw);
        if ($this->nowUtc() >= $staleUntil) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.snapshot_stale',
                detail: 'EntitlementSnapshot v2 passed stale_until window; failing closed.',
                retryable: true,
                httpStatusOverride: 503,
                legacyCode: 'entitlement_snapshot_stale',
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array{state: string, pool_epoch: int, requires_base_seat: bool, requires_seat_assignment: bool}
     */
    private function resolveSlotMetadata(array $snapshot, string $slotKey): array
    {
        if ($slotKey === self::BASE_SLOT_KEY) {
            /** @var array<string, mixed>|null $basePlan */
            $basePlan = is_array($snapshot['base_plan'] ?? null) ? $snapshot['base_plan'] : null;
            if ($basePlan === null || !is_int($basePlan['pool_epoch'] ?? null)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'entitlements.invalid_snapshot_schema',
                    detail: 'EntitlementSnapshot v2 missing base_plan pool metadata.',
                    httpStatusOverride: 403,
                );
            }

            $billingState = (string) $snapshot['billing_state'];
            $state = $billingState === 'suspended_unpaid' ? 'suspended_unpaid' : 'active';
            if ($state !== 'suspended_unpaid' && (int) ($basePlan['grace_excess_seats'] ?? 0) > 0) {
                $graceEndsRaw = $basePlan['grace_ends_at'] ?? null;
                $state = is_string($graceEndsRaw) && $this->nowUtc() >= new DateTimeImmutable($graceEndsRaw)
                    ? 'over_quota_enforced'
                    : 'grace_over_quota';
            }

            return [
                'state' => $state,
                'pool_epoch' => (int) $basePlan['pool_epoch'],
                'requires_base_seat' => false,
                'requires_seat_assignment' => true,
            ];
        }

        /** @var array<string, array<string, mixed>> $slots */
        $slots = is_array($snapshot['slots'] ?? null) ? $snapshot['slots'] : [];
        $slot = $slots[$slotKey] ?? null;
        if (!is_array($slot)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Slot "%s" is not licensed for this account.', $slotKey),
                context: ['slot_key' => $slotKey],
                httpStatusOverride: 403,
                legacyCode: 'tariff_feature_disabled',
            );
        }

        $licensingMode = (string) ($slot['licensing_mode'] ?? 'per_seat_subset');
        $requiresBase = in_array($licensingMode, ['per_seat_subset', 'hybrid_base_plus_seats'], true);
        $requiresSeat = in_array($licensingMode, ['per_seat_subset', 'per_seat_standalone', 'hybrid_base_plus_seats'], true);

        return [
            'state' => (string) ($slot['state'] ?? 'suspended_unpaid'),
            'pool_epoch' => (int) ($slot['pool_epoch'] ?? 0),
            'requires_base_seat' => $requiresBase,
            'requires_seat_assignment' => $requiresSeat,
        ];
    }

    /**
     * @return AppSeatAssignmentRecord
     */
    private function loadAndVerifyUserSeat(
        string $accountId,
        string $actorId,
        string $slotKey,
        int $expectedPoolEpoch,
        bool $isBaseDependency = false,
    ): array {
        $seat = null;
        if ($this->seatCacheReader !== null) {
            $seat = ($this->seatCacheReader)($accountId, $actorId, $slotKey, $expectedPoolEpoch);
        }
        if ($seat === null && $this->seatProjections !== null) {
            $seat = $this->seatProjections->findLiveAssignment($accountId, $actorId, $slotKey);
        }

        if ($seat === null || $seat['status'] === 'revoked') {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: $isBaseDependency ? 'entitlements.base_seat_required' : 'entitlements.app_seat_required',
                detail: sprintf('User does not hold a valid seat assignment for "%s".', $slotKey),
                context: ['slot_key' => $slotKey],
                httpStatusOverride: 403,
                legacyCode: 'app_seat_required',
            );
        }

        if ($seat['account_id'] !== $accountId || $seat['user_id'] !== $actorId || $seat['slot_key'] !== $slotKey) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_custody_proof',
                detail: 'Seat assignment binding mismatch.',
                context: ['slot_key' => $slotKey],
                httpStatusOverride: 403,
            );
        }

        // ADR-N39 anti-replay: seat.pool_epoch must match the signed snapshot's current pool_epoch.
        if ($seat['pool_epoch'] !== $expectedPoolEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_custody_proof',
                detail: sprintf(
                    'Seat assignment pool_epoch (%d) does not match signed snapshot pool_epoch (%d).',
                    $seat['pool_epoch'],
                    $expectedPoolEpoch,
                ),
                context: ['slot_key' => $slotKey, 'seat_epoch' => $seat['pool_epoch'], 'expected_epoch' => $expectedPoolEpoch],
                httpStatusOverride: 403,
            );
        }

        $validProof = $this->verifyCustodyProof(
            accountId: $accountId,
            slotKey: $slotKey,
            userId: $actorId,
            assignmentId: $seat['cp_allocation_id'],
            poolEpoch: $seat['pool_epoch'],
            custodyProof: $seat['custody_proof'],
            signingKid: $seat['signing_kid'],
        );
        if (!$validProof) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_custody_proof',
                detail: sprintf('Ed25519 custody_proof v2 verification failed for slot "%s".', $slotKey),
                context: ['slot_key' => $slotKey],
                httpStatusOverride: 403,
            );
        }

        return $seat;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function isInStaleGraceWindow(array $snapshot): bool
    {
        $expiresRaw = $snapshot['expires_at'] ?? null;
        if (!is_string($expiresRaw) || $expiresRaw === '') {
            return false;
        }

        return $this->nowUtc() >= new DateTimeImmutable($expiresRaw);
    }

    private function resolvePublicKeyOrNull(string $keyId): ?string
    {
        $configured = $this->publicKeysByKid[$keyId] ?? null;
        if (!is_string($configured)) {
            return null;
        }
        if (strlen($configured) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $configured;
        }
        if (strlen($configured) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES * 2 && ctype_xdigit($configured)) {
            $bin = hex2bin($configured);

            return is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bin : null;
        }

        return null;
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
        $padded = $remainder > 0 ? $encoded.str_repeat('=', 4 - $remainder) : $encoded;
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }

    private function nowUtc(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
