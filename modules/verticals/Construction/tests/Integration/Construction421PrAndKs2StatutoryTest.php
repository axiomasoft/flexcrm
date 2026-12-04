<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use Brick\Math\BigDecimal;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\FinanceDocumentOutboxBridge;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Verticals\Construction\Application\Actions\AcceptWorkOrderProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\AcceptWorkOrderProgressInput;
use FlexCrm\Verticals\Construction\Application\Actions\ApproveEstimateAction;
use FlexCrm\Verticals\Construction\Application\Actions\ApproveEstimateInput;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteInput;
use FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderInput;
use FlexCrm\Verticals\Construction\Application\Actions\DispatchKs2Edo691Action;
use FlexCrm\Verticals\Construction\Application\Actions\DispatchKs2Edo691Input;
use FlexCrm\Verticals\Construction\Application\Actions\FinalizeKs2ActAction;
use FlexCrm\Verticals\Construction\Application\Actions\FinalizeKs2ActInput;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs2ActAction;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs2ActInput;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs3CertificateAction;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs3CertificateInput;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateAction;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateInput;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitWorkOrderProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitWorkOrderProgressInput;
use FlexCrm\Verticals\Construction\Application\Actions\ValidateEstimate421PrAction;
use FlexCrm\Verticals\Construction\Application\Actions\ValidateEstimate421PrInput;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use FlexCrm\Verticals\Construction\Infrastructure\Edo\Fns691XmlGenerator;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgEstimateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs2ActRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs3CertificateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteContractorRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgWorkOrderRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionLifecycleHook;
use FlexCrm\Verticals\Construction\Infrastructure\Validators\AgentHubSmetaValidatorRunner;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Json/JcsDigest.php',
    '/packages/kernel/src/Events/EventEnvelope.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/kernel/src/Database/TransactionState.php',
    '/packages/kernel/src/Database/ExternalIoGuard.php',
    '/packages/kernel/src/Database/RlsPolicyBuilder.php',
    '/packages/kernel/src/Database/FlexTenantMigration.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/EntityRef.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentKind.php',
    '/packages/sdk/src/Events/Finance/VatRateCode.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentLineV1.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentReadyV1.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/FromRoute.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/packages/sdk/src/Verticals/PurgeBlocker.php',
    '/packages/sdk/src/Verticals/VerticalLifecycleHook.php',
    '/modules/crm/VerticalHost/src/Application/Services/FinanceDocumentOutboxBridge.php',
] as $relFile) {
    if (is_file($repoRoot.$relFile)) {
        require_once $repoRoot.$relFile;
    }
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Entities/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Contracts/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Policies/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Infrastructure/Persistence/*.php') ?: [] as $f) {
    require_once $f;
}
foreach ([
    '/modules/verticals/Construction/src/Infrastructure/Validators/AgentHubSmetaValidatorRunner.php',
    '/modules/verticals/Construction/src/Infrastructure/Edo/Fns691XmlGenerator.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionPermissionCatalog.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionSettingsContributor.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionLifecycleHook.php',
    '/modules/verticals/Construction/src/Presentation/KsTypstContextBuilder.php',
    '/modules/verticals/Construction/src/Application/Services/ConstructionFinanceDocumentMapper.php',
    '/modules/verticals/Construction/src/Application/Actions/CreateSiteAction.php',
    '/modules/verticals/Construction/src/Application/Actions/ImportEstimateAction.php',
    '/modules/verticals/Construction/src/Application/Actions/ValidateEstimate421PrAction.php',
    '/modules/verticals/Construction/src/Application/Actions/ApproveEstimateAction.php',
    '/modules/verticals/Construction/src/Application/Actions/CreateWorkOrderAction.php',
    '/modules/verticals/Construction/src/Application/Actions/SubmitWorkOrderProgressAction.php',
    '/modules/verticals/Construction/src/Application/Actions/AcceptWorkOrderProgressAction.php',
    '/modules/verticals/Construction/src/Application/Actions/GenerateKs2ActAction.php',
    '/modules/verticals/Construction/src/Application/Actions/GenerateKs3CertificateAction.php',
    '/modules/verticals/Construction/src/Application/Actions/FinalizeKs2ActAction.php',
    '/modules/verticals/Construction/src/Application/Actions/DispatchKs2Edo691Action.php',
] as $relFile) {
    require_once $repoRoot.$relFile;
}

final class Construction421PrAndKs2StatutoryTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0902-7000-8000-000000001001';
    private const string COMPANY_ID = '0194f3a0-0902-7000-8000-000000001002';
    private const string USER_ID = '0194f3a0-0902-7000-8000-000000001003';
    private const string ROLE_ID = '0194f3a0-0902-7000-8000-000000001004';
    private const string COUNTERPARTY_ID = '0194f3a0-0902-7000-8000-000000001005';

    #[Test]
    public function validates421PrOutsideTxGeneratesAndFinalizesKs2WithFinanceEvent(): void
    {
        $conn = $this->createConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $ks3Certs = new PgKs3CertificateRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-01T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $runSuffix = substr(UuidV7::generate(), -8);

        $createSite = new CreateSiteAction($sites, clock: $clock);
        $siteOut = $createSite->execute(new CreateSiteInput(
            code: 'SITE-01-'.$runSuffix,
            name: 'Residential Block 1',
            wbsPath: 'site_01',
            contractBudgetMinor: 10_000_000_00,
            internalCostCapMinor: 8_000_000_00,
        ), $this->makeContext());

        $importEstimate = new ImportEstimateAction($sites, $estimates, clock: $clock);
        $estOut = $importEstimate->execute(new ImportEstimateInput(
            siteId: $siteOut->siteId,
            estimateNumber: 'LS-01-'.$runSuffix,
            title: 'Foundation Estimate',
            methodology: EstimateMethodology::Rim421Pr->value,
            priceLevelQuarter: '2026-Q4',
            sourceFileId: UuidV7::generate(),
        ), $this->makeContext());

        $observedTxLevelDuringSmetaValidation = null;
        $validatorRunner = new AgentHubSmetaValidatorRunner(
            db: $conn,
            vaulterFileReader: static fn (string $accId, ?string $fileId): string => '<GGE>sample</GGE>',
            bwrapExecutor: static function (array $req) use ($conn, &$observedTxLevelDuringSmetaValidation): array {
                ExternalIoGuard::assertOutsideTransaction($conn, 'test.bwrap_smeta');
                $observedTxLevelDuringSmetaValidation = $conn->transactionLevel();

                return [
                    'validation_421pr_status' => 'passed',
                    'total_direct_cost_minor' => 100_000_00,
                    'total_overhead_minor' => 0,
                    'total_estimated_profit_minor' => 0,
                    'total_net_minor' => 100_000_00,
                    'vat_rate_code' => VatRateCode::Vat22->value,
                    'total_vat_minor' => 22_000_00,
                    'total_gross_minor' => 122_000_00,
                    'warnings' => [],
                    'errors' => [],
                    'normalized_items' => [
                        [
                            'section_code' => 'S01',
                            'line_no' => 1,
                            'normative_code' => 'ГЭСН06-01-001-01',
                            'item_kind' => 'work',
                            'name' => 'Monolithic slab concreting',
                            'okei_unit_code' => '113',
                            'unit_label' => 'м3',
                            'quantity' => '100.000000',
                            'unit_price_net_minor' => 1000_00,
                            'overhead_bps' => 0,
                            'profit_bps' => 0,
                            'line_net_minor' => 100_000_00,
                            'internal_unit_cost_minor' => 750_00,
                        ],
                    ],
                ];
            },
        );

        $validateAction = new ValidateEstimate421PrAction(
            estimates: $estimates,
            validatorRunner: $validatorRunner,
            db: $conn,
            txRunner: static fn (Closure $fn): mixed => $conn->transaction($fn),
            clock: $clock,
        );
        $valOut = $validateAction->execute(new ValidateEstimate421PrInput($estOut->estimateId), $this->makeContext());

        self::assertSame(0, $observedTxLevelDuringSmetaValidation, 'S04: SmetaValidator must run outside DB transactions.');
        self::assertSame('passed', $valOut->validation421PrStatus);
        self::assertSame(122_000_00, $valOut->totalGrossMinor);

        $_approvedEst = (new ApproveEstimateAction($estimates, clock: $clock))
            ->execute(new ApproveEstimateInput($estOut->estimateId), $this->makeContext());

        $woOut = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            orderNumber: 'WO-001-'.$runSuffix,
            title: 'Pour foundation slab',
            assigneeUserId: self::USER_ID,
            supervisorUserId: self::USER_ID,
            plannedStartDate: '2026-10-01',
            plannedEndDate: '2026-10-31',
            plannedAmountMinor: 100_000_00,
        ), $this->makeContext());

        $items = $estimates->listItems(self::ACCOUNT_ID, self::COMPANY_ID, $estOut->estimateId);
        self::assertCount(1, $items);

        $progOut = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
            ->execute(new SubmitWorkOrderProgressInput(
                workOrderId: $woOut->workOrderId,
                estimateItemId: $items[0]->id,
                reportedDate: '2026-10-15',
                reportedQuantityFixed6: '60.000000',
            ), $this->makeContext());

        $_acceptedProg = (new AcceptWorkOrderProgressAction($workOrders, clock: $clock))
            ->execute(new AcceptWorkOrderProgressInput($progOut->progressId, 'accepted'), $this->makeContext());

        $ks2InputBase = new GenerateKs2ActInput(
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-2026-'.$runSuffix,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            periodStart: '2026-10-01',
            periodEnd: '2026-10-31',
            actDate: '2026-10-31',
            progressIds: [$progOut->progressId],
        );
        $ks2Ticket = 'at1:'.GenerateKs2ActAction::computeConfirmationPayloadSha256($ks2InputBase);
        $ks2Input = new GenerateKs2ActInput(
            siteId: $ks2InputBase->siteId,
            estimateId: $ks2InputBase->estimateId,
            actNumber: $ks2InputBase->actNumber,
            accountingDirection: $ks2InputBase->accountingDirection,
            counterpartyCompanyId: $ks2InputBase->counterpartyCompanyId,
            periodStart: $ks2InputBase->periodStart,
            periodEnd: $ks2InputBase->periodEnd,
            actDate: $ks2InputBase->actDate,
            progressIds: $ks2InputBase->progressIds,
            approvalTicket: $ks2Ticket,
        );

        // Normal idempotencyKey works cleanly when approvalTicket carries a valid at1: JCS digest
        $ks2Out = (new GenerateKs2ActAction($sites, $estimates, $workOrders, $ks2Acts, clock: $clock))
            ->execute($ks2Input, $this->makeContext(idempotencyKey: 'idem-regular-'.$runSuffix));

        self::assertSame(60_000_00, $ks2Out->totalNetMinor);
        self::assertSame(13_200_00, $ks2Out->totalVatMinor);
        self::assertSame(73_200_00, $ks2Out->totalGrossMinor);

        $ks3Out = (new GenerateKs3CertificateAction($sites, $ks2Acts, $ks3Certs, clock: $clock))
            ->execute(new GenerateKs3CertificateInput(
                siteId: $siteOut->siteId,
                certificateNumber: 'KS3-2026-'.$runSuffix,
                accountingDirection: 'receivable_sale',
                counterpartyCompanyId: self::COUNTERPARTY_ID,
                periodStart: '2026-10-01',
                periodEnd: '2026-10-31',
                certificateDate: '2026-10-31',
                ks2ActIds: [$ks2Out->ks2ActId],
            ), $this->makeContext());

        self::assertSame(60_000_00, $ks3Out->cumulativeSinceStartMinor);
        self::assertSame(73_200_00, $ks3Out->periodGrossMinor);

        // S05 EDO 691@ dispatch: persist intent in Tx1 BEFORE Proxyma runs outside DB tx, reconcile on retry
        $proxymaCalls = 0;
        $observedTxLevelDuringProxyma = null;
        $persistedIntentOpIdBeforeProxyma = null;
        $dispatchAction = new DispatchKs2Edo691Action(
            ks2Acts: $ks2Acts,
            sites: $sites,
            xmlBuilder: new Fns691XmlGenerator(),
            db: $conn,
            proxymaDispatcher: static function (string $opId, string $actId, string $xml) use (
                $conn,
                $ks2Acts,
                &$proxymaCalls,
                &$observedTxLevelDuringProxyma,
                &$persistedIntentOpIdBeforeProxyma,
            ): array {
                ++$proxymaCalls;
                $observedTxLevelDuringProxyma = $conn->transactionLevel();
                $persistedAct = $ks2Acts->findById(self::ACCOUNT_ID, self::COMPANY_ID, $actId);
                $persistedIntentOpIdBeforeProxyma = $persistedAct?->financeOperationId;

                return [
                    'edo_package_id' => 'edo-pkg-'.$opId,
                    'signed_xml_file_id' => UuidV7::generate(),
                ];
            },
            txRunner: static fn (Closure $fn): mixed => $conn->transaction($fn),
            clock: $clock,
        );
        $dispatchOut1 = $dispatchAction->execute(new DispatchKs2Edo691Input(
            ks2ActId: $ks2Out->ks2ActId,
            sellerInn: '7701234567',
            sellerName: 'StroyGeneral LLC',
            buyerInn: '7709876543',
            buyerName: 'Zakazchik JSC',
            edoSenderId: '2BM-SENDER-01',
            edoReceiverId: '2BM-RECEIVER-01',
        ), $this->makeContext());
        self::assertSame(1, $proxymaCalls);
        self::assertSame(0, $observedTxLevelDuringProxyma, 'S04: Proxyma EDO dispatch must run outside DB tx.');
        self::assertNotNull($persistedIntentOpIdBeforeProxyma, 'S05: finance_operation_id intent must be persisted before Proxyma I/O.');

        // Retry reconciles already-dispatched package without re-invoking Proxyma
        $dispatchOut2 = $dispatchAction->execute(new DispatchKs2Edo691Input(
            ks2ActId: $ks2Out->ks2ActId,
            sellerInn: '7701234567',
            sellerName: 'StroyGeneral LLC',
            buyerInn: '7709876543',
            buyerName: 'Zakazchik JSC',
            edoSenderId: '2BM-SENDER-01',
            edoReceiverId: '2BM-RECEIVER-01',
        ), $this->makeContext());
        self::assertSame(1, $proxymaCalls, 'S05: Retry after dispatch must reconcile by persisted operationId without duplicate Proxyma call.');
        self::assertSame($dispatchOut1->edoPackageId, $dispatchOut2->edoPackageId);

        /** @var list<EventEnvelope> $outboxEvents */
        $outboxEvents = [];
        $outboxBridge = new FinanceDocumentOutboxBridge(static function (EventEnvelope $env) use (&$outboxEvents): void {
            $outboxEvents[] = $env;
        });

        $pdfFileId = UuidV7::generate();
        $finalizeAction = new FinalizeKs2ActAction(
            ks2Acts: $ks2Acts,
            sites: $sites,
            estimates: $estimates,
            outboxWriter: static function (EventEnvelope $env) use ($outboxBridge): void {
                // Verify compatibility with FinanceDocumentOutboxBridge::publishFromRawJson & outbox write
                $_published = $outboxBridge->publishFromRawJson(
                    json_encode($env->payload, JSON_THROW_ON_ERROR),
                    $env->occurredAt,
                    $env->actorId,
                    $env->activeRoleId,
                    $env->traceparent,
                );
            },
            db: $conn,
            typstPdfAndHoldRenderer: static function (string $actId, array $ctxPayload, DateTimeImmutable $holdUntil) use ($conn, $pdfFileId): string {
                ExternalIoGuard::assertOutsideTransaction($conn, 'test.typst_render');
                return $pdfFileId;
            },
            txRunner: static fn (Closure $fn): mixed => $conn->transaction($fn),
            clock: $clock,
        );

        $finOut = $finalizeAction->execute(new FinalizeKs2ActInput(
            ks2ActId: $ks2Out->ks2ActId,
            counterpartyInn: '7701234567',
            counterpartyKpp: '770101001',
            counterpartyName: 'Zakazchik JSC',
        ), $this->makeContext());

        self::assertSame('accepted_final', $finOut->status);
        self::assertSame($pdfFileId, $finOut->pdfFileId);
        self::assertStringStartsWith('2031-10-31', $finOut->statutoryHoldUntil);
        self::assertCount(1, $outboxEvents);
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $outboxEvents[0]->eventType);
        self::assertSame(60_000_00, $outboxEvents[0]->payload['total_net_minor']);
        self::assertSame(13_200_00, $outboxEvents[0]->payload['total_vat_minor']);
        self::assertSame(73_200_00, $outboxEvents[0]->payload['total_gross_minor']);

        // FOR UPDATE concurrency/idempotency guard: second finalize call must reject with 409 and emit 0 extra Outbox events
        try {
            $_dupFin = $finalizeAction->execute(new FinalizeKs2ActInput(
                ks2ActId: $ks2Out->ks2ActId,
                counterpartyInn: '7701234567',
                counterpartyKpp: '770101001',
                counterpartyName: 'Zakazchik JSC',
            ), $this->makeContext());
            self::fail('Expected 409 construction.ks2_already_finalized on duplicate finalize.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.ks2_already_finalized', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
        self::assertCount(1, $outboxEvents);
    }

    #[Test]
    public function rejectsKs2OverEstimateVolumeUnderConcurrentLoad(): void
    {
        $conn = $this->createConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-01T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $runSuffix = substr(UuidV7::generate(), -8);

        $siteOut = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-OVER-'.$runSuffix,
            name: 'Overclose Guard Site',
            wbsPath: 'site_over',
        ), $this->makeContext());

        $estOut = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $siteOut->siteId,
            estimateNumber: 'LS-OVER-'.$runSuffix,
            title: 'Limited Estimate',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            items: [
                new \FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateLineInput(
                    sectionCode: 'S1',
                    lineNo: 1,
                    normativeCode: 'COMM-01',
                    itemKind: 'work',
                    name: 'Excavation',
                    okeiUnitCode: '113',
                    unitLabel: 'м3',
                    quantityFixed6: '50.000000',
                    unitPriceNetMinor: 500_00,
                ),
            ],
        ), $this->makeContext());

        $items = $estimates->listItems(self::ACCOUNT_ID, self::COMPANY_ID, $estOut->estimateId);
        $woOut = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            orderNumber: 'WO-OVER-'.$runSuffix,
            title: 'Excavation WO',
            assigneeUserId: self::USER_ID,
            supervisorUserId: self::USER_ID,
            plannedStartDate: '2026-10-01',
            plannedEndDate: '2026-10-31',
        ), $this->makeContext());

        // First progress closes 40.000000 of 50.000000
        $prog1 = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
            ->execute(new SubmitWorkOrderProgressInput($woOut->workOrderId, $items[0]->id, '2026-10-10', '40.000000'), $this->makeContext());
        $_acc1 = (new AcceptWorkOrderProgressAction($workOrders, clock: $clock))
            ->execute(new AcceptWorkOrderProgressInput($prog1->progressId, 'accepted'), $this->makeContext());

        $ks2Base1 = new GenerateKs2ActInput(
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-OVER-1-'.$runSuffix,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            periodStart: '2026-10-01',
            periodEnd: '2026-10-15',
            actDate: '2026-10-15',
            progressIds: [$prog1->progressId],
        );
        $ks2Input1 = new GenerateKs2ActInput(
            siteId: $ks2Base1->siteId,
            estimateId: $ks2Base1->estimateId,
            actNumber: $ks2Base1->actNumber,
            accountingDirection: $ks2Base1->accountingDirection,
            counterpartyCompanyId: $ks2Base1->counterpartyCompanyId,
            periodStart: $ks2Base1->periodStart,
            periodEnd: $ks2Base1->periodEnd,
            actDate: $ks2Base1->actDate,
            progressIds: $ks2Base1->progressIds,
            approvalTicket: 'at1:'.GenerateKs2ActAction::computeConfirmationPayloadSha256($ks2Base1),
        );

        // Unapproved draft estimate must be rejected before generating KS-2
        try {
            $_draftFail = (new GenerateKs2ActAction($sites, $estimates, $workOrders, $ks2Acts, clock: $clock))
                ->execute($ks2Input1, $this->makeContext());
            self::fail('Expected 409 construction.estimate_not_approved on draft estimate.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.estimate_not_approved', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        $_approved = (new ApproveEstimateAction($estimates, clock: $clock))
            ->execute(new ApproveEstimateInput($estOut->estimateId), $this->makeContext());

        $_firstKs2 = (new GenerateKs2ActAction($sites, $estimates, $workOrders, $ks2Acts, clock: $clock))
            ->execute($ks2Input1, $this->makeContext());

        if ($conn instanceof ConstructionInMemoryPgConnection) {
            self::assertTrue($conn->sawForUpdateLock, 'Expected SELECT ... FOR UPDATE lock on cns_estimate_items.');
        }

        // Second progress attempts 15.000000 (40 + 15 = 55 > 50) -> must fail with 409 construction.estimate_volume_exceeded
        $prog2 = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
            ->execute(new SubmitWorkOrderProgressInput($woOut->workOrderId, $items[0]->id, '2026-10-20', '15.000000'), $this->makeContext());
        $_acc2 = (new AcceptWorkOrderProgressAction($workOrders, clock: $clock))
            ->execute(new AcceptWorkOrderProgressInput($prog2->progressId, 'accepted'), $this->makeContext());

        $ks2Base2 = new GenerateKs2ActInput(
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-OVER-2-'.$runSuffix,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            periodStart: '2026-10-16',
            periodEnd: '2026-10-31',
            actDate: '2026-10-31',
            progressIds: [$prog2->progressId],
        );
        $ks2Input2 = new GenerateKs2ActInput(
            siteId: $ks2Base2->siteId,
            estimateId: $ks2Base2->estimateId,
            actNumber: $ks2Base2->actNumber,
            accountingDirection: $ks2Base2->accountingDirection,
            counterpartyCompanyId: $ks2Base2->counterpartyCompanyId,
            periodStart: $ks2Base2->periodStart,
            periodEnd: $ks2Base2->periodEnd,
            actDate: $ks2Base2->actDate,
            progressIds: $ks2Base2->progressIds,
            approvalTicket: 'at1:'.GenerateKs2ActAction::computeConfirmationPayloadSha256($ks2Base2),
        );

        try {
            $_badKs2 = (new GenerateKs2ActAction($sites, $estimates, $workOrders, $ks2Acts, clock: $clock))
                ->execute($ks2Input2, $this->makeContext());
            self::fail('Expected 409 construction.estimate_volume_exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.estimate_volume_exceeded', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Direct DB constraint guard chk_cns_estimate_item_not_overclosed also rejects > quantity
        $this->expectException(PDOException::class);
        $estimates->updateItemClosedQuantity(self::ACCOUNT_ID, self::COMPANY_ID, $items[0]->id, '51.000000');
    }

    #[Test]
    public function blocksDeleteAndAmountMutationOfAcceptedFinalKs2(): void
    {
        $conn = $this->createConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $ks3Certs = new PgKs3CertificateRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-01T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $runSuffix = substr(UuidV7::generate(), -8);

        $siteOut = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput('SITE-402-'.$runSuffix, '402-FZ Site', 'site_402'), $this->makeContext());
        $estOut = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $siteOut->siteId,
            estimateNumber: 'LS-402-'.$runSuffix,
            title: '402-FZ Est',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            items: [
                new \FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateLineInput(
                    'S1', 1, 'C-01', 'work', 'Walling', '055', 'м2', '10.000000', 1000_00
                ),
            ],
        ), $this->makeContext());
        $_approved = (new ApproveEstimateAction($estimates, clock: $clock))
            ->execute(new ApproveEstimateInput($estOut->estimateId), $this->makeContext());

        $items = $estimates->listItems(self::ACCOUNT_ID, self::COMPANY_ID, $estOut->estimateId);
        $woOut = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            $siteOut->siteId, $estOut->estimateId, 'WO-402-'.$runSuffix, 'Walling WO', self::USER_ID, self::USER_ID, '2026-10-01', '2026-10-31'
        ), $this->makeContext());
        $prog = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
            ->execute(new SubmitWorkOrderProgressInput($woOut->workOrderId, $items[0]->id, '2026-10-10', '10.000000'), $this->makeContext());
        $_acc = (new AcceptWorkOrderProgressAction($workOrders, clock: $clock))
            ->execute(new AcceptWorkOrderProgressInput($prog->progressId, 'accepted'), $this->makeContext());

        // 0. Verify DELETE of a non-finalized (draft) KS-2 act SUCCEEDS (trigger must RETURN OLD on DELETE!)
        $draftAct = new Ks2Act(
            id: UuidV7::generate(),
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            siteId: $siteOut->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-DRAFT-DEL-'.$runSuffix,
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            periodStart: new DateTimeImmutable('2026-10-01', new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable('2026-10-15', new DateTimeZone('UTC')),
            actDate: new DateTimeImmutable('2026-10-15', new DateTimeZone('UTC')),
            status: KsDocumentStatus::Draft,
            totalNetMinor: 0,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: 0,
            totalGrossMinor: 0,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: null,
            financeOperationId: null,
            statutoryHoldUntil: null,
            createdBy: self::USER_ID,
            finalizedBy: null,
            finalizedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $ks2Acts->save($draftAct);
        $ks2Acts->deleteAct(self::ACCOUNT_ID, self::COMPANY_ID, $draftAct->id);
        self::assertNull($ks2Acts->findById(self::ACCOUNT_ID, self::COMPANY_ID, $draftAct->id), 'DELETE of non-finalized draft KS-2 must succeed.');

        $ks2Base = new GenerateKs2ActInput(
            $siteOut->siteId, $estOut->estimateId, 'KS2-402-1-'.$runSuffix, 'receivable_sale', self::COUNTERPARTY_ID,
            '2026-10-01', '2026-10-31', '2026-10-31', [$prog->progressId],
        );
        $ks2Input = new GenerateKs2ActInput(
            $ks2Base->siteId, $ks2Base->estimateId, $ks2Base->actNumber, $ks2Base->accountingDirection, $ks2Base->counterpartyCompanyId,
            $ks2Base->periodStart, $ks2Base->periodEnd, $ks2Base->actDate, $ks2Base->progressIds,
            approvalTicket: 'at1:'.GenerateKs2ActAction::computeConfirmationPayloadSha256($ks2Base),
        );
        $ks2Out = (new GenerateKs2ActAction($sites, $estimates, $workOrders, $ks2Acts, clock: $clock))
            ->execute($ks2Input, $this->makeContext());

        $ks3Out = (new GenerateKs3CertificateAction($sites, $ks2Acts, $ks3Certs, clock: $clock))
            ->execute(new GenerateKs3CertificateInput(
                siteId: $siteOut->siteId,
                certificateNumber: 'KS3-402-'.$runSuffix,
                accountingDirection: 'receivable_sale',
                counterpartyCompanyId: self::COUNTERPARTY_ID,
                periodStart: '2026-10-01',
                periodEnd: '2026-10-31',
                certificateDate: '2026-10-31',
                ks2ActIds: [$ks2Out->ks2ActId],
            ), $this->makeContext());

        $bridge = new FinanceDocumentOutboxBridge(static function (EventEnvelope $env): void {});
        $_finOut = (new FinalizeKs2ActAction($ks2Acts, $sites, $estimates, static function (EventEnvelope $env) use ($bridge): void {
            $_published = $bridge->publishFromRawJson(json_encode($env->payload, JSON_THROW_ON_ERROR), $env->occurredAt, $env->actorId, $env->activeRoleId, $env->traceparent);
        }, clock: $clock))
            ->execute(new FinalizeKs2ActInput($ks2Out->ks2ActId, '7701234567'), $this->makeContext());

        // 1. Lifecycle inspectPurgeBlockers() returns non-empty statutory hold list for BOTH KS-2 and KS-3
        $hook = new ConstructionLifecycleHook($ks2Acts, $ks3Certs, $clock);
        $blockers = $hook->inspectPurgeBlockers(self::ACCOUNT_ID);
        $blockerCodes = array_map(static fn ($b): string => $b->blockerCode, $blockers);
        self::assertContains('construction.ks2_statutory_hold_active', $blockerCodes);
        self::assertContains('construction.ks3_statutory_hold_active', $blockerCodes);
        self::assertNotEmpty($ks3Out->certificateId);

        // 2. DELETE rejected by trg_guard_finalized_ks2_immutability (SQLSTATE P0001)
        try {
            $ks2Acts->deleteAct(self::ACCOUNT_ID, self::COMPANY_ID, $ks2Out->ks2ActId);
            self::fail('Expected PDOException P0001 when deleting accepted_final KS-2.');
        } catch (PDOException $e) {
            self::assertSame('P0001', $e->getCode());
        }

        // 3. Status downgrade (`accepted_final -> draft`) rejected by trg_guard_finalized_ks2_immutability (SQLSTATE P0001)
        $finalAct = $ks2Acts->findById(self::ACCOUNT_ID, self::COMPANY_ID, $ks2Out->ks2ActId);
        self::assertNotNull($finalAct);
        $downgraded = new Ks2Act(
            id: $finalAct->id, accountId: $finalAct->accountId, companyId: $finalAct->companyId,
            siteId: $finalAct->siteId, estimateId: $finalAct->estimateId, actNumber: $finalAct->actNumber,
            revisionNo: $finalAct->revisionNo, supersedesKs2Id: $finalAct->supersedesKs2Id,
            accountingDirection: $finalAct->accountingDirection, counterpartyCompanyId: $finalAct->counterpartyCompanyId,
            periodStart: $finalAct->periodStart, periodEnd: $finalAct->periodEnd, actDate: $finalAct->actDate,
            status: KsDocumentStatus::Draft,
            totalNetMinor: $finalAct->totalNetMinor, vatRateCode: $finalAct->vatRateCode,
            totalVatMinor: $finalAct->totalVatMinor, totalGrossMinor: $finalAct->totalGrossMinor,
            currency: $finalAct->currency, edoFormatCode: $finalAct->edoFormatCode, edoPackageId: $finalAct->edoPackageId,
            signedXmlFileId: $finalAct->signedXmlFileId, pdfFileId: $finalAct->pdfFileId,
            documentJcsSha256: $finalAct->documentJcsSha256, financeOperationId: $finalAct->financeOperationId,
            statutoryHoldUntil: $finalAct->statutoryHoldUntil, createdBy: $finalAct->createdBy,
            finalizedBy: $finalAct->finalizedBy, finalizedAt: $finalAct->finalizedAt,
            createdAt: $finalAct->createdAt, updatedAt: $finalAct->updatedAt,
        );
        try {
            $ks2Acts->save($downgraded);
            self::fail('Expected PDOException P0001 on status downgrade from accepted_final.');
        } catch (PDOException $e) {
            self::assertSame('P0001', $e->getCode());
        }

        // 4. Shortening statutory_hold_until rejected by trg_guard_finalized_ks2_immutability (SQLSTATE P0001)
        $shortenedHold = new Ks2Act(
            id: $finalAct->id, accountId: $finalAct->accountId, companyId: $finalAct->companyId,
            siteId: $finalAct->siteId, estimateId: $finalAct->estimateId, actNumber: $finalAct->actNumber,
            revisionNo: $finalAct->revisionNo, supersedesKs2Id: $finalAct->supersedesKs2Id,
            accountingDirection: $finalAct->accountingDirection, counterpartyCompanyId: $finalAct->counterpartyCompanyId,
            periodStart: $finalAct->periodStart, periodEnd: $finalAct->periodEnd, actDate: $finalAct->actDate,
            status: $finalAct->status,
            totalNetMinor: $finalAct->totalNetMinor, vatRateCode: $finalAct->vatRateCode,
            totalVatMinor: $finalAct->totalVatMinor, totalGrossMinor: $finalAct->totalGrossMinor,
            currency: $finalAct->currency, edoFormatCode: $finalAct->edoFormatCode, edoPackageId: $finalAct->edoPackageId,
            signedXmlFileId: $finalAct->signedXmlFileId, pdfFileId: $finalAct->pdfFileId,
            documentJcsSha256: $finalAct->documentJcsSha256, financeOperationId: $finalAct->financeOperationId,
            statutoryHoldUntil: $now, createdBy: $finalAct->createdBy,
            finalizedBy: $finalAct->finalizedBy, finalizedAt: $finalAct->finalizedAt,
            createdAt: $finalAct->createdAt, updatedAt: $finalAct->updatedAt,
        );
        try {
            $ks2Acts->save($shortenedHold);
            self::fail('Expected PDOException P0001 when shortening statutory_hold_until.');
        } catch (PDOException $e) {
            self::assertSame('P0001', $e->getCode());
        }

        // 5. Amount mutation rejected by trg_guard_finalized_ks2_immutability (SQLSTATE P0001)
        $tampered = new Ks2Act(
            id: $finalAct->id,
            accountId: $finalAct->accountId,
            companyId: $finalAct->companyId,
            siteId: $finalAct->siteId,
            estimateId: $finalAct->estimateId,
            actNumber: $finalAct->actNumber,
            revisionNo: $finalAct->revisionNo,
            supersedesKs2Id: $finalAct->supersedesKs2Id,
            accountingDirection: $finalAct->accountingDirection,
            counterpartyCompanyId: $finalAct->counterpartyCompanyId,
            periodStart: $finalAct->periodStart,
            periodEnd: $finalAct->periodEnd,
            actDate: $finalAct->actDate,
            status: $finalAct->status,
            totalNetMinor: $finalAct->totalNetMinor + 100,
            vatRateCode: $finalAct->vatRateCode,
            totalVatMinor: $finalAct->totalVatMinor,
            totalGrossMinor: $finalAct->totalGrossMinor + 100,
            currency: $finalAct->currency,
            edoFormatCode: $finalAct->edoFormatCode,
            edoPackageId: $finalAct->edoPackageId,
            signedXmlFileId: $finalAct->signedXmlFileId,
            pdfFileId: $finalAct->pdfFileId,
            documentJcsSha256: $finalAct->documentJcsSha256,
            financeOperationId: $finalAct->financeOperationId,
            statutoryHoldUntil: $finalAct->statutoryHoldUntil,
            createdBy: $finalAct->createdBy,
            finalizedBy: $finalAct->finalizedBy,
            finalizedAt: $finalAct->finalizedAt,
            createdAt: $finalAct->createdAt,
            updatedAt: $finalAct->updatedAt,
        );

        try {
            $ks2Acts->save($tampered);
            self::fail('Expected PDOException P0001 when mutating accepted_final KS-2 totals.');
        } catch (PDOException $e) {
            self::assertSame('P0001', $e->getCode());
        }
    }

    #[Test]
    public function rejectsMcpGenerateKs2WithoutValidAt1ConfirmationTicket(): void
    {
        $ref = new ReflectionClass(GenerateKs2ActAction::class);
        $opAttrs = $ref->getAttributes(Operation::class);
        self::assertCount(1, $opAttrs);
        /** @var Operation $op */
        $op = $opAttrs[0]->newInstance();
        self::assertSame(HitlPolicy::REQUIRED_CONFIRMATION_GATE, $op->hitl);

        $mcpAttrs = $ref->getAttributes(ExposeMcp::class);
        self::assertCount(1, $mcpAttrs);
        /** @var ExposeMcp $mcp */
        $mcp = $mcpAttrs[0]->newInstance();
        self::assertSame('construction_generate_ks2_ks3', $mcp->name);

        $conn = new ConstructionInMemoryPgConnection();
        $action = new GenerateKs2ActAction(
            new PgSiteRepository($conn),
            new PgEstimateRepository($conn),
            new PgWorkOrderRepository($conn),
            new PgKs2ActRepository($conn),
        );

        // Missing approvalTicket (even if idempotencyKey starts with at1:) -> must fail with 428
        try {
            $_out = $action->execute(new GenerateKs2ActInput(
                siteId: UuidV7::generate(),
                estimateId: UuidV7::generate(),
                actNumber: 'KS2-NO-AT1',
                accountingDirection: 'receivable_sale',
                counterpartyCompanyId: self::COUNTERPARTY_ID,
                periodStart: '2026-10-01',
                periodEnd: '2026-10-31',
                actDate: '2026-10-31',
                progressIds: [UuidV7::generate()],
            ), $this->makeContext(idempotencyKey: 'at1:forged-in-idem-key', channel: 'mcp'));
            self::fail('Expected 428 construction.confirmation_required without approvalTicket.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        // Forged approvalTicket not matching payload JCS SHA-256 -> must fail with 428
        try {
            $_out2 = $action->execute(new GenerateKs2ActInput(
                siteId: UuidV7::generate(),
                estimateId: UuidV7::generate(),
                actNumber: 'KS2-FORGED-AT1',
                accountingDirection: 'receivable_sale',
                counterpartyCompanyId: self::COUNTERPARTY_ID,
                periodStart: '2026-10-01',
                periodEnd: '2026-10-31',
                actDate: '2026-10-31',
                progressIds: [UuidV7::generate()],
                approvalTicket: 'at1:forged-digest',
            ), $this->makeContext(channel: 'mcp'));
            self::fail('Expected 428 construction.confirmation_required for forged at1: ticket.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }
    }

    private function createConnection(): ConnectionInterface
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return new ConstructionInMemoryPgConnection();
        }

        $adminUser = getenv('FLEXCRM_TEST_PG_ADMIN_USER') ?: 'postgres';
        $adminPass = getenv('FLEXCRM_TEST_PG_ADMIN_PASSWORD');
        $adminPassStr = is_string($adminPass) ? $adminPass : '';

        // Propagate PDOException if FLEXCRM_TEST_PG_DSN is set.
        $pdo = new PDO($dsn, $adminUser, $adminPassStr, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_owner') THEN
                    CREATE ROLE crm_core_owner NOLOGIN;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_runtime') THEN
                    CREATE ROLE crm_core_runtime NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_worker') THEN
                    CREATE ROLE crm_core_worker NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_maintenance') THEN
                    CREATE ROLE crm_core_maintenance NOLOGIN;
                END IF;
            END $$;
            CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;
            CREATE OR REPLACE FUNCTION access.ctx_account_id() RETURNS uuid LANGUAGE sql STABLE PARALLEL SAFE
            SET search_path = pg_catalog, pg_temp AS $fn$
                SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            $fn$;
            CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids() RETURNS uuid[] LANGUAGE sql STABLE PARALLEL SAFE
            SET search_path = pg_catalog, pg_temp AS $fn$
                SELECT COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[],
                    CASE
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid]
                        ELSE ARRAY[]::uuid[]
                    END
                );
            $fn$;
            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_visible_company_ids() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $conn = new StatutoryPgPdoConnection($pdo, self::ACCOUNT_ID, self::COMPANY_ID);
        $schemaMig = require dirname(__DIR__, 2).'/migrations/vert-construction/2026_01_01_000100_create_vert_construction_schema.php';
        $rlsMig = require dirname(__DIR__, 2).'/migrations/vert-construction/2026_01_01_000200_apply_vert_construction_rls.php';
        (new ReflectionMethod($schemaMig, 'upTenant'))->invoke($schemaMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));
        (new ReflectionMethod($rlsMig, 'upTenant'))->invoke($rlsMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));

        return $conn;
    }

    private function makeContext(?string $idempotencyKey = null, string $channel = 'in_process'): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::USER_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base', 'app:construction'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: $idempotencyKey ?? 'idem-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 10_000_000_000,
            channel: $channel,
        );
    }
}

