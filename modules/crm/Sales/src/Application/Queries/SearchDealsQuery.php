<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchDealsInput
{
    public function __construct(
        #[FromQuery]
        public ?string $query = null,
        #[FromQuery]
        public ?string $pipelineId = null,
        #[FromQuery]
        public ?string $stageId = null,
        #[FromQuery]
        public int $limit = 25,
        #[FromQuery]
        public ?string $after = null,
    ) {}
}

final readonly class DealSummaryItem
{
    public function __construct(
        public string $id,
        public string $pipelineId,
        public string $stageId,
        public string $title,
        public string $status,
        public int $amountMinor,
        public string $amountCurrency,
        public int $version = 1,
    ) {}
}

final readonly class SearchDealsOutput
{
    /**
     * @param list<DealSummaryItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'sales.deals.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Search Sales deals with FLS anti-oracle filtering.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/deals')]
#[ExposeWire(path: '/internal/v1/sales/deals/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_search_deals',
    description: 'Search Sales deals in active scope with FLS anti-oracle guarantees.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.deal.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class SearchDealsQuery
{
    public function __construct(
        private DealRepository $deals,
    ) {}

    #[\NoDiscard]
    public function execute(SearchDealsInput $input, OperationContext $ctx): SearchDealsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Searching deals requires an active company scope.',
        );

        $rows = $this->deals->search(
            $companyId,
            $input->query,
            $input->pipelineId,
            $input->stageId,
            max(1, min(100, $input->limit)),
            $input->after,
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = new DealSummaryItem(
                id: (string) $row['id'],
                pipelineId: (string) $row['pipeline_id'],
                stageId: (string) $row['stage_id'],
                title: (string) ($row['title'] ?? $row['name'] ?? ''),
                status: (string) ($row['status'] ?? 'open'),
                amountMinor: (int) ($row['amount_minor'] ?? 0),
                amountCurrency: (string) ($row['amount_currency'] ?? 'RUB'),
                version: (int) ($row['version'] ?? 1),
            );
        }

        return new SearchDealsOutput(items: $items);
    }
}
