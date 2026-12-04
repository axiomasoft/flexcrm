<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Policies\StayQuoteCalculator;

final readonly class PostFolioChargeInput
{
    public function __construct(
        #[FromRoute('folioId')]
        public string $folioId,
        public string $chargeDate,
        public string $serviceCode,
        public string $description,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public ?string $vatRateCode = null,
    ) {}
}

final readonly class PostFolioChargeOutput
{
    public function __construct(
        public string $chargeId,
        public string $folioId,
        public int $netMinor,
        public string $vatRateCode,
        public int $vatMinor,
        public int $grossMinor,
        public int $folioTotalGrossMinor,
    ) {}
}

#[Operation(
    id: 'hospitality.folios.post_charge',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: true,
    summary: 'Post a folio service charge (0% accommodation or 22% ancillary) using Brick\Math exact arithmetic',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/hospitality/folios/{folioId}/charges', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.folios.write', resourceParam: 'folioId', entityType: 'hospitality.folio')]
final readonly class PostFolioChargeAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private FolioRepository $folios,
        private StayQuoteCalculator $calculator = new StayQuoteCalculator(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(PostFolioChargeInput $in, OperationContext $ctx): PostFolioChargeOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Posting a folio charge requires an active company context.',
        );

        $folio = $this->folios->findById($companyId, $in->folioId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.folio_not_found',
                detail: sprintf('Folio "%s" was not found.', $in->folioId),
            );

        if ($folio->status !== 'open') {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.folio_not_open',
                detail: sprintf('Cannot post charges to folio "%s" in status "%s".', $folio->folioNumber, $folio->status),
                httpStatusOverride: 409,
            );
        }

        $calc = $this->calculator->calculateChargeTotals(
            serviceCode: $in->serviceCode,
            quantityFixed6: $in->quantityFixed6,
            unitPriceNetMinor: $in->unitPriceNetMinor,
            explicitVatRateCode: $in->vatRateCode,
            currency: $folio->currency,
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $charge = $this->folios->appendCharge(new FolioCharge(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            folioId: $folio->id,
            chargeDate: $in->chargeDate,
            serviceCode: $in->serviceCode,
            description: $in->description,
            quantityFixed6: $in->quantityFixed6,
            unitPriceNetMinor: $in->unitPriceNetMinor,
            netMinor: $calc['net_minor'],
            vatRateCode: $calc['vat_rate_code'],
            vatMinor: $calc['vat_minor'],
            grossMinor: $calc['gross_minor'],
            createdBy: $ctx->actorUserId->value,
            createdAt: $now,
        ));

        $updatedFolio = $this->folios->saveFolio(
            $folio->withAddedTotals($charge->netMinor, $charge->vatMinor, $charge->grossMinor),
        );

        return new PostFolioChargeOutput(
            chargeId: $charge->id,
            folioId: $updatedFolio->id,
            netMinor: $charge->netMinor,
            vatRateCode: $charge->vatRateCode,
            vatMinor: $charge->vatMinor,
            grossMinor: $charge->grossMinor,
            folioTotalGrossMinor: $updatedFolio->totalGrossMinor,
        );
    }
}
