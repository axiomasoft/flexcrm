<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2ActConfirmedRevisionInput;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2ActConfirmedRevisionQuery;
use FlexCrm\Verticals\Construction\ConstructionModuleManifest;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

$repoRoot = dirname(__DIR__, 5);
if (! class_exists(GetKs2ActConfirmedRevisionQuery::class)) {
    require_once $repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/KsDocumentStatus.php';
    require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/Ks2Act.php';
    require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Contracts/Ks2ActRepository.php';
    require_once $repoRoot.'/modules/verticals/Construction/src/Application/Queries/GetKs2ActConfirmedRevisionQuery.php';
}
if (! class_exists(ConstructionModuleManifest::class)) {
    require_once $repoRoot.'/modules/verticals/Construction/src/ConstructionModuleManifest.php';
}
if (! class_exists(AiFinaFederatedModule::class)) {
    require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php';
    require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php';
    require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/PlacementMatchContext.php';
    require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php';
    require_once $repoRoot.'/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaFederatedModule.php';
}

/**
 * C68b regression suite (Z308, Z311):
 * - Confirms read-only retrieval of accepted/superseded KS-2 revisions, predecessor link,
 *   event schema version, zero writes, and zero finalization republish.
 * - Verifies mid-read status change -> 409, cross-company act/predecessor isolation -> 404/no leak,
 *   revoked/F1-closed placement guard (using real AiFinaFederatedModule) -> 403,
 *   unconfirmed rev 3 -> 409, stale rev 2 vs expected rev 3 -> 409, and clean recovery return.
 *
 * Explicit neighbor stubs:
 * - Anonymous in-memory Ks2ActRepository stands in for PostgreSQL `vert_construction.cns_ks2_acts`.
 * - Closure `$consistencyReader` simulates concurrent status mutation between first read and re-read.
 */
final class GetKs2ActConfirmedRevisionQueryTest extends TestCase
{
    private const string ACCOUNT_ID = '0195a000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '0195a000-0000-7000-8000-000000000002';
    private const string COMPANY_B = '0195a000-0000-7000-8000-000000000003';
    private const string ACTOR_ID = '0195a000-0000-7000-8000-000000000050';
    private const string ROLE_ID = '0195a000-0000-7000-8000-000000000051';
    private const string REV1_ID = '0195a000-0000-7000-8000-000000000201';
    private const string REV2_ID = '0195a000-0000-7000-8000-000000000202';
    private const string REV3_ID = '0195a000-0000-7000-8000-000000000203';

    #[Test]
    public function reads_confirmed_rev2_and_historical_superseded_rev2_without_republish(): void
    {
        $writes = 0;
        $rev1 = $this->makeAct(self::REV1_ID, self::COMPANY_A, 1, null, KsDocumentStatus::Superseded);
        $rev2Accepted = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::AcceptedFinal);
        $repo = $this->makeRepo([$rev1, $rev2Accepted], $writes);
        $query = new GetKs2ActConfirmedRevisionQuery($repo, placementGuard: $this->allowingPlacementGuard());

