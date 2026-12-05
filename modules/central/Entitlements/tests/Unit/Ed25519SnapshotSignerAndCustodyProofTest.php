<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireClient;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Application\Services\TenantSeatCustodyCoordinator;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\CentralTarifflerSnapshotPusher;
use ReflectionClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit verification for E6.4 + ADR-N39 + S02 + S04:
 * - Compact `< 16 KiB` Ed25519 `EntitlementSnapshot v2` for 5,000-user accounts (zero user lists).
 * - ADR-N39 `custody_proof` v2 (`seat_custody:v2:{acc}:{slot}:{user}:{assign}:{epoch}`) without fragile ordinal cap.
 * - S02 duplicate JSON key rejection and fail-closed `stale_until` expiration (`> 15 min`).
 * - Tenant DB tamper rejection (forged 11th seat, cross-user/slot proof copy, old `pool_epoch` replay).
 * - Selective Day 14 read-only enforcement (`active` writes allowed, `read_only_excess` read-only).
 * - Strict S04 `Tx0-post` ordering (Redis warm-up and Wire `confirmSeatLease` strictly after `Tx1` COMMIT).
 * - `tariff-catalog.v2.json` (`app:accounting` `hybrid_base_plus_seats` + `reserved_seam`) and `config/tariffler.php` (`control_plane`, `S21`).
 */
final class Ed25519SnapshotSignerAndCustodyProofTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0604-7000-8000-000000000001';
    private const string USER_A = '0194f3a0-0604-7000-8000-000000000011';
    private const string USER_B = '0194f3a0-0604-7000-8000-000000000012';
    private const string ACTOR_ID = '0194f3a0-0604-7000-8000-000000000099';
    private const string KEY_ID = 'flexcrm:ed25519:2026-12:entitlements-primary';

    public function test_snapshot_v2_stays_under_16kb_for_5000_users_and_verifies_ed25519_and_custody_proof_v2(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner(new JcsCanonicalizer());
        $issuedAt = new DateTimeImmutable('2026-12-03T12:00:00Z');

        $signed = $signer->signSnapshot(
            accountId: self::ACCOUNT_ID,
            incarnation: 1,
            snapshotRevision: 42,
            policyEpoch: 7,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'standard',
                'purchased_seats' => 5000,
                'grace_excess_seats' => 0,
                'pool_epoch' => 12,
                'grace_ends_at' => null,
            ],
            slots: [
                'app:construction' => [
                    'licensing_mode' => 'per_seat_subset',
                    'purchased_seats' => 5,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 9,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'app:construction_external' => [
                    'licensing_mode' => 'per_seat_standalone',
                    'purchased_seats' => 500,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 3,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'app:accounting' => [
                    'licensing_mode' => 'hybrid_base_plus_seats',
                    'purchased_seats' => 25,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
                'addon:collab' => [
                    'licensing_mode' => 'account_flat',
                    'purchased_seats' => null,
                    'grace_excess_seats' => 0,
                    'pool_epoch' => 1,
                    'state' => 'active',
                    'grace_ends_at' => null,
                ],
            ],
            features: [
                'crm.core.enabled' => true,
                'collab.core.enabled' => true,
                'construction.ks2_ks3.enabled' => true,
                'accounting.aifina_federation.enabled' => true,
            ],
            limits: [
                'crm.contacts.limit' => 500000,
                'org.companies.limit' => 25,
                'audit.retention.days' => 365,
            ],
            keyId: self::KEY_ID,
            secretKey: $secretKey,
            issuedAt: $issuedAt,
        );

        // Positive: compact (< 16 KiB) with 0 user lists even for 5,000 purchased seats.
        self::assertLessThan(16384, $signed['size_bytes']);
        self::assertArrayNotHasKey('users', $signed['payload']);
        self::assertArrayNotHasKey('assignments', $signed['payload']);
        self::assertSame(2, $signed['payload']['schema_version']);
        self::assertSame('2026-12-03T12:15:00Z', $signed['payload']['stale_until']);

        $verified = $signer->verifySnapshotJson(
            $signed['jcs_json'],
            [self::KEY_ID => bin2hex($publicKey)],
            $issuedAt->modify('+60 seconds'),
        );
        self::assertSame(5000, $verified['base_plan']['purchased_seats']);

        // Verify exact ADR-N39 custody_proof v2 canonical format & non-contiguous ordinal survival (seat #10 with purchased=5, grace=0).
        $baseAllocId = UuidV7::generate();
        $appAllocId = UuidV7::generate();
        self::assertSame(
            'seat_custody:v2:'.self::ACCOUNT_ID.':app:construction:'.self::USER_A.':'.$appAllocId.':9',
            Ed25519SnapshotSigner::canonicalCustodyMessage(self::ACCOUNT_ID, 'app:construction', self::USER_A, $appAllocId, 9),
        );

        $baseProof = $signer->signCustodyProof(self::ACCOUNT_ID, 'plan:base', self::USER_A, $baseAllocId, 12, $secretKey);
        $appProof = $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_A, $appAllocId, 9, $secretKey);
        self::assertSame(64, strlen($baseProof));
        self::assertSame(64, strlen($appProof));
        self::assertTrue($signer->verifyCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_A, $appAllocId, 9, $appProof, $publicKey));

        $seats = [
            self::USER_A.':plan:base' => $this->seatRecord(self::USER_A, 'plan:base', $baseAllocId, 10, 'active', 12, $baseProof),
            // Seat #10 remains valid even when purchased_seats = 5, grace_excess_seats = 0 (seats 1..5 released; ADR-N39).
            self::USER_A.':app:construction' => $this->seatRecord(self::USER_A, 'app:construction', $appAllocId, 10, 'active', 9, $appProof),
        ];

        $gate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: static fn (string $acc, string $uid, string $slot): ?array => $seats[$uid.':'.$slot] ?? null,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+120 seconds'),
        );

        $decision = $gate->requireAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', SignedTariffGate::INTENT_MUTATE);
        self::assertTrue($decision['allowed']);
        self::assertFalse($decision['is_read_only_degraded']);
        self::assertSame(10, $decision['seat_ordinal']);
        self::assertSame(9, $decision['pool_epoch']);
    }

    public function test_duplicate_json_key_in_snapshot_is_rejected_s02(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner();
        $issuedAt = new DateTimeImmutable('2026-12-03T12:00:00Z');
        $signed = $this->signStandardSnapshot($signer, $secretKey, $issuedAt);

        // Inject a duplicate key into the raw JSON document.
        $duplicateJson = preg_replace('/"policy_epoch":5/', '"policy_epoch":5,"policy_epoch":99', $signed['jcs_json'], 1);
        self::assertIsString($duplicateJson);

        try {
            $unexpected = $signer->verifySnapshotJson($duplicateJson, [self::KEY_ID => $publicKey], $issuedAt->modify('+10 seconds'));
            self::fail('Expected duplicate JSON key rejection in Ed25519SnapshotSigner, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.duplicate_json_key', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $gate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $duplicateJson,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+10 seconds'),
        );

        try {
            $unexpectedDecision = $gate->requireAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Expected duplicate JSON key rejection in SignedTariffGate, got: '.json_encode($unexpectedDecision));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.duplicate_json_key', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function test_stale_snapshot_past_15_minute_stale_until_fails_closed(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner();
        $issuedAt = new DateTimeImmutable('2026-12-03T12:00:00Z');
        $signed = $this->signStandardSnapshot($signer, $secretKey, $issuedAt);

        // At +899s (within stale_until = 900s), snapshot still verifies (stale=true after 300s TTL).
        $withinWindowGate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+899 seconds'),
        );
        $decision = $withinWindowGate->requireFeature(self::ACCOUNT_ID, 'crm.core.enabled');
        self::assertTrue($decision->allowed);
        self::assertTrue($decision->stale);

        // At +900s (now >= stale_until), fails closed with 503 entitlements.snapshot_stale.
        $expiredGate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+900 seconds'),
        );

        try {
            $unexpected = $expiredGate->requireAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Expected fail-closed 503 entitlements.snapshot_stale past stale_until, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.snapshot_stale', $problem->errorCode);
            self::assertSame(503, $problem->httpStatus());
        }
    }

    public function test_tampered_tenant_db_forged_seat_copied_proof_and_replayed_epoch_are_rejected(): void
    {
        $cpKeypair = sodium_crypto_sign_keypair();
        $cpSecret = sodium_crypto_sign_secretkey($cpKeypair);
        $cpPublic = sodium_crypto_sign_publickey($cpKeypair);

        $attackerKeypair = sodium_crypto_sign_keypair();
        $attackerSecret = sodium_crypto_sign_secretkey($attackerKeypair);

        $signer = new Ed25519SnapshotSigner();
        $issuedAt = new DateTimeImmutable('2026-12-03T12:00:00Z');
        $signed = $this->signStandardSnapshot($signer, $cpSecret, $issuedAt, appPoolEpoch: 5);

        $allocIdA = UuidV7::generate();
        $allocIdB = UuidV7::generate();
        $validProofA = $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_A, $allocIdA, 5, $cpSecret);
        $forgedProofB = $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_B, $allocIdB, 5, $attackerSecret);
        $staleEpochProofA = $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_A, $allocIdA, 4, $cpSecret);

        // Case 1: Forged 11th seat signed by attacker key.
        $forgedGate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $cpPublic],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot): ?array => $slot === 'app:construction'
                ? $this->seatRecord(self::USER_B, 'app:construction', $allocIdB, 11, 'active', 5, $forgedProofB)
                : null,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+30 seconds'),
        );
        try {
            $unexpected = $forgedGate->requireAppSeat(self::ACCOUNT_ID, self::USER_B, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Expected 403 entitlements.invalid_custody_proof for forged 11th seat, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_custody_proof', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // Case 2: Copied valid custody_proof from USER_A onto USER_B.
        $copiedGate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $cpPublic],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot): ?array => $slot === 'app:construction'
                ? $this->seatRecord(self::USER_B, 'app:construction', $allocIdA, 1, 'active', 5, $validProofA)
                : null,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+30 seconds'),
        );
        try {
            $unexpected = $copiedGate->requireAppSeat(self::ACCOUNT_ID, self::USER_B, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Expected 403 entitlements.invalid_custody_proof for copied custody_proof, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_custody_proof', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // Case 3 (ADR-N39 anti-replay): Replayed old revoked row from pool_epoch=4 against snapshot pool_epoch=5.
        $replayGate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $cpPublic],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: fn (string $acc, string $uid, string $slot): ?array => $slot === 'app:construction'
                ? $this->seatRecord(self::USER_A, 'app:construction', $allocIdA, 1, 'active', 4, $staleEpochProofA)
                : null,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+30 seconds'),
        );
        try {
            $unexpected = $replayGate->requireAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Expected 403 entitlements.invalid_custody_proof for replayed pool_epoch, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_custody_proof', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function test_adr_n39_over_quota_enforced_blocks_only_read_only_excess_and_keeps_active_writable(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $signer = new Ed25519SnapshotSigner();
        $issuedAt = new DateTimeImmutable('2026-12-03T12:00:00Z');
        $signed = $this->signStandardSnapshot($signer, $secretKey, $issuedAt, appSlotState: 'over_quota_enforced', appPoolEpoch: 6, graceExcess: 5);

        $baseA = UuidV7::generate();
        $baseB = UuidV7::generate();
        $appA = UuidV7::generate();
        $appB = UuidV7::generate();

        $seats = [
            self::USER_A.':plan:base' => $this->seatRecord(self::USER_A, 'plan:base', $baseA, 1, 'active', 2, $signer->signCustodyProof(self::ACCOUNT_ID, 'plan:base', self::USER_A, $baseA, 2, $secretKey)),
            self::USER_B.':plan:base' => $this->seatRecord(self::USER_B, 'plan:base', $baseB, 2, 'active', 2, $signer->signCustodyProof(self::ACCOUNT_ID, 'plan:base', self::USER_B, $baseB, 2, $secretKey)),
            self::USER_A.':app:construction' => $this->seatRecord(self::USER_A, 'app:construction', $appA, 1, 'active', 6, $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_A, $appA, 6, $secretKey)),
            self::USER_B.':app:construction' => $this->seatRecord(self::USER_B, 'app:construction', $appB, 6, 'read_only_excess', 6, $signer->signCustodyProof(self::ACCOUNT_ID, 'app:construction', self::USER_B, $appB, 6, $secretKey)),
        ];

        $gate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $publicKey],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: static fn (string $acc, string $uid, string $slot): ?array => $seats[$uid.':'.$slot] ?? null,
            clock: static fn (): DateTimeImmutable => $issuedAt->modify('+30 seconds'),
        );

        // Paid active user can both Read and Mutate under over_quota_enforced!
        $paidMutate = $gate->requireAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', SignedTariffGate::INTENT_MUTATE);
        self::assertTrue($paidMutate['allowed']);
        self::assertFalse($paidMutate['is_read_only_degraded']);

        // Excess user can Read (degraded), but Mutate is blocked with 403 entitlements.over_quota_read_only.
        $excessRead = $gate->requireAppSeat(self::ACCOUNT_ID, self::USER_B, 'app:construction', SignedTariffGate::INTENT_READ);
        self::assertTrue($excessRead['allowed']);
        self::assertTrue($excessRead['is_read_only_degraded']);

        try {
            $unexpected = $gate->requireAppSeat(self::ACCOUNT_ID, self::USER_B, 'app:construction', SignedTariffGate::INTENT_MUTATE);
            self::fail('Expected 403 entitlements.over_quota_read_only for read_only_excess user, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.over_quota_read_only', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function test_s04_tx0_post_runs_redis_warmup_and_confirm_lease_strictly_after_tx1_commit(): void
    {
        $events = [];
        $txLevel = 0;

        $repo = new class($events, $txLevel) implements AppSeatProjectionRepository {
            /** @var array<string, array<string, mixed>> */
            public array $assignments = [];
            /** @var array<string, array<string, mixed>> */
            public array $outbox = [];

            /** @param list<string> $events */
            public function __construct(public array &$events, public int &$txLevel) {}

            public function transaction(callable $callback): mixed
            {
                ++$this->txLevel;
                $this->events[] = 'tx1:begin';
                try {
                    $res = $callback();
                    $this->events[] = 'tx1:commit';

                    return $res;
                } finally {
                    --$this->txLevel;
                }
            }

            public function transactionLevel(): int
            {
                return $this->txLevel;
            }

            public function upsertPoolCap(array $cap): void
            {
                $this->events[] = 'tx1:upsert_cap';
            }

            public function findPoolCap(string $accountId, string $slotKey): ?array
            {
                return null;
            }

            public function findAllPoolCaps(string $accountId): array
            {
                return [];
            }

            public function findLiveAssignment(string $accountId, string $userId, string $slotKey): ?array
            {
                return $this->assignments[$userId.':'.$slotKey] ?? null;
            }

            public function findLiveAssignmentsForSlot(string $accountId, string $slotKey): array
            {
                return array_values($this->assignments);
            }

            public function upsertAssignment(array $assignment): void
            {
                $this->events[] = 'tx1:upsert_assignment';
                $this->assignments[$assignment['user_id'].':'.$assignment['slot_key']] = $assignment;
            }

            public function updateAssignmentProofAndStatus(string $accountId, string $cpAllocationId, string $status, int $poolEpoch, string $custodyProof, string $signingKid): void {}

            public function revokeAssignment(string $accountId, string $userId, string $slotKey, string $revokedAtIso8601): ?array
            {
                return null;
            }

            public function revokeAssignmentByAllocationId(string $accountId, string $cpAllocationId, string $revokedAtIso8601): void {}

            public function recordOutboxIntent(array $intent): void
            {
                $this->events[] = 'tx1:record_outbox';
                $this->outbox[$intent['operation_id']] = $intent;
            }

            public function findPendingOutboxIntents(string $accountId, int $limit = 100): array
            {
                return array_values($this->outbox);
            }

            public function markOutboxDispatched(string $accountId, string $operationId, string $dispatchedAtIso8601): void
            {
                $this->events[] = 'tx0_post:mark_outbox_dispatched';
            }
        };

        $keypair = sodium_crypto_sign_keypair();
        $proof = (new Ed25519SnapshotSigner())->signCustodyProof(
            self::ACCOUNT_ID,
            'app:construction',
            self::USER_A,
            '0194f3a0-0604-7000-8000-000000000101',
            2,
            sodium_crypto_sign_secretkey($keypair),
        );

        $coordinator = new TenantSeatCustodyCoordinator(
            projections: $repo,
            wireAssignSeat: static function (array $req) use (&$events, &$txLevel, $proof): array {
                self::assertSame(0, $txLevel, 'Wire assign must run strictly in Tx0.');
                $events[] = 'tx0:wire_assign';

                return [
                    'allocation' => [
                        'id' => '0194f3a0-0604-7000-8000-000000000101',
                        'account_id' => self::ACCOUNT_ID,
                        'slot_key' => 'app:construction',
                        'user_id' => self::USER_A,
                        'seat_ordinal' => 1,
                        'state' => 'reserved_lease',
                        'is_pinned' => false,
                        'pool_epoch' => 2,
                        'custody_proof' => $proof,
                        'signing_kid' => self::KEY_ID,
                        'assigned_by' => self::ACTOR_ID,
                        'created_at' => '2026-12-03T12:00:00Z',
                    ],
                    'pool' => [
                        'account_id' => self::ACCOUNT_ID,
                        'slot_key' => 'app:construction',
                        'edition_code' => 'standard',
                        'licensing_mode' => 'per_seat_subset',
                        'seat_dependency' => 'requires_base_seat',
                        'purchased_seats' => 10,
                        'assigned_seats' => 1,
                        'grace_excess_seats' => 0,
                        'pool_state' => 'active',
                        'grace_ends_at' => null,
                        'pool_epoch' => 2,
                    ],
                    'reissued_allocations' => [],
                ];
            },
            wireConfirmLease: static function (string $acc, string $allocId, string $opId) use (&$events, &$txLevel): array {
                self::assertSame(0, $txLevel, 'Wire confirmSeatLease must run strictly after Tx1 COMMIT (Tx0-post).');
                $events[] = 'tx0_post:wire_confirm_lease';

                return ['confirmed' => true];
            },
            redisWarmup: static function () use (&$events, &$txLevel): void {
                self::assertSame(0, $txLevel, 'Redis warm-up must run strictly after Tx1 COMMIT (Tx0-post).');
                $events[] = 'tx0_post:redis_warmup';
            },
        );

        $result = $coordinator->assignAppSeat(self::ACCOUNT_ID, self::USER_A, 'app:construction', self::ACTOR_ID);
        self::assertTrue($result['lease_confirmed']);

        $commitIndex = array_search('tx1:commit', $events, true);
        $redisIndex = array_search('tx0_post:redis_warmup', $events, true);
        $confirmIndex = array_search('tx0_post:wire_confirm_lease', $events, true);
        self::assertIsInt($commitIndex);
        self::assertIsInt($redisIndex);
        self::assertIsInt($confirmIndex);
        self::assertGreaterThan($commitIndex, $redisIndex);
        self::assertGreaterThan($commitIndex, $confirmIndex);
    }

    public function test_snapshot_push_fails_closed_when_epoch_or_account_proof_is_missing(): void
    {
        $pusher = new CentralTarifflerSnapshotPusher(
            (new ReflectionClass(WireClient::class))->newInstanceWithoutConstructor(),
        );

        try {
            (void) $pusher->pushSignedSnapshot(self::ACCOUNT_ID, '1', self::ACTOR_ID, 0, 1, '{"signature_ed25519":"abc"}');
            self::fail('A missing policy epoch was pushed.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_snapshot_epochs', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        try {
            (void) $pusher->pushSignedSnapshot(self::ACCOUNT_ID, '1', self::ACTOR_ID, 1, 0, '{}');
            self::fail('A snapshot with no account proof was pushed.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_tenant_binding', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $foreign = json_encode([
            'account_id' => self::USER_A,
            'policy_epoch' => 1,
            'signature_ed25519' => 'present',
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $pusher->pushSignedSnapshot(self::ACCOUNT_ID, '1', self::ACTOR_ID, 1, 0, $foreign);
            self::fail('A snapshot bound to another account was pushed.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_tenant_binding', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $unboundEpoch = json_encode([
            'account_id' => self::ACCOUNT_ID,
            'policy_epoch' => 2,
            'signature_ed25519' => 'present',
        ], JSON_THROW_ON_ERROR);
        try {
            (void) $pusher->pushSignedSnapshot(self::ACCOUNT_ID, '1', self::ACTOR_ID, 1, 0, $unboundEpoch);
            self::fail('A snapshot for a different epoch was pushed.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_tenant_binding', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function test_catalog_v2_and_tariffler_config_invariants(): void
    {
        $root = dirname(__DIR__, 5);
        $catalog = PgCatalogRepository::loadCatalogManifestFile($root.'/architecture/catalogs/tariff-catalog.v2.json');

        self::assertSame('2.0', $catalog['version']['schema_version']);
        $bySlot = [];
        foreach ($catalog['components'] as $comp) {
            $bySlot[$comp['slot_key']] = $comp;
        }
        self::assertArrayHasKey('plan:base', $bySlot);
        self::assertArrayHasKey('app:construction', $bySlot);
        self::assertArrayHasKey('app:construction_external', $bySlot);
        self::assertArrayHasKey('app:accounting', $bySlot);
        self::assertSame('hybrid_base_plus_seats', $bySlot['app:accounting']['licensing_mode']);
        self::assertSame('reserved_seam', $bySlot['app:accounting']['availability_status']);

        $tarifflerConfigPath = $root.'/apps/central/config/tariffler.php';
        $source = (string) file_get_contents($tarifflerConfigPath);
        self::assertStringContainsString("'connection' => 'control_plane'", $source);
        self::assertStringContainsString("'auto_load_migrations' => false", $source);
    }

    /**
     * @return array{payload: array<string, mixed>, jcs_json: string, payload_sha256: string, signature_ed25519: string, signature_hex: string, size_bytes: int}
     */
    private function signStandardSnapshot(
        Ed25519SnapshotSigner $signer,
        string $secretKey,
        DateTimeImmutable $issuedAt,
        string $appSlotState = 'active',
        int $appPoolEpoch = 5,
        int $graceExcess = 0,
    ): array {
        return $signer->signSnapshot(
            accountId: self::ACCOUNT_ID,
            incarnation: 1,
            snapshotRevision: 10,
            policyEpoch: 5,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'standard',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 2,
                'grace_ends_at' => null,
            ],
            slots: [
                'app:construction' => [
                    'licensing_mode' => 'per_seat_subset',
                    'purchased_seats' => 5,
                    'grace_excess_seats' => $graceExcess,
                    'pool_epoch' => $appPoolEpoch,
                    'state' => $appSlotState,
                    'grace_ends_at' => null,
                ],
            ],
            features: ['crm.core.enabled' => true, 'construction.ks2_ks3.enabled' => true],
            limits: ['crm.contacts.limit' => 100000],
            keyId: self::KEY_ID,
            secretKey: $secretKey,
            issuedAt: $issuedAt,
        );
    }

    /**
     * @return array{
     *     id: string,
     *     account_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     status: string,
     *     is_pinned: bool,
     *     custody_proof: string,
     *     signing_kid: string,
     *     pool_epoch: int,
     *     assigned_by: string,
     *     assigned_at: string,
     *     revoked_at: ?string,
     *     updated_at: string
     * }
     */
    private function seatRecord(
        string $userId,
        string $slotKey,
        string $allocationId,
        int $ordinal,
        string $status,
        int $poolEpoch,
        string $proof,
    ): array {
        return [
            'id' => UuidV7::generate(),
            'account_id' => self::ACCOUNT_ID,
            'cp_allocation_id' => $allocationId,
            'slot_key' => $slotKey,
            'user_id' => $userId,
            'seat_ordinal' => $ordinal,
            'status' => $status,
            'is_pinned' => false,
            'custody_proof' => $proof,
            'signing_kid' => self::KEY_ID,
            'pool_epoch' => $poolEpoch,
            'assigned_by' => self::ACTOR_ID,
            'assigned_at' => '2026-12-03T12:00:00Z',
            'revoked_at' => null,
            'updated_at' => '2026-12-03T12:00:00Z',
        ];
    }
}
