<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\DraftIntentReservationService;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\SiblingF3WriteAdmissionGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DraftIntentReservationServiceTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string DIR_ID = 'dir_01J00000000000000000000006';
    private const string USER_ID = '01940000-0000-7000-8000-0000000000aa';
    private const string ROLE_ID = '01940000-0000-7000-8000-0000000000bb';
    private const string OP_ID_1 = '01940000-0000-7000-8000-000000000030';
    private const string OP_ID_2 = '01940000-0000-7000-8000-000000000031';
    private const string ORIGIN = 'https://crm.example.test';
    private const string CSRF = 'csrf-c46-valid';
    private const string SEAT_ID = 'seat_acc_01';
    private const string INSTALLATION_ID = 'inst-cloud-01';
    private const string KID = 'c46-key-1';

    private string $seed;
    private string $publicKey;
    private ParitoneSiblingConfirmationV1 $codec;
    private JcsCanonicalizer $jcs;

    protected function setUp(): void
    {
        $this->seed = str_repeat(chr(17), 32);
        $this->publicKey = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed));
        $this->codec = new ParitoneSiblingConfirmationV1();
        $this->jcs = new JcsCanonicalizer();
    }

    #[Test]
    public function z288_follower_f2_and_event_without_delegation_create_zero_intents_and_outbox(): void
    {
        $store = new C46InMemoryReservationConnection();
        $outbox = [];
        $replay = [];

        $guard = $this->makeGuard(backgroundDelegationApproved: false);
        $svc = new DraftIntentReservationService($store, $guard, $this->jcs, $this->fixedClock());
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);

        // 1. Follower-only (event arrives while command is leader)
        $r1 = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'event', 'jti-fol-1', $outbox);
        self::assertFalse($r1['allowed']);
        self::assertSame('commerce.follower_cannot_reserve', $r1['error_code']);
        self::assertSame(0, count($store->intents));
        self::assertSame(0, count($store->links));
        self::assertSame(0, count($outbox));

        // 2. Request targeting F2 read-only profile
        $r2 = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'command', 'jti-f2-1', $outbox, targetProfile: 'f2_read');
        self::assertFalse($r2['allowed']);
        self::assertSame('sibling.f3_target_profile_forbidden', $r2['error_code']);
        self::assertSame(0, count($store->intents));
        self::assertSame(0, count($store->links));
        self::assertSame(0, count($outbox));

        // 3. Event mode without approved delegation
        $eventPayload = $this->withLeaderMode($payload, 'event', 'del_01J000000000000000000001');
        $eventRaw = $this->jcs->canonicalizeValue($eventPayload, true);
        $r3 = $this->callReserve($svc, $eventPayload, $eventRaw, $replay, 'event', 'event', 'jti-ev-nodel-1', $outbox, actorKind: 'service');
        self::assertFalse($r3['allowed']);
        self::assertSame('sibling.f3_background_delegation_forbidden', $r3['error_code']);
        self::assertSame(0, count($store->intents));
        self::assertSame(0, count($store->links));
        self::assertSame(0, count($outbox));
    }

    #[Test]
    public function z288_leader_reserves_once_and_replay_with_fresh_jti_returns_same_o4(): void
    {
        $store = new C46InMemoryReservationConnection();
        $outbox = [];
        $replay = [];

        $svc = new DraftIntentReservationService($store, $this->makeGuard(backgroundDelegationApproved: true), $this->jcs, $this->fixedClock());
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);

        // First arrival: command leader reserves o4 + basis link + 1 outbox message (34050 minor RUB).
        $r1 = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'command', 'jti-cmd-1', $outbox);
        self::assertTrue($r1['allowed']);
        self::assertTrue($r1['reserved']);
        self::assertSame('reserved', $r1['outcome']);
        self::assertSame(self::OP_ID_1, $r1['operation_id']);
        self::assertSame(1, count($store->intents));
        self::assertSame(1, count($store->links));
        self::assertSame(1, count($outbox));
        self::assertSame(0, $r1['effects']['dispatches_sent']);
        self::assertSame(0, $r1['effects']['drafts_created']);

        // Second arrival: follower event arrives after command.
        $rFollower = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'event', 'jti-fol-2', $outbox);
        self::assertFalse($rFollower['allowed']);
        self::assertSame(1, count($outbox));

        // Exact replay with fresh jti (and different operationId ignored for existing basis/k4/h4).
        $payloadReplay = $payload;
        $payloadReplay['attempt']['operationId'] = self::OP_ID_2;
        $rawReplay = $this->jcs->canonicalizeValue($payloadReplay, true);
        $r2 = $this->callReserve($svc, $payloadReplay, $rawReplay, $replay, 'command', 'command', 'jti-cmd-2', $outbox);
        self::assertTrue($r2['allowed']);
        self::assertFalse($r2['reserved']);
        self::assertSame('existing_attempt', $r2['outcome']);
        self::assertSame(self::OP_ID_1, $r2['operation_id']);
        self::assertSame(1, count($store->intents));
        self::assertSame(1, count($store->links));
        self::assertSame(1, count($outbox));
    }

    #[Test]
    public function z290_outbox_failure_rolls_back_all_rows_and_retry_requires_proven_absence(): void
    {
        $store = new C46InMemoryReservationConnection();
        $outbox = [];
        $replay = [];

        $svc = new DraftIntentReservationService($store, $this->makeGuard(), $this->jcs, $this->fixedClock());
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);

        // Fail inside outbox writer -> full rollback, 0 intents, 0 links, 0 outbox entries.
        try {
            $_ = $this->callReserve(
                $svc,
                $payload,
                $rawBody,
                $replay,
                'command',
                'command',
                'jti-rb-1',
                $outbox,
                failOutbox: true,
            );
            self::fail('Expected RuntimeException from outbox failure.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated outbox failure', $e->getMessage());
        }
        self::assertSame(0, count($store->intents));
        self::assertSame(0, count($store->links));
        self::assertSame(0, count($outbox));

        // Reserve cleanly, then move to uncertain (unknown outcome).
        $r1 = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'command', 'jti-ok-1', $outbox);
        self::assertTrue($r1['reserved']);
        $basisKey = (string) $r1['basis_key_sha256'];
        $attemptKey = (string) $r1['attempt_key'];
        $bodyDigest = (string) $r1['body_digest_sha256'];

        $m1 = $svc->transitionState(self::ACCOUNT_ID, self::COMPANY_A, $basisKey, self::OP_ID_1, 0, 'in_flight', 'in_flight');
        self::assertTrue($m1['updated']);
        self::assertSame(1, $m1['fence_token']);

        $m2 = $svc->transitionState(self::ACCOUNT_ID, self::COMPANY_A, $basisKey, self::OP_ID_1, 1, 'uncertain', 'unknown', 'network_timeout');
        self::assertTrue($m2['updated']);
        self::assertSame(2, $m2['fence_token']);

        // Retry without proof of absence must fail closed.
        try {
            $_ = $svc->authorizeRetryAfterProvenAbsence(
                self::ACCOUNT_ID,
                self::COMPANY_A,
                $basisKey,
                self::OP_ID_1,
                $attemptKey,
                $bodyDigest,
                2,
                null,
            );
            self::fail('Expected unproven retry to be refused.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('commerce.retry_absence_unproven', $e->errorCode);
        }

        // Stale fence token must fail even with absence proof.
        try {
            $_ = $svc->authorizeRetryAfterProvenAbsence(
                self::ACCOUNT_ID,
                self::COMPANY_A,
                $basisKey,
                self::OP_ID_1,
                $attemptKey,
                $bodyDigest,
                1,
                'aifina-absence-proof:001',
            );
            self::fail('Expected stale fence token retry to be refused.');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->errorInfo[0] ?? '');
        }

        // Proven absence + current fence token authorizes single retry with same o4, k4, h4.
        $retry = $svc->authorizeRetryAfterProvenAbsence(
            self::ACCOUNT_ID,
            self::COMPANY_A,
            $basisKey,
            self::OP_ID_1,
            $attemptKey,
            $bodyDigest,
            2,
            'aifina-absence-proof:001',
        );
        self::assertTrue($retry['authorized']);
        self::assertSame(3, $retry['fence_token']);
        self::assertSame(self::OP_ID_1, $retry['operation_id']);
        self::assertSame($attemptKey, $retry['attempt_key']);
        self::assertSame($bodyDigest, $retry['body_digest_sha256']);
        self::assertSame('pending', $retry['delivery_state']);
        self::assertSame('ready', $retry['link_state']);
    }

    #[Test]
    public function z291_tampered_body_and_rev5_conflict_while_p4_reserves_separately(): void
    {
        $store = new C46InMemoryReservationConnection();
        $outbox = [];
        $replay = [];

        $svc = new DraftIntentReservationService($store, $this->makeGuard(), $this->jcs, $this->fixedClock());
        $payload = $this->loadZ287Payload();
        $rawBody = $this->jcs->canonicalizeValue($payload, true);

        $r1 = $this->callReserve($svc, $payload, $rawBody, $replay, 'command', 'command', 'jti-orig-1', $outbox);
        self::assertTrue($r1['reserved']);
        $basisKey = (string) $r1['basis_key_sha256'];
        $origGross = $store->intents[$basisKey]['total_gross_minor'];
        self::assertSame(34050, $origGross);

        // Tamper line 2 from 24050 to 23550 and gross from 34050 to 33550 with the SAME k4.
        $tampered = $this->loadZ291TamperedPayload();
        $tamperedRaw = $this->jcs->canonicalizeValue($tampered, true);
        $rTamper = $this->callReserve($svc, $tampered, $tamperedRaw, $replay, 'command', 'command', 'jti-tamp-1', $outbox);
        self::assertFalse($rTamper['allowed']);
        self::assertSame(409, $rTamper['status']);
        self::assertSame('commerce.draft_payload_digest_conflict', $rTamper['error_code']);
        self::assertSame(34050, $store->intents[$basisKey]['total_gross_minor']);
        self::assertSame(1, count($outbox));

        // Revision 5 on occupied P3 basis must conflict and preserve revision 4.
        $rev5 = $this->loadZ291Rev5Payload();
        $rev5Raw = $this->jcs->canonicalizeValue($rev5, true);
        $rRev5 = $this->callReserve($svc, $rev5, $rev5Raw, $replay, 'command', 'command', 'jti-rev5-1', $outbox);
        self::assertFalse($rRev5['allowed']);
        self::assertSame(409, $rRev5['status']);
        self::assertSame('commerce.draft_basis_revision_conflict', $rRev5['error_code']);
        self::assertSame('compare_revisions_and_confirm', $rRev5['recovery']['action']);
        self::assertSame(4, $store->intents[$basisKey]['snapshot_revision']);
        self::assertSame(1, count($outbox));

        // Separate basis Y for P4 reserves its own independent intent and outbox record.
        $p4 = $this->loadExampleVector('positive', 'Z291_distinct_basis_Y_P4');
        $p4Raw = $this->jcs->canonicalizeValue($p4, true);
        $rP4 = $this->callReserve($svc, $p4, $p4Raw, $replay, 'command', 'command', 'jti-p4-1', $outbox);
        self::assertTrue($rP4['allowed']);
        self::assertTrue($rP4['reserved']);
        self::assertSame((string) $p4['attempt']['operationId'], $rP4['operation_id']);
        self::assertSame(2, count($store->intents));
        self::assertSame(2, count($store->links));
        self::assertSame(2, count($outbox));
    }

    #[Test]
    public function z288_event_leader_with_delegation_reserves_once_and_command_follower_creates_zero_rows(): void
    {
        $store = new C46InMemoryReservationConnection();
        $outbox = [];
        $replay = [];

        $svc = new DraftIntentReservationService($store, $this->makeGuard(backgroundDelegationApproved: true), $this->jcs, $this->fixedClock());
        $eventPayload = $this->loadExampleVector('positive', 'Z288_event_leader_with_delegation');
        $eventRaw = $this->jcs->canonicalizeValue($eventPayload, true);

        // Follower command arrives FIRST -> 0 intents, 0 links, 0 outbox.
        $rFollowerFirst = $this->callReserve($svc, $eventPayload, $eventRaw, $replay, 'event', 'command', 'jti-ev-fol-1', $outbox);
        self::assertFalse($rFollowerFirst['allowed']);
        self::assertSame('commerce.follower_cannot_reserve', $rFollowerFirst['error_code']);
        self::assertSame(0, count($store->intents));
        self::assertSame(0, count($store->links));
        self::assertSame(0, count($outbox));

        // Event leader arrives WITH approved delegation -> 1 intent, 1 link, 1 outbox.
        $rLeader = $this->callReserve($svc, $eventPayload, $eventRaw, $replay, 'event', 'event', 'jti-ev-lead-1', $outbox, actorKind: 'service');
        self::assertTrue($rLeader['allowed']);
        self::assertTrue($rLeader['reserved']);
        self::assertSame((string) $eventPayload['attempt']['operationId'], $rLeader['operation_id']);
        self::assertSame(1, count($store->intents));
        self::assertSame(1, count($store->links));
        self::assertSame(1, count($outbox));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, array{expires_at_ms: int, method: string, target: string}> $replay
     * @param list<array<string, mixed>> $outbox
     * @return array<string, mixed>
     */
    private function callReserve(
        DraftIntentReservationService $svc,
        array $payload,
        string $rawBody,
        array &$replay,
        string $configuredLeaderMode,
        string $incomingRole,
        string $jti,
        array &$outbox,
        string $targetProfile = SiblingF3WriteAdmissionGuard::PROFILE_F3,
        string $actorKind = 'human',
        bool $failOutbox = false,
    ): array {
        return $svc->reserve(
            method: 'POST',
            path: $this->draftPath(),
            headers: $this->validHeaders(),
            rawBody: $rawBody,
            sessionId: 'sess-c46',
            expectedCsrfToken: self::CSRF,
            ctx: $this->makeContext(),
            targetProfile: $targetProfile,
            confirmationToken: $this->signToken($payload, $rawBody, $jti, $actorKind),
            verifyingKeysByKid: [self::KID => $this->publicKey],
            nowUnix: self::NOW,
            grantedCapabilities: ['doc.primary.draft'],
            visibleDirectionIds: [self::DIR_ID],
            seatAllocationId: self::SEAT_ID,
            seatAccessMode: 'read_write',
            seatReadOnlyOverQuota: false,
            aifinaLeaseConfirmed: true,
            currentAifinaPolicyEpoch: 7,
            currentMappingVersion: 3,
            currentAssignmentEpoch: 1,
            currentAppSeatEpoch: 6,
            expectedAppSeatEpoch: 6,
            roleEpoch: 2,
            appGrantEpoch: 1,
            replayStore: $replay,
            configuredLeaderMode: $configuredLeaderMode,
            incomingRole: $incomingRole,
            installationId: self::INSTALLATION_ID,
            outboxWriter: static function (array $event) use (&$outbox, $failOutbox): void {
                if ($failOutbox) {
                    throw new RuntimeException('simulated outbox failure');
                }
                $outbox[] = $event;
            },
        );
    }

    private function makeGuard(bool $backgroundDelegationApproved = false): SiblingF3WriteAdmissionGuard
    {
        return new SiblingF3WriteAdmissionGuard(
            allowedOrigins: [self::ORIGIN],
            enabled: true,
            backgroundDelegationApproved: $backgroundDelegationApproved,
            expectedInstallationId: self::INSTALLATION_ID,
        );
    }

    private function draftPath(): string
    {
        return '/api/v1/seams/sibling/deals/'.self::DEAL_ID.'/invoices/draft-v2';
    }

    /**
     * @return array<string, string>
     */
    private function validHeaders(): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Sec-Fetch-Site' => 'same-origin',
            'X-CSRF-Token' => self::CSRF,
            'Content-Type' => 'application/json',
        ];
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A],
            actorUserId: SdkUuidV7::fromString(self::USER_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(self::OP_ID_1),
            idempotencyKey: 'idem-'.self::OP_ID_1,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );
    }

    /**
     * @return Closure(): DateTimeImmutable
     */
    private function fixedClock(): Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-26T18:00:00Z', new DateTimeZone('UTC'));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadZ287Payload(): array
    {
        return $this->loadExampleVector('positive', 'Z287_command_X_rev4_P3');
    }

    /**
     * @return array<string, mixed>
     */
    private function loadZ291TamperedPayload(): array
    {
        $entry = $this->loadExampleVector('semantic_conflicts', 'CONFLICT_Z291_mutated_line2_23550');
        /** @var array<string, mixed> $payload */
        $payload = $entry['payload'];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadZ291Rev5Payload(): array
    {
        $entry = $this->loadExampleVector('semantic_conflicts', 'CONFLICT_Z291_rev5_same_basis_B');
        /** @var array<string, mixed> $payload */
        $payload = $entry['payload'];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadExampleVector(string $section, string $key): array
    {
        $path = dirname(__DIR__, 5).'/contracts/crm/aifina/commerce-invoice-draft.v2.examples.json';
        $json = file_get_contents($path);
        self::assertIsString($json);
        /** @var array<string, array<string, array<string, mixed>>> $examples */
        $examples = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        return $examples[$section][$key];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withLeaderMode(array $payload, string $mode, ?string $delegationRef): array
    {
        $payload['attempt']['leaderMode'] = $mode;
        $payload['attempt']['delegationRef'] = $delegationRef;

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function signToken(array $payload, string $rawBody, string $jti, string $actorKind = 'human'): string
    {
        /** @var array<string, mixed> $attempt */
        $attempt = $payload['attempt'];

        return $this->codec->sign($this->seed, self::KID, [
            'iss' => ParitoneSiblingConfirmationV1::DEFAULT_ISSUER,
            'aud' => ParitoneSiblingConfirmationV1::DEFAULT_AUDIENCE,
            'jti' => $jti,
            'iat' => self::NOW,
            'exp' => self::NOW + 30,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'subject_id' => self::USER_ID,
            'active_role_id' => self::ROLE_ID,
            'actor_kind' => $actorKind,
            'sibling_policy_epoch' => 4,
            'aifina_policy_epoch' => 7,
            'request_binding' => [
                'profile' => SiblingF3WriteAdmissionGuard::PROFILE_F3,
                'method' => 'POST',
                'operation' => SiblingF3WriteAdmissionGuard::OPERATION_CREATE_DRAFT,
                'target' => $this->draftPath(),
                'body_sha256' => hash('sha256', $rawBody),
                'basis_key_sha256' => $payload['basisKeySha256'],
                'attempt_key' => $attempt['attemptKey'],
                'body_digest_sha256' => $attempt['bodyDigestSha256'],
                'snapshot_revision' => $attempt['snapshotRevision'],
                'leader_mode' => $attempt['leaderMode'],
                'delegation_ref' => $attempt['delegationRef'],
                'mapping_version' => 3,
                'assignment_epoch' => 1,
                'seat_allocation_id' => self::SEAT_ID,
                'seat_epoch' => 6,
            ],
        ]);
    }
}

/**
 * Minimal transactional in-memory double of the 3 C46 PostgreSQL RPCs for fast unit tests.
 * Real PostgreSQL 19.0 verification runs separately in `proof/C46/verify_c46_pg19.php`.
 */
final class C46InMemoryReservationConnection extends Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $intents = [];

    /** @var array<string, array<string, mixed>> */
    public array $links = [];

    private int $seq = 0;

    public function __construct()
    {
        parent::__construct(static fn (): \PDO => throw new RuntimeException('In-memory test double does not use PDO.'));
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        $savedIntents = $this->intents;
        $savedLinks = $this->links;
        $savedSeq = $this->seq;
        try {
            return $callback($this);
        } catch (\Throwable $e) {
            $this->intents = $savedIntents;
            $this->links = $savedLinks;
            $this->seq = $savedSeq;
            throw $e;
        }
    }

    /**
     * @param array<int, mixed> $bindings
     * @param array<int|string, mixed> $fetchUsing
     * @return list<array<string, mixed>>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        if (str_contains($query, 'aifina_reserve_draft_intent_v2')) {
            $intentId = (string) $bindings[0];
            $linkId = (string) $bindings[1];
            $basisKey = (string) $bindings[12];
            $opId = (string) $bindings[13];
            $attemptKey = (string) $bindings[14];
            $bodyDigest = (string) $bindings[15];
            $rev = (int) $bindings[16];
            $gross = (int) $bindings[23];

            if (isset($this->intents[$basisKey])) {
                $existing = $this->intents[$basisKey];
                if ($existing['attempt_key'] === $attemptKey && $existing['body_digest_sha256'] === $bodyDigest && $existing['snapshot_revision'] === $rev) {
                    return [[
                        'reserved' => false,
                        'outcome' => 'existing_attempt',
                        'intent_id' => $existing['intent_id'],
                        'link_id' => $this->links[$basisKey]['link_id'] ?? null,
                        'operation_id' => $existing['operation_id'],
                        'attempt_key' => $existing['attempt_key'],
                        'body_digest_sha256' => $existing['body_digest_sha256'],
                        'snapshot_revision' => $existing['snapshot_revision'],
                        'delivery_state' => $existing['delivery_state'],
                        'link_state' => $this->links[$basisKey]['link_state'] ?? 'ready',
                        'fence_token' => $existing['fence_token'],
                        'target_doc_id' => null,
                        'cursor_seq' => $existing['cursor_seq'],
                    ]];
                }
                if ($existing['attempt_key'] === $attemptKey && $existing['body_digest_sha256'] !== $bodyDigest) {
                    throw $this->pgError('23505', 'C46 payload digest conflict for attempt_key');
                }
                throw $this->pgError('23505', 'C46 occupied basis revision conflict');
            }

            $cursor = ++$this->seq;
            $this->links[$basisKey] = ['link_id' => $linkId, 'link_state' => 'ready'];
            $this->intents[$basisKey] = [
                'intent_id' => $intentId,
                'operation_id' => $opId,
                'attempt_key' => $attemptKey,
                'body_digest_sha256' => $bodyDigest,
                'snapshot_revision' => $rev,
                'delivery_state' => 'pending',
                'fence_token' => 0,
                'total_gross_minor' => $gross,
                'cursor_seq' => $cursor,
            ];

            return [[
                'reserved' => true,
                'outcome' => 'reserved',
                'intent_id' => $intentId,
                'link_id' => $linkId,
                'operation_id' => $opId,
                'attempt_key' => $attemptKey,
                'body_digest_sha256' => $bodyDigest,
                'snapshot_revision' => $rev,
                'delivery_state' => 'pending',
                'link_state' => 'ready',
                'fence_token' => 0,
                'target_doc_id' => null,
                'cursor_seq' => $cursor,
            ]];
        }

        if (str_contains($query, 'aifina_mark_draft_intent_state_v2')) {
            $basisKey = (string) $bindings[2];
            $expectedFence = (int) $bindings[4];
            $nextDelivery = (string) $bindings[5];
            $nextLink = (string) $bindings[6];
            if (! isset($this->intents[$basisKey]) || $this->intents[$basisKey]['fence_token'] !== $expectedFence) {
                return [['updated' => false, 'fence_token' => null, 'delivery_state' => null, 'link_state' => null]];
            }
            $this->intents[$basisKey]['fence_token'] = $expectedFence + 1;
            $this->intents[$basisKey]['delivery_state'] = $nextDelivery;
            $this->links[$basisKey]['link_state'] = $nextLink;

            return [[
                'updated' => true,
                'fence_token' => $expectedFence + 1,
                'delivery_state' => $nextDelivery,
                'link_state' => $nextLink,
            ]];
        }

        if (str_contains($query, 'aifina_authorize_draft_retry_v2')) {
            $basisKey = (string) $bindings[2];
            $opId = (string) $bindings[3];
            $attemptKey = (string) $bindings[4];
            $bodyDigest = (string) $bindings[5];
            $expectedFence = (int) $bindings[6];
            $existing = $this->intents[$basisKey] ?? null;
            if ($existing === null) {
                throw $this->pgError('P0002', 'C46 intent not found');
            }
            if ($existing['fence_token'] !== $expectedFence) {
                throw $this->pgError('40001', 'C46 stale fence_token');
            }
            if ($existing['attempt_key'] !== $attemptKey || $existing['body_digest_sha256'] !== $bodyDigest) {
                throw $this->pgError('23505', 'C46 retry must preserve original attempt_key and body_digest_sha256');
            }
            $this->intents[$basisKey]['fence_token'] = $expectedFence + 1;
            $this->intents[$basisKey]['delivery_state'] = 'pending';
            $this->links[$basisKey]['link_state'] = 'ready';

            return [[
                'authorized' => true,
                'fence_token' => $expectedFence + 1,
                'operation_id' => $opId,
                'attempt_key' => $attemptKey,
                'body_digest_sha256' => $bodyDigest,
                'delivery_state' => 'pending',
                'link_state' => 'ready',
            ]];
        }

        return [];
    }

    private function pgError(string $sqlState, string $message): QueryException
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = [$sqlState, 7, $message];

        return new QueryException('pgsql', 'SELECT', [], $pdo);
    }
}
