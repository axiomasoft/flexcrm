<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\DealSettlementProjectionApplier;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C62c regression suite (`Z299`, `Z301`, `Z303`):
 * - Cross-build purge of revoked rows from BOTH active (`published`) and in-progress (`staging`) copies.
 * - Persistent tombstone anti-resurrection guard on rebuild until a strictly newer authz epoch.
 * - Derived total clearing (`complete=false`, `totalsByCurrency=null`) immediately upon revocation or TTL expiry.
 * - Revocation delivery loss during display & before switchover via `SiblingSsoDelegationService::revokeSessions()`.
 * - Out-of-order `r12` after `r13` rejection and company switch `A -> B -> A` isolation (`Z299`).
 * - Binding to `mappingVersion`, `assignmentEpoch`, `appGrantEpoch`, TTL `T`, and both source/consumer generations.
 * - Measured purge latency (`purgeDurationUs`, `purgeDurationMs`).
 *
 * Explicit neighbor stubs:
 * - `InMemoryRevocationPurgeConnection` simulates PostgreSQL 19 `integration.aifina_projection_*`
 *   routines (including tombstones, monotonic revocation floor, TTL `T`, and atomic swap row purge).
 * - `InstalledAppRepository`, `SiblingTokenIssuer`, `TariffGatePort`, Redis epoch closures, and
 *   failing `revocationWebhookSender` are local stubs representing neighboring services.
 * - Real PostgreSQL 19 DDL, `FORCE RLS`, `S08` tenant binding, `downTenant`, and measured SQL purge
 *   duration are verified separately in `proof/C62c/verify_c62c_pg19.php`.
 */
