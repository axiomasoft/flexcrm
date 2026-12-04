<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Queries;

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

final readonly class GetFolioStatementInput
{
    public function __construct(
        #[FromRoute('folioId')]
        public string $folioId,
    ) {}
}

final readonly class GetFolioStatementOutput
{
    /**
     * @param list<array<string, int|string>> $charges
     */
    public function __construct(
        public string $folioId,
        public string $reservationId,
        public string $folioNumber,
        public string $status,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $paidMinor,
        public string $currency,
        public ?string $financeOperationId,
        public array $charges,
    ) {}
}

#[Operation(
    id: 'hospitality.folios.get_statement',
    mutation: false,
    idempotency: IdempotencyPolicy::OPTIONAL,
    transactional: true,
    summary: 'Get a guest folio statement with itemized net, VAT, and gross ledger lines',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/hospitality/folios/{folioId}')]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.folios.read', resourceParam: 'folioId', entityType: 'hospitality.folio')]
final readonly class GetFolioStatementQuery
{
    public function __construct(
        private FolioRepository $folios,
    ) {}

    #[\NoDiscard]
    public function execute(GetFolioStatementInput $in, OperationContext $ctx): GetFolioStatementOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Reading a folio statement requires an active company context.',
        );

        $folio = $this->folios->findById($companyId, $in->folioId)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.folio_not_found',
                detail: sprintf('Folio "%s" was not found.', $in->folioId),
            );

        $chargeRows = [];
        foreach ($this->folios->listCharges($companyId, $folio->id) as $charge) {
            $chargeRows[] = [
                'charge_id' => $charge->id,
                'charge_date' => $charge->chargeDate,
                'service_code' => $charge->serviceCode,
                'description' => $charge->description,
                'quantity_fixed6' => $charge->quantityFixed6,
                'unit_price_net_minor' => $charge->unitPriceNetMinor,
                'net_minor' => $charge->netMinor,
                'vat_rate_code' => $charge->vatRateCode,
                'vat_minor' => $charge->vatMinor,
                'gross_minor' => $charge->grossMinor,
            ];
        }

        return new GetFolioStatementOutput(
            folioId: $folio->id,
            reservationId: $folio->reservationId,
            folioNumber: $folio->folioNumber,
            status: $folio->status,
            totalNetMinor: $folio->totalNetMinor,
            totalVatMinor: $folio->totalVatMinor,
            totalGrossMinor: $folio->totalGrossMinor,
            paidMinor: $folio->paidMinor,
            currency: $folio->currency,
            financeOperationId: $folio->financeOperationId,
            charges: $chargeRows,
        );
    }
}