final class ConstructionInMemoryPgConnection implements ConnectionInterface
{
    public bool $sawForUpdateLock = false;
    private int $txLevel = 0;

    /** @var array<string, array<string, mixed>> */
    private array $sites = [];
    /** @var array<string, array<string, mixed>> */
    private array $estimates = [];
    /** @var array<string, array<string, mixed>> */
    private array $estimateItems = [];
    /** @var array<string, array<string, mixed>> */
    private array $workOrders = [];
    /** @var array<string, array<string, mixed>> */
    private array $progress = [];
    /** @var array<string, array<string, mixed>> */
    private array $ks2Acts = [];
    /** @var array<string, array<string, mixed>> */
    private array $ks2Lines = [];
    /** @var array<string, array<string, mixed>> */
    private array $ks3Certs = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }

    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
    {
        $rows = $this->select($query, $bindings, $useReadPdo);

        return $rows[0] ?? null;
    }

    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $sql = (string) $query;
        if (str_contains($sql, 'FOR UPDATE')) {
            $this->sawForUpdateLock = true;
        }

        if (str_contains($sql, 'FROM vert_construction.cns_sites')) {
            $id = (string) ($bindings[2] ?? '');
            return isset($this->sites[$id]) ? [(object) $this->sites[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_estimates')) {
            $id = (string) ($bindings[2] ?? '');
            return isset($this->estimates[$id]) ? [(object) $this->estimates[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_estimate_items')) {
            if (str_contains($sql, 'AND estimate_id = ?')) {
                $estId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->estimateItems as $item) {
                    if ($item['estimate_id'] === $estId) {
                        $out[] = (object) $item;
                    }
                }
                return $out;
            }
            if (str_contains($sql, 'AND id IN')) {
                $ids = array_slice($bindings, 2);
                $out = [];
                foreach ($ids as $id) {
                    if (isset($this->estimateItems[(string) $id])) {
                        $out[] = (object) $this->estimateItems[(string) $id];
                    }
                }
                return $out;
            }
        }

        if (str_contains($sql, 'FROM vert_construction.cns_work_orders')) {
            $id = (string) ($bindings[2] ?? '');
            return isset($this->workOrders[$id]) ? [(object) $this->workOrders[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_work_order_progress')) {
            if (str_contains($sql, 'AND id = ?')) {
                $id = (string) ($bindings[2] ?? '');
                return isset($this->progress[$id]) ? [(object) $this->progress[$id]] : [];
            }
            if (str_contains($sql, 'AND id IN')) {
                $ids = array_slice($bindings, 2);
                $out = [];
                foreach ($ids as $id) {
                    if (isset($this->progress[(string) $id])) {
                        $out[] = (object) $this->progress[(string) $id];
                    }
                }
                return $out;
            }
        }

        if (str_contains($sql, 'FROM vert_construction.cns_ks2_acts')) {
            if (str_contains($sql, "status = 'accepted_final'")) {
                $accId = (string) ($bindings[0] ?? '');
                $asOf = new DateTimeImmutable((string) ($bindings[1] ?? 'now'));
                $out = [];
                foreach ($this->ks2Acts as $act) {
                    if ($act['account_id'] === $accId && $act['status'] === 'accepted_final'
                        && $act['statutory_hold_until'] !== null
                        && new DateTimeImmutable((string) $act['statutory_hold_until']) > $asOf) {
                        $out[] = (object) $act;
                    }
                }
                return $out;
            }
            if (str_contains($sql, 'AND id = ?')) {
                $id = (string) ($bindings[2] ?? '');
                return isset($this->ks2Acts[$id]) ? [(object) $this->ks2Acts[$id]] : [];
            }
            if (str_contains($sql, 'AND id IN')) {
                $ids = array_slice($bindings, 2);
                $out = [];
                foreach ($ids as $id) {
                    if (isset($this->ks2Acts[(string) $id])) {
                        $out[] = (object) $this->ks2Acts[(string) $id];
                    }
                }
                return $out;
            }
            if (str_contains($sql, 'AND site_id = ?')) {
                $siteId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->ks2Acts as $act) {
                    if ($act['site_id'] === $siteId) {
                        $out[] = (object) $act;
                    }
                }
                return $out;
            }
        }

        if (str_contains($sql, 'FROM vert_construction.cns_ks2_lines')) {
            $ks2Id = (string) ($bindings[2] ?? '');
            $out = [];
            foreach ($this->ks2Lines as $line) {
                if ($line['ks2_act_id'] === $ks2Id) {
                    $out[] = (object) $line;
                }
            }
            return $out;
        }

        if (str_contains($sql, 'FROM vert_construction.cns_ks3_certificates')) {
            if (str_contains($sql, "status <> 'voided'")) {
                $accId = (string) ($bindings[0] ?? '');
                $asOf = new DateTimeImmutable((string) ($bindings[1] ?? 'now'));
                $out = [];
                foreach ($this->ks3Certs as $cert) {
                    if ($cert['account_id'] === $accId && $cert['status'] !== 'voided'
                        && $cert['statutory_hold_until'] !== null
                        && new DateTimeImmutable((string) $cert['statutory_hold_until']) > $asOf) {
                        $out[] = (object) $cert;
                    }
                }
                return $out;
            }
        }

        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return $this->statement($query, $bindings); }
    public function update($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function delete($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }

    public function statement($query, $bindings = []): bool
    {
        $sql = (string) $query;

        if (str_contains($sql, 'INSERT INTO vert_construction.cns_sites')) {
            $this->sites[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'parent_site_id' => $bindings[3], 'wbs_path' => $bindings[4], 'code' => $bindings[5],
                'name' => $bindings[6], 'site_kind' => $bindings[7], 'status' => $bindings[8],
                'address_text' => $bindings[9], 'cadastral_number' => $bindings[10],
                'customer_company_id' => $bindings[11], 'deal_id' => $bindings[12],
                'project_space_id' => $bindings[13], 'contract_budget_minor' => $bindings[14],
                'internal_cost_cap_minor' => $bindings[15], 'currency' => $bindings[16],
                'planned_start_date' => $bindings[17], 'planned_end_date' => $bindings[18],
                'owner_user_id' => $bindings[19], 'department_id' => $bindings[20],
                'dept_path' => $bindings[21], 'created_at' => $bindings[22], 'updated_at' => $bindings[23],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_estimates')) {
            $this->estimates[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_number' => $bindings[4], 'revision_no' => $bindings[5],
                'title' => $bindings[6], 'methodology' => $bindings[7], 'price_level_quarter' => $bindings[8],
                'status' => $bindings[9], 'validation_421pr_status' => $bindings[10],
                'validation_report_json' => $bindings[11], 'validated_at' => $bindings[12],
                'source_file_id' => $bindings[13], 'total_direct_cost_minor' => $bindings[14],
                'total_overhead_minor' => $bindings[15], 'total_estimated_profit_minor' => $bindings[16],
                'total_net_minor' => $bindings[17], 'vat_rate_code' => $bindings[18],
                'total_vat_minor' => $bindings[19], 'total_gross_minor' => $bindings[20],
                'internal_margin_minor' => $bindings[21], 'currency' => $bindings[22],
                'created_by' => $bindings[23], 'approved_by' => $bindings[24], 'approved_at' => $bindings[25],
                'created_at' => $bindings[26], 'updated_at' => $bindings[27],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_estimate_items')) {
            $this->estimateItems[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'estimate_id' => $bindings[3], 'section_code' => $bindings[4], 'line_no' => $bindings[5],
                'normative_code' => $bindings[6], 'item_kind' => $bindings[7], 'name' => $bindings[8],
                'okei_unit_code' => $bindings[9], 'unit_label' => $bindings[10], 'quantity' => $bindings[11],
                'unit_price_net_minor' => $bindings[12], 'overhead_bps' => $bindings[13],
                'profit_bps' => $bindings[14], 'line_net_minor' => $bindings[15],
                'internal_unit_cost_minor' => $bindings[16], 'closed_quantity_cumul' => $bindings[17],
            ];
        } elseif (str_contains($sql, 'UPDATE vert_construction.cns_estimate_items')) {
            $newCumul = (string) $bindings[0];
            $itemId = (string) $bindings[3];
            if (isset($this->estimateItems[$itemId])) {
                $limit = (string) $this->estimateItems[$itemId]['quantity'];
                if (BigDecimal::of($newCumul)->compareTo(BigDecimal::of($limit)) > 0) {
                    throw new PDOException('chk_cns_estimate_item_not_overclosed violated', 23514);
                }
                $this->estimateItems[$itemId]['closed_quantity_cumul'] = $newCumul;
            }
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_work_orders')) {
            $this->workOrders[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_id' => $bindings[4], 'order_number' => $bindings[5],
                'title' => $bindings[6], 'status' => $bindings[7], 'contractor_company_id' => $bindings[8],
                'assignee_user_id' => $bindings[9], 'supervisor_user_id' => $bindings[10],
                'planned_start_date' => $bindings[11], 'planned_end_date' => $bindings[12],
                'planned_amount_minor' => $bindings[13], 'created_at' => $bindings[14], 'updated_at' => $bindings[15],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_work_order_progress')) {
            $rawUuidArr = trim((string) $bindings[10], '{}');
            $files = $rawUuidArr === '' ? [] : explode(',', $rawUuidArr);
            $this->progress[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'work_order_id' => $bindings[4], 'estimate_item_id' => $bindings[5],
                'reported_date' => $bindings[6], 'reported_quantity' => $bindings[7],
                'accepted_quantity' => $bindings[8], 'acceptance_status' => $bindings[9],
                'evidence_file_ids_json' => json_encode($files, JSON_THROW_ON_ERROR),
                'submitted_by' => $bindings[11], 'reviewed_by' => $bindings[12], 'reviewed_at' => $bindings[13],
                'review_comment' => $bindings[14], 'included_in_ks2_id' => $bindings[15], 'created_at' => $bindings[16],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_ks2_acts')) {
            $id = (string) $bindings[0];
            $prev = $this->ks2Acts[$id] ?? null;
            if ($prev !== null && $prev['status'] === 'accepted_final') {
                $newStatus = (string) $bindings[13];
                if ($newStatus !== $prev['status'] && $newStatus !== 'superseded') {
                    $ex = new PDOException('construction.ks2_finalized_status_downgrade_forbidden');
                    $rp = new \ReflectionProperty(PDOException::class, 'code');
                    $rp->setValue($ex, 'P0001');
                    throw $ex;
                }
                $newHold = $bindings[25];
                $prevHold = $prev['statutory_hold_until'];
                if ($newHold === null
                    || ($prevHold !== null && new DateTimeImmutable((string) $newHold) < new DateTimeImmutable((string) $prevHold))) {
                    $ex = new PDOException('construction.ks2_statutory_hold_shorten_forbidden');
                    $rp = new \ReflectionProperty(PDOException::class, 'code');
                    $rp->setValue($ex, 'P0001');
                    throw $ex;
                }
                if ((int) $bindings[14] !== (int) $prev['total_net_minor']
                    || (int) $bindings[16] !== (int) $prev['total_vat_minor']
                    || (int) $bindings[17] !== (int) $prev['total_gross_minor']
                    || $bindings[23] !== $prev['document_jcs_sha256']) {
                    $ex = new PDOException('construction.ks2_finalized_immutable');
                    $rp = new \ReflectionProperty(PDOException::class, 'code');
                    $rp->setValue($ex, 'P0001');
                    throw $ex;
                }
            }
            $this->ks2Acts[$id] = [
                'id' => $id, 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_id' => $bindings[4], 'act_number' => $bindings[5],
                'revision_no' => $bindings[6], 'supersedes_ks2_id' => $bindings[7],
                'accounting_direction' => $bindings[8], 'counterparty_company_id' => $bindings[9],
                'period_start' => $bindings[10], 'period_end' => $bindings[11], 'act_date' => $bindings[12],
                'status' => $bindings[13], 'total_net_minor' => $bindings[14], 'vat_rate_code' => $bindings[15],
                'total_vat_minor' => $bindings[16], 'total_gross_minor' => $bindings[17],
                'currency' => $bindings[18], 'edo_format_code' => $bindings[19], 'edo_package_id' => $bindings[20],
                'signed_xml_file_id' => $bindings[21], 'pdf_file_id' => $bindings[22],
                'document_jcs_sha256' => $bindings[23], 'finance_operation_id' => $bindings[24],
                'statutory_hold_until' => $bindings[25], 'created_by' => $bindings[26],
                'finalized_by' => $bindings[27], 'finalized_at' => $bindings[28],
                'created_at' => $bindings[29], 'updated_at' => $bindings[30],
            ];
        } elseif (str_contains($sql, 'DELETE FROM vert_construction.cns_ks2_acts')) {
            $id = (string) $bindings[2];
            $prev = $this->ks2Acts[$id] ?? null;
            if ($prev !== null && $prev['status'] === 'accepted_final') {
                $ex = new PDOException('construction.ks2_statutory_hold_delete_forbidden');
                $rp = new \ReflectionProperty(PDOException::class, 'code');
                $rp->setValue($ex, 'P0001');
                throw $ex;
            }
            unset($this->ks2Acts[$id]);
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_ks2_lines')) {
            $this->ks2Lines[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'ks2_act_id' => $bindings[3], 'estimate_item_id' => $bindings[4], 'line_no' => $bindings[5],
                'normative_code' => $bindings[6], 'work_name' => $bindings[7], 'okei_unit_code' => $bindings[8],
                'quantity' => $bindings[9], 'unit_price_net_minor' => $bindings[10],
                'line_net_minor' => $bindings[11], 'line_vat_minor' => $bindings[12], 'line_gross_minor' => $bindings[13],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_ks3_certificates')) {
            $rawIds = trim((string) $bindings[11], '{}');
            $ids = $rawIds === '' ? [] : explode(',', $rawIds);
            $this->ks3Certs[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'certificate_number' => $bindings[4],
                'accounting_direction' => $bindings[5], 'counterparty_company_id' => $bindings[6],
                'period_start' => $bindings[7], 'period_end' => $bindings[8], 'certificate_date' => $bindings[9],
                'status' => $bindings[10], 'included_ks2_ids_json' => json_encode($ids, JSON_THROW_ON_ERROR),
                'cumulative_since_start_minor' => $bindings[12], 'cumulative_ytd_minor' => $bindings[13],
                'period_net_minor' => $bindings[14], 'period_vat_minor' => $bindings[15],
                'period_gross_minor' => $bindings[16], 'currency' => $bindings[17],
                'pdf_file_id' => $bindings[18], 'statutory_hold_until' => $bindings[19],
                'created_by' => $bindings[20], 'created_at' => $bindings[21],
            ];
        }

        return true;
    }

    public function affectingStatement($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function unprepared($query): bool { return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        ++$this->txLevel;
        try {
            return $callback($this);
        } finally {
            --$this->txLevel;
        }
    }

    public function beginTransaction(): void { ++$this->txLevel; }
    public function commit(): void { if ($this->txLevel > 0) { --$this->txLevel; } }
    public function rollBack($toLevel = null): void { if ($this->txLevel > 0) { --$this->txLevel; } }
    public function transactionLevel(): int { return $this->txLevel; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e92'; }
}

final class StatutoryPgPdoConnection implements ConnectionInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $accountId,
        private readonly string $companyId,
    ) {}

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return $this->select($query, $bindings, $useReadPdo)[0] ?? null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->fetchColumn();
    }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator
    {
        foreach ($this->select($query, $bindings, $useReadPdo) as $row) {
            yield $row;
        }
    }
    public function insert($query, $bindings = []): bool { return $this->statement($query, $bindings); }
    public function update($query, $bindings = []): int { return $this->affectingStatement($query, $bindings); }
    public function delete($query, $bindings = []): int { return $this->affectingStatement($query, $bindings); }
    public function statement($query, $bindings = []): bool
    {
        $stmt = $this->pdo->prepare((string) $query);

        return $stmt->execute($this->prepareBindings($bindings));
    }
    public function affectingStatement($query, $bindings = []): int
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->rowCount();
    }
    public function unprepared($query): bool { $this->pdo->exec((string) $query); return true; }
    public function prepareBindings(array $bindings): array
    {
        return array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, $bindings);
    }
    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        $own = ! $this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
            $this->applySessionGucs();
        }
        try {
            $res = $callback($this);
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $res;
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
        $this->applySessionGucs();
    }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack($toLevel = null): void { $this->pdo->rollBack(); }
    public function transactionLevel(): int { return $this->pdo->inTransaction() ? 1 : 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return (string) $this->pdo->query('SELECT current_database()')->fetchColumn(); }

    private function applySessionGucs(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                    pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                    pg_catalog.set_config('flexcrm.company_id', ?, true),
                    pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                    pg_catalog.set_config('flexcrm.read_verticals', 'construction', true),
                    pg_catalog.set_config('flexcrm.write_verticals', 'construction', true)"
        );
        if ($stmt !== false) {
            $stmt->execute([$this->accountId, $this->companyId, $this->companyId, '{'.$this->companyId.'}']);
        }
    }
}
