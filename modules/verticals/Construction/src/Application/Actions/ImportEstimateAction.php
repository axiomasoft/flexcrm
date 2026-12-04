<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Estimate;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;
use FlexCrm\Verticals\Construction\Domain\Policies\Ks3CumulativeCalculator;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;

final readonly class ImportEstimateLineInput
{
    public function __construct(
        public string $sectionCode,
        public int $lineNo,
        public string $normativeCode,
        public string $itemKind,
        public string $name,
        public string $okeiUnitCode,
        public string $unitLabel,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $overheadBps = 0,
        public int $profitBps = 0,
        public int $internalUnitCostMinor = 0,
    ) {}
}

final readonly class ImportEstimateInput
{
    /**
     * @param list<ImportEstimateLineInput> $items
     */
    public function __construct(
        public string $siteId,
        public string $estimateNumber,
        public string $title,
        public string $methodology,
        public string $priceLevelQuarter,
        public ?string $sourceFileId = null,
        public string $vatRateCode = 'vat_22',
        public int $internalMarginMinor = 0,
        public string $currency = 'RUB',
        public array $items = [],
    ) {}
}

final readonly class ImportEstimateOutput
{
    public function __construct(
        public string $estimateId,
        public string $estimateNumber,
        public int $revisionNo,
        public string $status,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $itemsCount,
    ) {}
}

#[Operation(
    id: 'construction.estimates.import',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 8000,
    summary: 'Import a construction estimate and line items into vert_construction.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/estimates/import', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.estimates.import')]
final readonly class ImportEstimateAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private Ks3CumulativeCalculator $calculator = new Ks3CumulativeCalculator(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(ImportEstimateInput $input, OperationContext $ctx): ImportEstimateOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Importing estimates requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $input->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $input->siteId),
            );
        }

        $methodology = EstimateMethodology::from($input->methodology);
        $vatCode = VatRateCode::from($input->vatRateCode);
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $estimateId = UuidV7::generate();

        $entities = [];
        $lineNets = [];
        $directCostMinor = 0;

        foreach ($input->items as $itemInput) {
            if (! in_array($itemInput->itemKind, EstimateItem::ITEM_KINDS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'construction.invalid_estimate_item_kind',
                    detail: sprintf('Unsupported estimate item_kind "%s".', $itemInput->itemKind),
                );
            }

            $lineNet = $this->calculator->computeLineNetMinor($itemInput->quantityFixed6, $itemInput->unitPriceNetMinor);
            $lineNets[] = $lineNet;
            $directCostMinor += $lineNet;

            $entities[] = new EstimateItem(
                id: UuidV7::generate(),
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                estimateId: $estimateId,
                sectionCode: $itemInput->sectionCode,
                lineNo: $itemInput->lineNo,
                normativeCode: $itemInput->normativeCode,
                itemKind: $itemInput->itemKind,
                name: $itemInput->name,
                okeiUnitCode: $itemInput->okeiUnitCode,
                unitLabel: $itemInput->unitLabel,
                quantityFixed6: $itemInput->quantityFixed6,
                unitPriceNetMinor: $itemInput->unitPriceNetMinor,
                overheadBps: $itemInput->overheadBps,
                profitBps: $itemInput->profitBps,
                lineNetMinor: $lineNet,
                internalUnitCostMinor: $itemInput->internalUnitCostMinor,
                closedQuantityCumulFixed6: '0.000000',
            );
        }

        $totalNet = 0;
        $totalVat = 0;
        $totalGross = 0;
        if ($lineNets !== []) {
            $allocated = $this->calculator->allocateVatHamilton($lineNets, Ks3CumulativeCalculator::vatRateBps($vatCode));
            $totalNet = $allocated['total_net_minor'];
            $totalVat = $allocated['total_vat_minor'];
            $totalGross = $allocated['total_gross_minor'];
        }

        $estimate = new Estimate(
            id: $estimateId,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $site->id,
            estimateNumber: trim($input->estimateNumber),
            revisionNo: 1,
            title: trim($input->title),
            methodology: $methodology,
            priceLevelQuarter: trim($input->priceLevelQuarter),
            status: 'draft',
            validation421PrStatus: 'pending',
            validationReportJson: [],
            validatedAt: null,
            sourceFileId: $input->sourceFileId,
            totalDirectCostMinor: $directCostMinor,
            totalOverheadMinor: 0,
            totalEstimatedProfitMinor: 0,
            totalNetMinor: $totalNet,
            vatRateCode: $vatCode,
            totalVatMinor: $totalVat,
            totalGrossMinor: $totalGross,
            internalMarginMinor: $input->internalMarginMinor,
            currency: $input->currency,
            createdBy: $ctx->actorUserId->value,
            approvedBy: null,
            approvedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        $this->estimates->saveEstimateWithItems($estimate, $entities);

        return new ImportEstimateOutput(
            estimateId: $estimate->id,
            estimateNumber: $estimate->estimateNumber,
            revisionNo: $estimate->revisionNo,
            status: $estimate->status,
            totalNetMinor: $estimate->totalNetMinor,
            totalVatMinor: $estimate->totalVatMinor,
            totalGrossMinor: $estimate->totalGrossMinor,
            itemsCount: count($entities),
        );
    }
}
