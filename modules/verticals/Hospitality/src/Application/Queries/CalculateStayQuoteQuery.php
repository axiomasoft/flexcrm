<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class CalculateStayQuoteInput
{
    public function __construct(
        public string $propertyId,
        public string $roomTypeId,
        public string $checkInDate,
        public string $checkOutDate,
        public ?string $ratePlanId = null,
    ) {}
}

final readonly class CalculateStayQuoteOutput
{
    public function __construct(
        public int $nightsCount,
        public int $netTotalMinor,
        public int $vatTotalMinor,
        public int $grossTotalMinor,
        public string $currencyCode,
    ) {}
}

#[Operation(
    id: 'hospitality.rates.calculate_stay_quote',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Calculate integer minor-unit room stay quote across seasonal rate windows.',
)]
#[ExposeMcp(
    name: 'hospitality_calculate_stay_quote',
    description: 'Calculate net, VAT, and gross total price in integer kopeks for a stay window and room type.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.rates.read')]
final readonly class CalculateStayQuoteQuery
{
    /**
     * @param ?Closure(string, string, string, string, string, ?string): array{nights: int, net_minor: int, vat_minor: int, gross_minor: int, currency: string} $quoteCalculator
     */
    public function __construct(
        private ?Closure $quoteCalculator = null,
    ) {}

    #[\NoDiscard]
    public function execute(CalculateStayQuoteInput $in, OperationContext $ctx): CalculateStayQuoteOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Calculating a stay quote requires an active company context.',
        );

        if ($this->quoteCalculator === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.quote_calculator_unbound',
                detail: 'Stay quote calculator is not bound.',
            );
        }

        $period = StayPeriod::fromDates($in->checkInDate, $in->checkOutDate);
        $res = ($this->quoteCalculator)(
            $companyId,
            $in->propertyId,
            $in->roomTypeId,
            $period->checkIn->format('Y-m-d'),
            $period->checkOut->format('Y-m-d'),
            $in->ratePlanId,
        );

        return new CalculateStayQuoteOutput(
            nightsCount: (int) $res['nights'],
            netTotalMinor: (int) $res['net_minor'],
            vatTotalMinor: (int) $res['vat_minor'],
            grossTotalMinor: (int) $res['gross_minor'],
            currencyCode: (string) $res['currency'],
        );
    }
}