        $out = $query->execute(new GetKs2ActConfirmedRevisionInput(self::REV2_ID), $this->makeCtx(self::COMPANY_A));
        self::assertSame(self::REV2_ID, $out->ks2ActId);
        self::assertSame(2, $out->revisionNo);
        self::assertSame('accepted_final', $out->status);
        self::assertFalse($out->isHistoricalRevision);
        self::assertFalse($out->republishFinalizationAllowed);
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $out->eventType);
        self::assertSame(1, $out->eventSchemaVersion);
        self::assertSame(FinanceDocumentKind::Ks2Act->value, $out->documentKind);
        self::assertSame(self::REV1_ID, $out->supersedesKs2Id);
        self::assertTrue($out->predecessorAccessible);
        self::assertSame(1, $out->predecessorRevisionNo);
        self::assertSame('superseded', $out->predecessorStatus);
        self::assertSame(0, $out->effectsCreated);
        self::assertSame(0, $writes);

        // Once rev 3 supersedes rev 2, rev 2 remains readable as historical without republishing.
        $histWrites = 0;
        $rev2Superseded = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::Superseded);
        $histRepo = $this->makeRepo([$rev1, $rev2Superseded], $histWrites);
        $histOut = (new GetKs2ActConfirmedRevisionQuery($histRepo, placementGuard: $this->allowingPlacementGuard()))
            ->execute(new GetKs2ActConfirmedRevisionInput(self::REV2_ID), $this->makeCtx(self::COMPANY_A));
        self::assertSame('superseded', $histOut->status);
        self::assertTrue($histOut->isHistoricalRevision);
        self::assertFalse($histOut->republishFinalizationAllowed);
        self::assertSame(0, $histOut->effectsCreated);
        self::assertSame(0, $histWrites);
    }

    #[Test]
    public function status_change_during_read_fails_closed_with_409_and_return_ref(): void
    {
        $writes = 0;
        $rev2 = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::AcceptedFinal);
        $rev2Mutated = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::Superseded);
        $repo = $this->makeRepo([$rev2], $writes);
        $query = new GetKs2ActConfirmedRevisionQuery(
            ks2Acts: $repo,
            placementGuard: $this->allowingPlacementGuard('perm-v2'),
            consistencyReader: static fn (string $a, string $c, string $id): Ks2Act => $rev2Mutated,
        );

        try {
            $_res = $query->execute(
                new GetKs2ActConfirmedRevisionInput(self::REV2_ID, permissionsVersion: 'perm-v2'),
                $this->makeCtx(self::COMPANY_A),
            );
            self::fail('Expected 409 when status changed mid-read.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('construction.ks2_status_changed_during_read', $e->errorCode);
            self::assertSame('accepted_final', $e->context['previous_status']);
            self::assertSame('superseded', $e->context['current_status']);
            self::assertSame('perm-v2', $e->context['permissions_version']);
            self::assertSame('construction.ks2_act:'.self::REV2_ID, $e->context['return_entity_ref']);
            self::assertSame(0, $e->context['effects_created']);
            self::assertSame(0, $writes);
        }
    }

    #[Test]
    public function cross_company_lookup_and_predecessor_never_leak_foreign_data(): void
    {
        $writes = 0;
        $foreignRev1 = $this->makeAct(self::REV1_ID, self::COMPANY_A, 1, null, KsDocumentStatus::Superseded);
        $rev2CrossPredecessor = $this->makeAct(self::REV2_ID, self::COMPANY_B, 2, self::REV1_ID, KsDocumentStatus::AcceptedFinal);
        $repo = $this->makeRepo([$foreignRev1, $rev2CrossPredecessor], $writes);
        $query = new GetKs2ActConfirmedRevisionQuery($repo, placementGuard: $this->allowingPlacementGuard());

        // Company B asking for Company A's act -> identical 404 anti-oracle
        try {
            $_res = $query->execute(new GetKs2ActConfirmedRevisionInput(self::REV1_ID), $this->makeCtx(self::COMPANY_B));
            self::fail('Expected 404 for cross-company KS-2 act.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
            self::assertSame('construction.ks2_not_found', $e->errorCode);
            self::assertSame(0, $e->context['effects_created']);
        }

        // Mismatched expectedCompanyId -> 403
        try {
            $_res = $query->execute(
                new GetKs2ActConfirmedRevisionInput(self::REV2_ID, expectedCompanyId: self::COMPANY_A),
                $this->makeCtx(self::COMPANY_B),
            );
            self::fail('Expected 403 on expectedCompanyId mismatch.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('construction.company_scope_mismatch', $e->errorCode);
        }

        // Company B reading its own rev 2 does NOT leak Company A's predecessor fields
        $out = $query->execute(new GetKs2ActConfirmedRevisionInput(self::REV2_ID), $this->makeCtx(self::COMPANY_B));
        self::assertFalse($out->predecessorAccessible);
        self::assertNull($out->supersedesEntityRef);
        self::assertNull($out->predecessorRevisionNo);
        self::assertNull($out->predecessorStatus);
    }

    #[Test]
    public function z311_f1_closed_placement_and_z308_unconfirmed_or_stale_revision_guards(): void
    {
        $writes = 0;
        $rev2 = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::AcceptedFinal);
        $rev3Pending = $this->makeAct(self::REV3_ID, self::COMPANY_A, 3, self::REV2_ID, KsDocumentStatus::InApproval);
        $repo = $this->makeRepo([$rev2, $rev3Pending], $writes);

        // Real AiFinaFederatedModule with f1ReadOnlyProfile=true keeps aifina_ks2_accounting_tab closed -> 403
        $federated = new AiFinaFederatedModule();
        $now = new DateTimeImmutable('2026-10-15T10:00:00Z', new DateTimeZone('UTC'));
        $installedApp = new InstalledApp(
            id: '0195a000-0000-7000-8000-000000000901',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString(AiFinaFederatedModule::APP_CODE),
            slug: AiFinaFederatedModule::APP_SLUG,
            deliveryTier: AiFinaFederatedModule::DELIVERY_TIER,
            trustTier: AiFinaFederatedModule::TRUST_TIER,
            tariffSlot: AiFinaFederatedModule::TARIFF_SLOT,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: [],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
        );
        $f1Guard = static function (OperationContext $ctx, string $actId, string $placementCode) use ($federated, $installedApp): array {
            $activeCompanyId = $ctx->activeCompanyId !== null ? $ctx->activeCompanyId->value : '';
            $matchCtx = new PlacementMatchContext(
                accountId: $ctx->accountId->value,
                actorUserId: $ctx->actorUserId->value,
                activeCompanyId: $activeCompanyId,
                slot: PlacementSlot::ENTITY_CARD_TAB->value,
                entityRef: 'construction.ks2_act:'.$actId,
                roleEpoch: $ctx->policyEpoch,
                activeCapabilities: ['aifina.ledger.read'],
                assignedAppSlots: [AiFinaFederatedModule::TARIFF_SLOT],
                entitledTariffSlots: [AiFinaFederatedModule::TARIFF_SLOT],
                entitledFeatures: [AiFinaFederatedModule::MIN_TARIFF_FEATURE],
            );
            $placements = $federated->resolveInstalledPlacements(
                app: $installedApp,
                ctx: $matchCtx,
                f1ReadOnlyProfile: true,
                enabledPlacementCodes: [$placementCode],
            );

            return [
                'allowed' => $placements !== [],
                'permissions_version' => 'f1-epoch-'.$ctx->policyEpoch,
                'reason_code' => 'aifina.placement_closed_in_f1',
            ];
        };

        try {
            $_res = (new GetKs2ActConfirmedRevisionQuery($repo, placementGuard: $f1Guard))
                ->execute(new GetKs2ActConfirmedRevisionInput(self::REV2_ID), $this->makeCtx(self::COMPANY_A));
            self::fail('Expected 403 when placement is closed in F1.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('aifina.placement_closed_in_f1', $e->errorCode);
            self::assertSame('aifina_ks2_accounting_tab', $e->context['placement_code']);
            self::assertSame('f1-epoch-4', $e->context['permissions_version']);
            self::assertSame(0, $e->context['effects_created']);
        }

        // Z308: Unconfirmed rev 3 returns 409 with rev 3 status (never falls back to rev 2).
        $plainQuery = new GetKs2ActConfirmedRevisionQuery($repo, placementGuard: $this->allowingPlacementGuard());
        try {
            $_res = $plainQuery->execute(new GetKs2ActConfirmedRevisionInput(self::REV3_ID), $this->makeCtx(self::COMPANY_A));
            self::fail('Expected 409 for unconfirmed rev 3.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('construction.ks2_revision_not_confirmed', $e->errorCode);
            self::assertSame('in_approval', $e->context['status']);
            self::assertSame(3, $e->context['revision_no']);
        }

        // Z308: Stale rev 2 requested with expectedRevisionNo=3 -> 409 mismatch.
        try {
            $_res = $plainQuery->execute(
                new GetKs2ActConfirmedRevisionInput(self::REV2_ID, expectedRevisionNo: 3),
                $this->makeCtx(self::COMPANY_A),
            );
            self::fail('Expected 409 when expectedRevisionNo does not match.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('construction.ks2_revision_mismatch', $e->errorCode);
        }

        // Recovery return with valid seat + company + rev 2 restores confirmed result with 0 writes.
        $recovered = $plainQuery->execute(
            new GetKs2ActConfirmedRevisionInput(self::REV2_ID, expectedCompanyId: self::COMPANY_A, expectedRevisionNo: 2),
            $this->makeCtx(self::COMPANY_A),
        );
        self::assertSame('accepted_final', $recovered->status);
        self::assertSame(0, $recovered->effectsCreated);
        self::assertSame(0, $writes);

        // Missing app:construction seat -> 403
        try {
            $_res = $plainQuery->execute(new GetKs2ActConfirmedRevisionInput(self::REV2_ID), $this->makeCtx(self::COMPANY_A, []));
            self::fail('Expected 403 without app:construction seat.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('entitlements.app_seat_required', $e->errorCode);
        }
    }

    #[Test]
    public function missing_placement_guard_fails_closed_with_403_and_zero_effects(): void
    {
        $writes = 0;
        $rev2 = $this->makeAct(self::REV2_ID, self::COMPANY_A, 2, self::REV1_ID, KsDocumentStatus::AcceptedFinal);
        $repo = $this->makeRepo([$rev2], $writes);
        $query = new GetKs2ActConfirmedRevisionQuery($repo);

        try {
            $_res = $query->execute(
                new GetKs2ActConfirmedRevisionInput(self::REV2_ID, permissionsVersion: 'perm-missing-guard'),
                $this->makeCtx(self::COMPANY_A),
            );
            self::fail('Expected 403 fail-closed refusal when placementGuard is omitted.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('construction.ks2_placement_denied', $e->errorCode);
            self::assertSame('aifina_ks2_accounting_tab', $e->context['placement_code']);
            self::assertSame('perm-missing-guard', $e->context['permissions_version']);
            self::assertSame('construction.ks2_act:'.self::REV2_ID, $e->context['return_entity_ref']);
            self::assertSame(0, $e->context['effects_created']);
            self::assertSame(0, $writes);
        }
    }

    #[Test]
    public function operation_is_registered_in_manifest_with_rest_only_and_no_mcp(): void
    {
        $manifest = new ConstructionModuleManifest();
        self::assertContains(GetKs2ActConfirmedRevisionQuery::class, $manifest->operationClasses());

        $ref = new ReflectionClass(GetKs2ActConfirmedRevisionQuery::class);
        self::assertNotEmpty($ref->getAttributes(ExposeRest::class));
        self::assertEmpty($ref->getAttributes(ExposeMcp::class));
    }

    /**
     * @return \Closure(OperationContext, string, string): array{allowed: bool, permissions_version: string, reason_code?: ?string}
     */
    private function allowingPlacementGuard(?string $permissionsVersion = null): \Closure
    {
        return static fn (OperationContext $ctx, string $actId, string $placementCode): array => [
            'allowed' => true,
            'permissions_version' => $permissionsVersion ?? 'guard-epoch-'.$ctx->policyEpoch,
        ];
    }

    /**
     * @param list<Ks2Act> $acts
     */
    private function makeRepo(array $acts, int &$writeCount): Ks2ActRepository
    {
        return new class ($acts, $writeCount) implements Ks2ActRepository {
            /** @var array<string, Ks2Act> */
            private array $byId = [];

            /** @param list<Ks2Act> $acts */
            public function __construct(array $acts, private int &$writeCount)
            {
                foreach ($acts as $act) {
                    $this->byId[$act->id] = $act;
                }
            }

            public function findById(string $accountId, string $companyId, string $ks2ActId, bool $forUpdate = false): ?Ks2Act
            {
                $act = $this->byId[$ks2ActId] ?? null;
                if ($act === null || $act->accountId !== $accountId || $act->companyId !== $companyId) {
                    return null;
                }

                return $act;
            }

            public function listLines(string $accountId, string $companyId, string $ks2ActId): array { return []; }
            public function listBySite(string $accountId, string $companyId, string $siteId): array { return []; }
            public function listByIds(string $accountId, string $companyId, array $actIds): array { return []; }
            public function listActiveStatutoryHolds(string $accountId, DateTimeImmutable $asOf): array { return []; }
            public function saveWithLines(Ks2Act $act, array $lines): void { ++$this->writeCount; }
            public function save(Ks2Act $act): void { ++$this->writeCount; }
            public function deleteAct(string $accountId, string $companyId, string $ks2ActId): void { ++$this->writeCount; }
        };
    }

    private function makeAct(
        string $id,
        string $companyId,
        int $revisionNo,
        ?string $supersedesId,
        KsDocumentStatus $status,
    ): Ks2Act {
        $now = new DateTimeImmutable('2026-10-15T10:00:00Z', new DateTimeZone('UTC'));

        return new Ks2Act(
            id: $id,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            siteId: '0195a000-0000-7000-8000-000000000010',
            estimateId: '0195a000-0000-7000-8000-000000000011',
            actNumber: 'KS2-2026-001',
            revisionNo: $revisionNo,
            supersedesKs2Id: $supersedesId,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: '0195a000-0000-7000-8000-000000000099',
            periodStart: $now,
            periodEnd: $now,
            actDate: $now,
            status: $status,
            totalNetMinor: 1_000_000_000,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 220_000_000,
            totalGrossMinor: 1_220_000_000,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: 'edo-691-rev'.$revisionNo,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: str_repeat('f', 64),
            financeOperationId: '0195a000-0000-7000-8000-000000000302',
            statutoryHoldUntil: $now->modify('+5 years'),
            createdBy: self::ACTOR_ID,
            finalizedBy: self::ACTOR_ID,
            finalizedAt: $now,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<string> $slots
     */
    private function makeCtx(string $companyId, array $slots = ['app:construction']): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root',
            licensedAppSlots: $slots,
            policyEpoch: 4,
            operationId: UuidV7::fromString('0195a000-0000-7000-8000-000000000399'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: 1_000_000_000_000,
            channel: 'rest',
        );
    }
}
