<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;

final readonly class GetEstimateDetailsInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $estimateId,
        #[FromQuery('sort_by')]
        public ?string $sortBy = null,
        #[FromQuery('filter_by')]
        public ?string $filterBy = null,
    ) {}
}

final readonly class GetEstimateDetailsOutput
{
    /**
     * @param list<array<string, string|int|null>> $items
     */
    public function __construct(
        public string $estimateId,
        public string $estimateNumber,
        public string $methodology,
        public string $status,
        public string $validation421PrStatus,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public ?int $internalMarginMinor,
        public array $items,
    ) {}
}

#[Operation(
    id: 'construction.estimates.details',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Retrieve construction estimate details and items (internal app:construction seat only).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/estimates/{id}', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.estimates.view', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class GetEstimateDetailsQuery
{
    /**
     * @param ?Closure(OperationContext): ?string $rolePresetResolver Resolves server-side verified role preset key
     */
    public function __construct(
        private EstimateRepository $estimates,
        private ?Closure $rolePresetResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetEstimateDetailsInput $input, OperationContext $ctx): GetEstimateDetailsOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Viewing internal estimates requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $rolePreset = $this->rolePresetResolver !== null ? ($this->rolePresetResolver)($ctx) : null;
        $hideInternalCosts = EstimateVolumeGuard::shouldHideInternalCosts(false, $rolePreset);

        if ($hideInternalCosts) {
            foreach ([$input->filterBy, $input->sortBy] as $candidate) {
                if ($candidate !== null && in_array(strtolower(trim($candidate)), EstimateVolumeGuard::HIDDEN_INTERNAL_COST_FIELDS, true)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'access.fls_oracle_blocked',
                        detail: sprintf('Filtering or sorting by FLS-hidden field "%s" is blocked.', $candidate),
                        httpStatusOverride: 403,
                    );
                }
            }
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $input->estimateId);
        if ($estimate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: sprintf('Estimate "%s" was not found.', $input->estimateId),
            );
        }

        $items = $this->estimates->listItems($ctx->accountId->value, $companyId, $estimate->id);
        $mapped = [];
        foreach ($items as $item) {
            $mapped[] = [
                'id' => $item->id,
                'line_no' => $item->lineNo,
                'normative_code' => $item->normativeCode,
                'name' => $item->name,
                'quantity' => $item->quantityFixed6,
                'closed_quantity_cumul' => $item->closedQuantityCumulFixed6,
                'unit_price_net_minor' => $item->unitPriceNetMinor,
                'line_net_minor' => $item->lineNetMinor,
                'internal_unit_cost_minor' => $hideInternalCosts ? null : $item->internalUnitCostMinor,
            ];
        }

        return new GetEstimateDetailsOutput(
            estimateId: $estimate->id,
            estimateNumber: $estimate->estimateNumber,
            methodology: $estimate->methodology->value,
            status: $estimate->status,
            validation421PrStatus: $estimate->validation421PrStatus,
            totalNetMinor: $estimate->totalNetMinor,
            totalVatMinor: $estimate->totalVatMinor,
            totalGrossMinor: $estimate->totalGrossMinor,
            internalMarginMinor: $hideInternalCosts ? null : $estimate->internalMarginMinor,
            items: $mapped,
        );
    }
}