final class DealSettlementProjectionPurgeC62cTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string COMPANY_B = '01940000-0000-7000-8000-000000000003';
    private const string ACTOR_ID = '01940000-0000-7000-8000-000000000010';
    private const string ROLE_ID = '01940000-0000-7000-8000-000000000011';
    private const string APP_ID = '01940000-0000-7000-8000-000000000099';
    private const string TENANT_ID = 'ten_01J00000000000000000000001';
    private const string ORG_ID = 'org_01J00000000000000000000001';
    private const string SUB_ID = 'sub_01J9Z8K4M2N6P8Q0R2S4T6V001';
    private const string DEAL_UUID = '01940000-0000-7000-8000-000000000012';
    private const string INV_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string INV_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string BUILD_1 = '01940000-0000-7000-8000-00000000c001';
    private const string BUILD_2 = '01940000-0000-7000-8000-00000000c002';
    private const string BUILD_3 = '01940000-0000-7000-8000-00000000c003';
    private const string BUILD_4 = '01940000-0000-7000-8000-00000000c004';
    private const string BUILD_5 = '01940000-0000-7000-8000-00000000c005';
    private const string DIGEST_DEL = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';

    #[Test]
    public function z303_hidden_row_purged_from_active_and_staging_copies_and_cannot_resurrect_on_rebuild(): void
    {
        $now = new DateTimeImmutable('2026-12-16T09:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryRevocationPurgeConnection();
        $applier = new DealSettlementProjectionApplier($conn, clock: static fn (): DateTimeImmutable => $now);
        $scope = $this->baseScope(expiresAtUtc: '2026-12-16T09:05:00Z');

        // Active published copy BUILD_1 at r13: a paid=500000 due=500000, b due=250000 -> D due=750000
        $_ = $applier->beginStagingBuild(self::BUILD_1, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 120), $scope, self::BUILD_1);
        $pub = $applier->verifyAndPublishBuildStrict(self::BUILD_1, $this->liveScope($scope), [$this->rowR13A(), $this->rowB('r13')], 'r13', true);
        self::assertSame('published', $pub['state']);
        self::assertSame('750000', $pub['totalsByCurrency'][0]['due']['minor']);

        // In-progress staging copy BUILD_2 also contains row b
        $_ = $applier->beginStagingBuild(self::BUILD_2, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 121), $scope, self::BUILD_2);

        // Revoke access to row b -> purges from BOTH BUILD_1 (published) and BUILD_2 (staging)
        $purge = $applier->purgeRevokedRow(
            scope: $scope,
            rowKey: $this->rowKey(self::INV_B),
            dealUuid: self::DEAL_UUID,
            invoiceId: self::INV_B,
            currency: 'RUB',
            revocationEventId: 'evt_tomb_b_0001',
            reasonCode: 'TOMBSTONE_ACCESS_REVOKED',
            appGrantEpoch: 1,
        );
        self::assertSame(2, $purge['purgedBuilds']);
        self::assertSame(2, $purge['purgedRows']);
        self::assertTrue($purge['derivedTotalsCleared']);
        self::assertGreaterThanOrEqual(0, $purge['purgeDurationUs']);
        self::assertSame('settlement.snapshot.v2', $purge['rollbackSupportedTo']);

        self::assertArrayNotHasKey($this->rowKey(self::INV_B), $conn->rows[self::BUILD_1]);
        self::assertArrayNotHasKey($this->rowKey(self::INV_B), $conn->rows[self::BUILD_2]);
        self::assertTrue((bool) $conn->builds[self::BUILD_1]['derived_totals_cleared']);
        self::assertTrue((bool) $conn->builds[self::BUILD_2]['derived_totals_cleared']);

        // Derived total across D is immediately withdrawn
        $afterPurge = $applier->readProjection($this->liveScope($scope), $now->getTimestamp() + 10, true);
        self::assertFalse($afterPurge['summaryVisible']);
        self::assertSame('incomplete', $afterPurge['status']);
        self::assertNull($afterPurge['totalsByCurrency']);
        self::assertCount(1, $afterPurge['rows']);
        self::assertSame(self::INV_A, $afterPurge['rows'][0]['invoiceId']);

        // Rebuild BUILD_3 at SAME epoch trying to sneak hidden row b back -> MUST fail (anti-resurrection!)
        $_ = $applier->beginStagingBuild(self::BUILD_3, $scope);
        $this->expectProblem(
            409,
            'aifina.subscription.reconciliation_required',
            fn () => $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 130), $scope, self::BUILD_3),
        );
        self::assertSame([], $conn->rows[self::BUILD_3] ?? []);

        // Rebuild BUILD_4 at SAME epoch containing ONLY visible row a -> succeeds, b remains absent
        $_ = $applier->beginStagingBuild(self::BUILD_4, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A()], 131), $scope, self::BUILD_4);
        $pubOnlyA = $applier->verifyAndPublishBuildStrict(self::BUILD_4, $this->liveScope($scope), [$this->rowR13A()], 'r13', true);
        self::assertSame('published', $pubOnlyA['state']);
        self::assertSame([], $conn->rows[self::BUILD_1] ?? [], 'Replaced published build rows must be purged on atomic swap');
        self::assertSame('500000', $pubOnlyA['totalsByCurrency'][0]['due']['minor']);
        self::assertArrayNotHasKey($this->rowKey(self::INV_B), $conn->rows[self::BUILD_4]);

        // Re-admit on strictly newer policyEpoch=4 & permissionVersion=4 -> fresh rebuild may include b again
        $reAdmitScope = $this->baseScope(policyEpoch: 4, permissionVersion: 4, expiresAtUtc: '2026-12-16T09:10:00Z');
        $_ = $applier->beginStagingBuild(self::BUILD_5, $reAdmitScope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($reAdmitScope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 140), $reAdmitScope, self::BUILD_5);
        $pubRestored = $applier->verifyAndPublishBuildStrict(self::BUILD_5, $this->liveScope($reAdmitScope), [$this->rowR13A(), $this->rowB('r13')], 'r13', true);
        self::assertSame('750000', $pubRestored['totalsByCurrency'][0]['due']['minor']);

        // Confirm tombstone state inspection omits tokens/secrets
        $revState = $applier->readRevocationState($scope);
        self::assertCount(1, $revState['tombstones']);
        self::assertSame($this->rowKey(self::INV_B), $revState['tombstones'][0]['rowKey']);
    }

    #[Test]
    public function revocation_webhook_delivery_loss_closes_serving_purges_active_and_staging_and_blocks_switchover(): void
    {
        $now = new DateTimeImmutable('2026-12-16T09:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryRevocationPurgeConnection();
        $applier = new DealSettlementProjectionApplier($conn, clock: static fn (): DateTimeImmutable => $now);
        $scope = $this->baseScope(appGrantEpoch: 1, expiresAtUtc: '2026-12-16T09:05:00Z');

        // Active published BUILD_1 + complete staging BUILD_2 awaiting switchover
        $_ = $applier->beginStagingBuild(self::BUILD_1, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 120), $scope, self::BUILD_1);
        $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_1, $this->liveScope($scope), [$this->rowR13A(), $this->rowB('r13')], 'r13', true);

        $_ = $applier->beginStagingBuild(self::BUILD_2, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope, 'r13', [$this->rowR13A(), $this->rowB('r13')], 125), $scope, self::BUILD_2);

        $grantEpochs = [SiblingSsoDelegationService::appGrantEpochRedisKey(self::ACCOUNT_ID, self::APP_ID) => 1];
        $purgedResult = null;
        $sso = $this->makeSsoService(
            grantEpochs: $grantEpochs,
            now: $now,
            webhookSender: static function (): array {
                // Simulate lost revocation webhook delivery during display & before switchover
                throw new RuntimeException('network timeout: revocation webhook delivery lost');
            },
            projectionPurger: static function (ExternalSessionRevokedV1 $event) use ($applier, $scope, &$purgedResult): void {
                $purgedResult = $applier->purgeRevokedScope(
                    scope: $scope,
                    revocationEventId: $event->eventId,
                    reasonCode: $event->reasonCode,
                    minPolicyEpoch: $event->policyEpoch,
                    minPermissionVersion: (int) $scope['permissionVersion'],
                    minMappingVersion: (int) $scope['mappingVersion'],
                    minAssignmentEpoch: (int) $scope['assignmentEpoch'],
                    minAppGrantEpoch: $event->appGrantEpoch ?? 2,
                );
            },
        );

        $ctx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_A],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['app:accounting'],
            policyEpoch: 3,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-c62c-1',
            traceparent: '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
            callerCell: 'crm',
        );

        $revRes = $sso->revokeSessions(
            ctx: $ctx,
            appSlug: 'aifina',
            subjectUserId: self::ACTOR_ID,
            reasonCode: 'role_revoked',
            minValidAppSeatEpoch: 1,
            minValidRoleEpoch: 2,
            revEpoch: 1,
            mappingVersion: 3,
            assignmentEpoch: 7,
            seatEpoch: 1,
            companyId: self::COMPANY_A,
            activeRoleId: self::ROLE_ID,
        );

        // Delivery was LOST, yet local epoch bumped & both active+staging projections purged immediately
        self::assertFalse($revRes['delivered']);
        self::assertFalse($revRes['applied']);
        self::assertTrue($revRes['needs_reconciliation']);
        self::assertSame('delivery_uncertain', $revRes['state']);
        self::assertSame(2, $revRes['new_app_grant_epoch']);
        self::assertIsArray($purgedResult);
        self::assertSame(2, $purgedResult['purgedBuilds']);
        self::assertSame(4, $purgedResult['purgedRows']);
        self::assertSame([], $conn->rows[self::BUILD_1] ?? []);
        self::assertSame([], $conn->rows[self::BUILD_2] ?? []);
        self::assertSame('purged', $conn->builds[self::BUILD_1]['revocation_state']);
        self::assertSame('purged', $conn->builds[self::BUILD_2]['revocation_state']);
        self::assertTrue((bool) $conn->builds[self::BUILD_1]['cursor_stopped']);
        self::assertTrue((bool) $conn->builds[self::BUILD_2]['cursor_stopped']);

        // Resume process and inspect old serving with BOTH stale epoch (1) and live epoch (2)
        $staleRead = $applier->readProjection($this->liveScope($scope), $now->getTimestamp() + 5, true);
        self::assertFalse($staleRead['summaryVisible']);
        self::assertSame('revoked', $staleRead['status']);
        self::assertNull($staleRead['totalsByCurrency']);
        self::assertSame([], $staleRead['rows']);

        $liveRead = $applier->readProjection($this->liveScope($this->baseScope(appGrantEpoch: 2)), $now->getTimestamp() + 5, true);
        self::assertFalse($liveRead['summaryVisible']);
        self::assertSame('revoked', $liveRead['status']);
        self::assertSame([], $liveRead['rows']);

        // Attempt to switch over pre-revocation staging BUILD_2 -> rejected!
        $this->expectProblem(
            409,
            'aifina.subscription.reconciliation_required',
            fn () => $applier->verifyAndPublishBuildStrict(self::BUILD_2, $this->liveScope($scope), [$this->rowR13A(), $this->rowB('r13')], 'r13', true),
        );

        // Stale lower revocation replay must NOT downgrade floor 2 -> 1
        $replayedLower = $applier->purgeRevokedScope($scope, 'evt_old_rev_0001', 'stale_replay', 3, 3, 3, 7, 1);
        self::assertSame(2, $replayedLower['minValidAppGrantEpoch']);

        // Starting a new staging build below floor (appGrantEpoch=1) -> rejected
        $this->expectProblem(
            409,
            'aifina.subscription.stale_cursor',
            fn () => $applier->beginStagingBuild(self::BUILD_3, $scope),
        );
    }

    #[Test]
    public function z299_and_z301_reject_r12_after_r13_isolate_company_switch_expire_after_ttl_and_detect_drift(): void
    {
        $t0 = new DateTimeImmutable('2026-12-16T09:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryRevocationPurgeConnection();
        $applier = new DealSettlementProjectionApplier($conn, clock: static fn (): DateTimeImmutable => $t0);
        $scopeA = $this->baseScope(companyId: self::COMPANY_A, expiresAtUtc: '2026-12-16T09:01:00Z');

        // Publish r13 for firm A with TTL T = 60s
        $_ = $applier->beginStagingBuild(self::BUILD_1, $scopeA);
        $_ = $applier->applySnapshotPage($this->snapshotJson($scopeA, 'r13', [$this->rowR13A(), $this->rowB('r13')], 120), $scopeA, self::BUILD_1);
        $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_1, $this->liveScope($scopeA), [$this->rowR13A(), $this->rowB('r13')], 'r13', true);

        // Late r12 arrives after r13 -> rejected; a stays at paid=500000, due=500000
        $_ = $applier->beginStagingBuild(self::BUILD_2, $scopeA);
        $this->expectProblem(
            409,
            'aifina.subscription.stale_cursor',
            fn () => $applier->applySnapshotPage($this->snapshotJson($scopeA, 'r12', [$this->rowR12A(), $this->rowB('r12')], 110), $scopeA, self::BUILD_2),
        );
        $checkA = $applier->readProjection($this->liveScope($scopeA), $t0->getTimestamp() + 10, true);
        self::assertTrue($checkA['summaryVisible']);
        self::assertSame('500000', $checkA['rows'][0]['paid']['minor']);
        self::assertSame('500000', $checkA['rows'][0]['due']['minor']);

        // Switch firm A -> B: zero rows/totals even on frame 1
        $scopeB = $this->baseScope(companyId: self::COMPANY_B, expiresAtUtc: '2026-12-16T09:01:00Z');
        $frame1B = $applier->readProjection($this->liveScope($scopeB), $t0->getTimestamp() + 15, true);
        self::assertFalse($frame1B['summaryVisible']);
        self::assertSame([], $frame1B['rows']);
        self::assertNull($frame1B['totalsByCurrency']);

        // Wake up tab in firm A after TTL T (t0 + 61s) -> expired, zero rows, zero totals
        $afterT = $applier->readProjection($this->liveScope($scopeA), $t0->getTimestamp() + 61, true);
        self::assertFalse($afterT['summaryVisible']);
        self::assertSame('revoked', $afterT['status']);
        self::assertSame('projection_ttl_expired', $afterT['reason']);
        self::assertSame([], $afterT['rows']);
        self::assertNull($afterT['totalsByCurrency']);

        // Z301 offline 90s past TTL T=60s -> fail closed, no stale summary leak
        $offlineExpired = $applier->readProjection($this->liveScope($scopeA), $t0->getTimestamp() + 90, false);
        self::assertFalse($offlineExpired['summaryVisible']);
        self::assertSame('projection_ttl_expired', $offlineExpired['reason']);
        self::assertNull($offlineExpired['totalsByCurrency']);

        // Drift in mappingVersion / assignmentEpoch / appGrantEpoch / sourceDbWriterEpoch / consumerRestoreGeneration
        foreach ([
            ['mappingVersion' => 4],
            ['assignmentEpoch' => 8],
            ['appGrantEpoch' => 2],
            ['sourceDbWriterEpoch' => 2],
            ['consumerRestoreGeneration' => 2],
        ] as $drift) {
            $driftedScope = array_merge($this->liveScope($scopeA), $drift);
            $r = $applier->readProjection($driftedScope, $t0->getTimestamp() + 10, true);
            self::assertFalse($r['summaryVisible'], 'Drift must close reads: '.json_encode($drift));
            self::assertSame([], $r['rows']);
            self::assertNull($r['totalsByCurrency']);
        }
    }

    /**
     * @param array<string, int> $grantEpochs
     * @param Closure(ExternalSessionRevokedV1, OperationContext): array<string, mixed> $webhookSender
     * @param Closure(ExternalSessionRevokedV1, OperationContext): void $projectionPurger
     */
    private function makeSsoService(
        array &$grantEpochs,
        DateTimeImmutable $now,
        Closure $webhookSender,
        Closure $projectionPurger,
    ): SiblingSsoDelegationService {
        $app = new InstalledApp(
            id: self::APP_ID,
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axioma.aifina'),
            slug: 'aifina',
            deliveryTier: 'sibling_app',
            trustTier: 'first_party_sibling',
            tariffSlot: SiblingSsoDelegationService::TARIFF_SLOT_ACCOUNTING,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: ['placements' => []],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
        );

        $repo = new class ($app) implements InstalledAppRepository {
            public function __construct(private readonly InstalledApp $app) {}
            public function findBySlug(string $accountId, string $slug): ?InstalledApp { return $accountId === $this->app->accountId && $slug === $this->app->slug ? $this->app : null; }
            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp { return $accountId === $this->app->accountId && $appCode === $this->app->appCode->value ? $this->app : null; }
            public function listForAccount(string $accountId): array { return [$this->app]; }
            public function save(InstalledApp $app): void {}
            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };

        $issuer = new class implements SiblingTokenIssuer {
            public function issueLaunchToken(array $claims): string { return 'launch'; }
            public function verifyLaunchToken(string $token, string $expectedAudience, int $nowUnix): array { return []; }
            public function issueOboAccessToken(array $claims): string { return 'obo'; }
            public function verifyOboAccessToken(string $token, string $expectedAudience, int $nowUnix): array { return []; }
            public function keyId(): string { return 'kid_stub'; }
            public function publicKeyBase64(): string { return ''; }
        };

        $gate = new class implements TariffGatePort {
            public function withinRequest(Closure $work): mixed { return $work($this); }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool { return true; }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision { return new EntitlementDecision(true, 'ok', $minimumEpoch, 0, null); }
            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string { return null; }
        };

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: $issuer,
            tariffGate: $gate,
            grantEpochReader: static function (string $key) use (&$grantEpochs): int {
                return $grantEpochs[$key] ?? 1;
            },
            grantEpochIncrementer: static function (string $key) use (&$grantEpochs): int {
                $grantEpochs[$key] = ($grantEpochs[$key] ?? 1) + 1;

                return $grantEpochs[$key];
            },
            launchJtiStore: static function (): void {},
            launchJtiAtomicConsumer: static fn (): ?string => null,
            revocationWebhookSender: $webhookSender,
            clock: static fn (): DateTimeImmutable => $now,
            projectionRevocationPurger: $projectionPurger,
        );
    }

    /**
     * @param Closure(): mixed $fn
     */
    private function expectProblem(int $status, string $contractCode, Closure $fn): void
    {
        try {
            $_ = $fn();
            self::fail(sprintf('Expected DomainProblem %d %s', $status, $contractCode));
        } catch (DomainProblem $e) {
            self::assertSame($status, $e->httpStatus());
            self::assertSame($contractCode, $e->context['contractCode'] ?? null);
        }
    }

    /**
     * @return array{
     *   accountId: string,
     *   companyId: string,
     *   tenantId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   subscriptionId: string,
     *   subscriptionVersion: int,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   sourceOriginLineageId: string,
     *   sourceLineageId: string,
     *   sourceDbWriterEpoch: int,
     *   consumerRestoreGeneration: int,
     *   readerVersion: string,
     *   appGrantEpoch: int,
     *   expiresAtUtc: ?string
     * }
     */
    private function baseScope(
        string $companyId = self::COMPANY_A,
        int $policyEpoch = 3,
        int $permissionVersion = 3,
        int $appGrantEpoch = 1,
        ?string $expiresAtUtc = null,
    ): array {
        return [
            'accountId' => self::ACCOUNT_ID,
            'companyId' => $companyId,
            'tenantId' => self::TENANT_ID,
            'orgId' => self::ORG_ID,
            'externalSystem' => 'EXT_DEALS',
            'role' => 'sales_manager',
            'directionScope' => 'dir_01J00000000000000000000001',
            'subscriptionId' => self::SUB_ID,
            'subscriptionVersion' => 1,
            'policyEpoch' => $policyEpoch,
            'permissionVersion' => $permissionVersion,
            'mappingVersion' => 3,
            'assignmentEpoch' => 7,
            'sourceOriginLineageId' => 'lin_origin_001',
            'sourceLineageId' => 'lin_gen_001',
            'sourceDbWriterEpoch' => 1,
            'consumerRestoreGeneration' => 1,
            'readerVersion' => '1.0',
            'appGrantEpoch' => $appGrantEpoch,
            'expiresAtUtc' => $expiresAtUtc,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{
     *   accountId: string,
     *   companyId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   appGrantEpoch: int,
     *   sourceOriginLineageId: string,
     *   sourceLineageId: string,
     *   sourceDbWriterEpoch: int,
     *   consumerRestoreGeneration: int,
     *   hasDocPrimaryRead: bool,
     *   accessRevoked: bool
     * }
     */
    private function liveScope(array $scope, bool $hasRead = true): array
    {
        return [
            'accountId' => (string) $scope['accountId'],
            'companyId' => (string) $scope['companyId'],
            'orgId' => (string) $scope['orgId'],
            'externalSystem' => (string) $scope['externalSystem'],
            'role' => (string) $scope['role'],
            'directionScope' => (string) $scope['directionScope'],
            'policyEpoch' => (int) $scope['policyEpoch'],
            'permissionVersion' => (int) $scope['permissionVersion'],
            'mappingVersion' => (int) $scope['mappingVersion'],
            'assignmentEpoch' => (int) $scope['assignmentEpoch'],
            'appGrantEpoch' => (int) ($scope['appGrantEpoch'] ?? 1),
            'sourceOriginLineageId' => (string) $scope['sourceOriginLineageId'],
            'sourceLineageId' => (string) $scope['sourceLineageId'],
            'sourceDbWriterEpoch' => (int) $scope['sourceDbWriterEpoch'],
            'consumerRestoreGeneration' => (int) $scope['consumerRestoreGeneration'],
            'hasDocPrimaryRead' => $hasRead,
            'accessRevoked' => ! $hasRead,
        ];
    }

    private function rowKey(string $invoiceId, string $currency = 'RUB'): string
    {
        return sprintf('%s:%s:%s:%s', self::ORG_ID, self::DEAL_UUID, $invoiceId, $currency);
    }

    /** @return array<string, mixed> */
    private function rowR12A(): array
    {
        return $this->makeRow(self::INV_A, 'RUB', 'PARTIAL', 'r12', '1000000', '700000', '300000');
    }

    /** @return array<string, mixed> */
    private function rowR13A(): array
    {
        return $this->makeRow(self::INV_A, 'RUB', 'PARTIAL', 'r13', '1000000', '500000', '500000');
    }

    /** @return array<string, mixed> */
    private function rowB(string $ver): array
    {
        return $this->makeRow(self::INV_B, 'RUB', 'UNPAID', $ver, '250000', '0', '250000');
    }

    /** @return array<string, mixed> */
    private function makeRow(string $invoiceId, string $currency, string $state, string $ver, string $gross, string $paid, string $due): array
    {
        return [
            'rowKey' => $this->rowKey($invoiceId, $currency),
            'dealUuid' => self::DEAL_UUID,
            'invoiceId' => $invoiceId,
            'currency' => $currency,
            'documentStatus' => 'POSTED',
            'settlementState' => $state,
            'documentRevision' => '1',
            'settlementVersion' => $ver,
            'totalGross' => ['minor' => $gross, 'currency' => $currency],
            'paid' => ['minor' => $paid, 'currency' => $currency],
            'due' => ['minor' => $due, 'currency' => $currency],
            'openItemPresent' => true,
            'historyAvailable' => true,
            'discrepancyCode' => null,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $rows
     */
    private function snapshotJson(array $scope, string $ver, array $rows, int $commitSeq): string
    {
        $payload = [
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'envelopeKind' => 'subscription_snapshot_page',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
            'tenantId' => $scope['tenantId'],
            'orgId' => $scope['orgId'],
            'externalSystem' => $scope['externalSystem'],
            'role' => $scope['role'],
            'directionScope' => $scope['directionScope'],
            'subscriptionId' => $scope['subscriptionId'],
            'subscriptionVersion' => $scope['subscriptionVersion'],
            'policyEpoch' => $scope['policyEpoch'],
            'permissionVersion' => $scope['permissionVersion'],
            'mappingVersion' => $scope['mappingVersion'],
            'assignmentEpoch' => $scope['assignmentEpoch'],
            'sourceGeneration' => [
                'originLineageId' => $scope['sourceOriginLineageId'],
                'lineageId' => $scope['sourceLineageId'],
                'dbWriterEpoch' => $scope['sourceDbWriterEpoch'],
                'outsideRollbackSnapshot' => true,
            ],
            'consumerGeneration' => [
                'restoreGeneration' => $scope['consumerRestoreGeneration'],
                'outsideRollbackSnapshot' => true,
            ],
            'minReaderVersion' => '1.0',
            'readerVersion' => '1.0',
            'snapshotToken' => 'snap_'.$ver.'_0123456789abcdef',
            'watermark' => [
                'commitSeq' => $commitSeq,
                'tieBreakerId' => self::INV_B,
                'walLsn' => '0/1A000100',
                'snapshotTxId' => '1042:1042:',
            ],
            'settlementVersion' => $ver,
            'sourceTimeUtc' => '2026-12-16T09:00:00Z',
            'complete' => true,
            'totalsByCurrency' => [['currency' => 'RUB', 'totalGross' => ['minor' => '1250000', 'currency' => 'RUB'], 'paid' => ['minor' => '500000', 'currency' => 'RUB'], 'due' => ['minor' => '750000', 'currency' => 'RUB'], 'invoiceCount' => count($rows)]],
            'rows' => $rows,
            'nextPageCursor' => null,
        ];

        return (new JcsCanonicalizer())->canonicalizeValue($payload, true);
    }
}

/**
 * In-memory stub mirroring C62c PostgreSQL 19 RPCs (`tombstones`, `revocations`, `v2` read/publish).
 * Real PostgreSQL 19 DDL, `FORCE RLS`, `S08` tenant binding, `downTenant`, and measured purge latency
 * are executed separately in `proof/C62c/verify_c62c_pg19.php`.
 */
final class InMemoryRevocationPurgeConnection implements ConnectionInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $builds = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $rows = [];

    /** @var array<string, array<string, mixed>> */
    public array $tombstones = [];

    /** @var array<string, array<string, mixed>> */
    public array $revocations = [];

    public function transaction(Closure $callback, $attempts = 1)
    {
        $sb = $this->builds;
        $sr = $this->rows;
        $st = $this->tombstones;
        $sv = $this->revocations;
        try {
            return $callback($this);
        } catch (\Throwable $e) {
            $this->builds = $sb;
            $this->rows = $sr;
            $this->tombstones = $st;
            $this->revocations = $sv;
            throw $e;
        }
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        if (str_contains($query, 'aifina_projection_begin_build_v1')) {
            $buildId = (string) $bindings[0];
            $this->builds[$buildId] = [
                'build_id' => $buildId,
                'account_id' => (string) $bindings[1],
                'company_id' => (string) $bindings[2],
                'org_id' => (string) $bindings[5],
                'external_system' => (string) $bindings[6],
                'role_scope' => (string) $bindings[7],
                'direction_scope' => (string) $bindings[8],
                'policy_epoch' => (int) $bindings[11],
                'permission_version' => (int) $bindings[12],
                'mapping_version' => (int) $bindings[13],
                'assignment_epoch' => (int) $bindings[14],
                'source_origin_lineage_id' => (string) $bindings[15],
                'source_lineage_id' => (string) $bindings[16],
                'source_db_writer_epoch' => (int) $bindings[17],
                'consumer_restore_generation' => (int) $bindings[18],
                'app_grant_epoch' => 1,
                'expires_at' => null,
                'state' => 'staging',
                'revocation_state' => 'active',
                'derived_totals_cleared' => false,
                'last_event_id' => null,
                'last_commit_seq' => 0,
                'last_cursor' => null,
                'settlement_version' => null,
                'source_time_utc' => null,
                'complete' => false,
                'cursor_stopped' => false,
            ];

            return [(object) ['build_id' => $buildId, 'state' => 'staging']];
        }

        if (str_contains($query, 'aifina_projection_bind_build_security_v1')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            $appGrant = (int) $bindings[3];
            $scopeKey = $this->scopeKey((string) $b['account_id'], (string) $b['company_id'], (string) $b['org_id'], (string) $b['external_system'], (string) $b['role_scope'], (string) $b['direction_scope']);
            if (isset($this->revocations[$scopeKey])) {
                $rev = $this->revocations[$scopeKey];
                if (
                    $b['policy_epoch'] < $rev['min_valid_policy_epoch']
                    || $b['permission_version'] < $rev['min_valid_permission_version']
                    || $b['mapping_version'] < $rev['min_valid_mapping_version']
                    || $b['assignment_epoch'] < $rev['min_valid_assignment_epoch']
                    || $appGrant < $rev['min_valid_app_grant_epoch']
                ) {
                    throw new RuntimeException('aifina.subscription.stale_cursor: build security epochs are below active revocation floor');
                }
            }
            $b['app_grant_epoch'] = $appGrant;
            $b['expires_at'] = $bindings[4] !== null ? (string) $bindings[4] : null;

            return [(object) ['build_id' => $buildId, 'app_grant_epoch' => $appGrant, 'expires_at' => $b['expires_at'], 'state' => $b['state']]];
        }

        if (str_contains($query, 'aifina_projection_apply_snapshot_page_v1')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            $incomingVer = (string) $bindings[8];
            $incomingNum = (int) substr($incomingVer, 1);
            $now = new DateTimeImmutable((string) $bindings[13]);
            if ($b['expires_at'] !== null && $now >= new DateTimeImmutable((string) $b['expires_at'])) {
                throw new RuntimeException('aifina.subscription.stale_cursor: projection build TTL expired');
            }
            if ($b['revocation_state'] !== 'active' || $b['cursor_stopped']) {
                throw new RuntimeException('aifina.subscription.stale_cursor: build superseded by revocation');
            }
            foreach ($this->builds as $other) {
                if (
                    $other['state'] === 'published'
                    && $other['revocation_state'] === 'active'
                    && $other['account_id'] === $b['account_id']
                    && $other['company_id'] === $b['company_id']
                    && $other['policy_epoch'] === $b['policy_epoch']
                    && $other['permission_version'] === $b['permission_version']
                    && $other['assignment_epoch'] === $b['assignment_epoch']
                    && $other['app_grant_epoch'] === $b['app_grant_epoch']
                    && $other['settlement_version'] !== null
                    && $incomingNum < (int) substr((string) $other['settlement_version'], 1)
                ) {
                    throw new RuntimeException('aifina.subscription.stale_cursor: stale snapshot '.$incomingVer.' rejected after published '.$other['settlement_version']);
                }
            }
            /** @var list<array<string, mixed>> $rows */
            $rows = json_decode((string) $bindings[12], true, 64, JSON_THROW_ON_ERROR);
            $scopeKey = $this->scopeKey((string) $b['account_id'], (string) $b['company_id'], (string) $b['org_id'], (string) $b['external_system'], (string) $b['role_scope'], (string) $b['direction_scope']);
            foreach ($rows as $row) {
                $rk = (string) $row['rowKey'];
                $tk = $scopeKey.'|'.$rk;
                if (isset($this->tombstones[$tk])) {
                    $t = $this->tombstones[$tk];
                    if (
                        $b['policy_epoch'] <= $t['revoked_policy_epoch']
                        && $b['permission_version'] <= $t['revoked_permission_version']
                        && $b['assignment_epoch'] <= $t['revoked_assignment_epoch']
                        && $b['app_grant_epoch'] <= $t['revoked_app_grant_epoch']
                    ) {
                        throw new RuntimeException('aifina.subscription.reconciliation_required: revoked row '.$rk.' cannot resurrect on rebuild');
                    }
                }
                /** @var array{minor: string} $gross */
                $gross = $row['totalGross'];
                /** @var array{minor: string} $paid */
                $paid = $row['paid'];
                /** @var array{minor: string} $due */
                $due = $row['due'];
                $this->rows[$buildId][$rk] = [
                    'row_key' => $rk,
                    'deal_uuid' => (string) $row['dealUuid'],
                    'invoice_id' => (string) $row['invoiceId'],
                    'currency' => (string) $row['currency'],
                    'document_status' => (string) $row['documentStatus'],
                    'settlement_state' => (string) $row['settlementState'],
                    'document_revision' => (string) $row['documentRevision'],
                    'settlement_version' => (string) $row['settlementVersion'],
                    'total_gross_minor' => (int) $gross['minor'],
                    'paid_minor' => (int) $paid['minor'],
                    'due_minor' => (int) $due['minor'],
                    'open_item_present' => (bool) $row['openItemPresent'],
                    'history_available' => (bool) $row['historyAvailable'],
                ];
            }
            $b['settlement_version'] = $incomingVer;
            $b['source_time_utc'] = (string) $bindings[9];
            $b['complete'] = ($bindings[10] === 'true' || $bindings[10] === true) && $bindings[11] === null;

            return [(object) ['applied_rows' => count($rows), 'complete' => $b['complete'], 'last_cursor' => null]];
        }

        if (str_contains($query, 'aifina_projection_get_build_rows_v1')) {
            return array_map(static fn (array $r): object => (object) $r, array_values($this->rows[(string) $bindings[0]] ?? []));
        }

        if (str_contains($query, 'aifina_projection_purge_revoked_row_v1')) {
            $tStart = hrtime(true);
            $scopeKey = $this->scopeKey((string) $bindings[0], (string) $bindings[1], (string) $bindings[2], (string) $bindings[3], (string) $bindings[4], (string) $bindings[5]);
            $rk = (string) $bindings[6];
            $pol = (int) $bindings[11];
            $perm = (int) $bindings[12];
            $map = (int) $bindings[13];
            $assign = (int) $bindings[14];
            $grant = (int) $bindings[15];
            $this->tombstones[$scopeKey.'|'.$rk] = [
                'rowKey' => $rk,
                'revoked_policy_epoch' => $pol,
                'revoked_permission_version' => $perm,
                'revoked_mapping_version' => $map,
                'revoked_assignment_epoch' => $assign,
                'revoked_app_grant_epoch' => $grant,
                'reason_code' => (string) $bindings[16],
            ];
            $purgedBuilds = 0;
            $purgedRows = 0;
            foreach ($this->builds as $bid => &$b) {
                $bKey = $this->scopeKey((string) $b['account_id'], (string) $b['company_id'], (string) $b['org_id'], (string) $b['external_system'], (string) $b['role_scope'], (string) $b['direction_scope']);
                if (
                    $bKey === $scopeKey
                    && in_array($b['state'], ['published', 'staging'], true)
                    && $b['policy_epoch'] <= $pol
                    && $b['permission_version'] <= $perm
                    && $b['assignment_epoch'] <= $assign
                    && $b['app_grant_epoch'] <= $grant
                ) {
                    if (isset($this->rows[$bid][$rk])) {
                        unset($this->rows[$bid][$rk]);
                        $purgedRows++;
                    }
                    $b['complete'] = false;
                    $b['derived_totals_cleared'] = true;
                    $purgedBuilds++;
                }
            }
            $durUs = max(0, intdiv(hrtime(true) - $tStart, 1000));

            return [(object) ['tombstone_id' => UuidV7::generate(), 'purged_builds' => $purgedBuilds, 'purged_rows' => $purgedRows, 'purge_duration_us' => $durUs]];
        }

        if (str_contains($query, 'aifina_projection_purge_revoked_scope_v1')) {
            $tStart = hrtime(true);
            $scopeKey = $this->scopeKey((string) $bindings[0], (string) $bindings[1], (string) $bindings[2], (string) $bindings[3], (string) $bindings[4], (string) $bindings[5]);
            $prev = $this->revocations[$scopeKey] ?? [
                'min_valid_policy_epoch' => 1,
                'min_valid_permission_version' => 1,
                'min_valid_mapping_version' => 1,
                'min_valid_assignment_epoch' => 1,
                'min_valid_app_grant_epoch' => 1,
            ];
            $rev = [
                'min_valid_policy_epoch' => max((int) $prev['min_valid_policy_epoch'], (int) $bindings[6]),
                'min_valid_permission_version' => max((int) $prev['min_valid_permission_version'], (int) $bindings[7]),
                'min_valid_mapping_version' => max((int) $prev['min_valid_mapping_version'], (int) $bindings[8]),
                'min_valid_assignment_epoch' => max((int) $prev['min_valid_assignment_epoch'], (int) $bindings[9]),
                'min_valid_app_grant_epoch' => max((int) $prev['min_valid_app_grant_epoch'], (int) $bindings[10]),
            ];
            $this->revocations[$scopeKey] = $rev;
            $purgedBuilds = 0;
            $purgedRows = 0;
            foreach ($this->builds as $bid => &$b) {
                $bKey = $this->scopeKey((string) $b['account_id'], (string) $b['company_id'], (string) $b['org_id'], (string) $b['external_system'], (string) $b['role_scope'], (string) $b['direction_scope']);
                if (
                    $bKey === $scopeKey
                    && in_array($b['state'], ['published', 'staging'], true)
                    && (
                        $b['policy_epoch'] < $rev['min_valid_policy_epoch']
                        || $b['permission_version'] < $rev['min_valid_permission_version']
                        || $b['mapping_version'] < $rev['min_valid_mapping_version']
                        || $b['assignment_epoch'] < $rev['min_valid_assignment_epoch']
                        || $b['app_grant_epoch'] < $rev['min_valid_app_grant_epoch']
                    )
                ) {
                    $purgedRows += count($this->rows[$bid] ?? []);
                    $this->rows[$bid] = [];
                    $b['state'] = 'withdrawn';
                    $b['revocation_state'] = 'purged';
                    $b['complete'] = false;
                    $b['cursor_stopped'] = true;
                    $b['derived_totals_cleared'] = true;
                    $purgedBuilds++;
                }
            }
            $durUs = max(0, intdiv(hrtime(true) - $tStart, 1000));

            return [(object) [
                'purged_builds' => $purgedBuilds,
                'purged_rows' => $purgedRows,
                'purge_duration_us' => $durUs,
                'min_valid_policy_epoch' => $rev['min_valid_policy_epoch'],
                'min_valid_app_grant_epoch' => $rev['min_valid_app_grant_epoch'],
            ]];
        }

        if (str_contains($query, 'aifina_projection_check_revocation_state_v1')) {
            $scopeKey = $this->scopeKey((string) $bindings[0], (string) $bindings[1], (string) $bindings[2], (string) $bindings[3], (string) $bindings[4], (string) $bindings[5]);
            $tombs = [];
            foreach ($this->tombstones as $tk => $t) {
                if (str_starts_with($tk, $scopeKey.'|')) {
                    $tombs[] = $t;
                }
            }

            return [(object) [
                'min_valid_policy_epoch' => $this->revocations[$scopeKey]['min_valid_policy_epoch'] ?? 1,
                'min_valid_permission_version' => $this->revocations[$scopeKey]['min_valid_permission_version'] ?? 1,
                'min_valid_mapping_version' => $this->revocations[$scopeKey]['min_valid_mapping_version'] ?? 1,
                'min_valid_assignment_epoch' => $this->revocations[$scopeKey]['min_valid_assignment_epoch'] ?? 1,
                'min_valid_app_grant_epoch' => $this->revocations[$scopeKey]['min_valid_app_grant_epoch'] ?? 1,
                'last_revocation_event_id' => null,
                'last_purge_duration_us' => 0,
                'tombstones_json' => json_encode($tombs, JSON_THROW_ON_ERROR),
            ]];
        }

        if (str_contains($query, 'aifina_projection_publish_build_v2')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            if ($b['state'] !== 'staging' || ! $b['complete'] || $b['cursor_stopped'] || $b['revocation_state'] !== 'active') {
                throw new RuntimeException('aifina.subscription.reconciliation_required: only active complete staging build may be published');
            }
            if (
                $b['policy_epoch'] !== (int) $bindings[3]
                || $b['permission_version'] !== (int) $bindings[4]
                || $b['mapping_version'] !== (int) $bindings[5]
                || $b['assignment_epoch'] !== (int) $bindings[6]
                || $b['app_grant_epoch'] !== (int) $bindings[7]
            ) {
                throw new RuntimeException('aifina.subscription.stale_cursor: live authz/grant/mapping/assignment epoch changed');
            }
            foreach ($this->builds as $otherId => &$other) {
                if (
                    $other['state'] === 'published'
                    && $other['build_id'] !== $buildId
                    && $other['account_id'] === $b['account_id']
                    && $other['company_id'] === $b['company_id']
                ) {
                    $other['state'] = 'withdrawn';
                    $other['revocation_state'] = 'purged';
                    $other['complete'] = false;
                    $other['derived_totals_cleared'] = true;
                    $this->rows[$otherId] = [];
                }
            }
            $b['state'] = 'published';
            $b['derived_totals_cleared'] = false;

            return [(object) ['build_id' => $buildId, 'state' => 'published']];
        }

        if (str_contains($query, 'aifina_projection_read_v2')) {
            $now = new DateTimeImmutable((string) $bindings[15]);
            $scopeKey = $this->scopeKey((string) $bindings[0], (string) $bindings[1], (string) $bindings[2], (string) $bindings[3], (string) $bindings[4], (string) $bindings[5]);
            foreach ($this->builds as $b) {
                $bKey = $this->scopeKey((string) $b['account_id'], (string) $b['company_id'], (string) $b['org_id'], (string) $b['external_system'], (string) $b['role_scope'], (string) $b['direction_scope']);
                if (
                    $bKey === $scopeKey
                    && $b['state'] === 'published'
                    && $b['revocation_state'] === 'active'
                    && $b['policy_epoch'] === (int) $bindings[6]
                    && $b['permission_version'] === (int) $bindings[7]
                    && $b['mapping_version'] === (int) $bindings[8]
                    && $b['assignment_epoch'] === (int) $bindings[9]
                    && $b['app_grant_epoch'] === (int) $bindings[10]
                    && $b['source_origin_lineage_id'] === (string) $bindings[11]
                    && $b['source_lineage_id'] === (string) $bindings[12]
                    && $b['source_db_writer_epoch'] === (int) $bindings[13]
                    && $b['consumer_restore_generation'] === (int) $bindings[14]
                ) {
                    $expired = $b['expires_at'] !== null && $now >= new DateTimeImmutable((string) $b['expires_at']);
                    $src = new DateTimeImmutable((string) $b['source_time_utc']);
                    if ($expired) {
                        return [(object) [
                            'build_id' => $b['build_id'],
                            'state' => $b['state'],
                            'complete' => false,
                            'expired' => true,
                            'settlement_version' => null,
                            'source_time_utc' => $b['source_time_utc'],
                            'staleness_seconds' => max(0, $now->getTimestamp() - $src->getTimestamp()),
                            'rows_json' => '[]',
                        ]];
                    }
                    $rows = [];
                    foreach ($this->rows[(string) $b['build_id']] ?? [] as $r) {
                        $ccy = (string) $r['currency'];
                        $rows[] = [
                            'rowKey' => $r['row_key'],
                            'dealUuid' => $r['deal_uuid'],
                            'invoiceId' => $r['invoice_id'],
                            'currency' => $ccy,
                            'documentStatus' => $r['document_status'],
                            'settlementState' => $r['settlement_state'],
                            'documentRevision' => $r['document_revision'],
                            'settlementVersion' => $r['settlement_version'],
                            'totalGross' => ['minor' => (string) $r['total_gross_minor'], 'currency' => $ccy],
                            'paid' => ['minor' => (string) $r['paid_minor'], 'currency' => $ccy],
                            'due' => ['minor' => (string) $r['due_minor'], 'currency' => $ccy],
                            'openItemPresent' => $r['open_item_present'],
                            'historyAvailable' => $r['history_available'],
                            'discrepancyCode' => null,
                        ];
                    }

                    return [(object) [
                        'build_id' => $b['build_id'],
                        'state' => $b['state'],
                        'complete' => $b['complete'],
                        'expired' => false,
                        'settlement_version' => $b['settlement_version'],
                        'source_time_utc' => $b['source_time_utc'],
                        'staleness_seconds' => max(0, $now->getTimestamp() - $src->getTimestamp()),
                        'rows_json' => json_encode($rows, JSON_THROW_ON_ERROR),
                    ]];
                }
            }

            return [];
        }

        return [];
    }

    private function scopeKey(string $acc, string $comp, string $org, string $ext, string $role, string $dir): string
    {
        return implode('|', [$acc, $comp, $org, $ext, $role, $dir]);
    }

    public function table($table, $as = null): never { throw new RuntimeException('unused'); }
    public function raw($value): never { throw new RuntimeException('unused'); }
    public function selectOne($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('unused'); }
    public function scalar($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('unused'); }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): never { throw new RuntimeException('unused'); }
    public function insert($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function update($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function delete($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function statement($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function affectingStatement($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function unprepared($query): never { throw new RuntimeException('unused'); }
    public function prepareBindings(array $bindings): never { throw new RuntimeException('unused'); }
    public function beginTransaction(): never { throw new RuntimeException('unused'); }
    public function commit(): never { throw new RuntimeException('unused'); }
    public function rollBack(): never { throw new RuntimeException('unused'); }
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): never { throw new RuntimeException('unused'); }
    public function getDatabaseName(): string { return 'in_memory'; }
}
