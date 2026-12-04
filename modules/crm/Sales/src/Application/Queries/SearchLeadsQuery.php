<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRepository;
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

final readonly class SearchLeadsInput
{
    public function __construct(
        #[FromQuery]
        public ?string $query = null,
        #[FromQuery]
        public ?string $status = null,
        #[FromQuery]
        public int $limit = 25,
        #[FromQuery]
        public ?string $after = null,
    ) {}
}

final readonly class LeadSummaryItem
{
    public function __construct(
        public string $id,
        public string $pipelineId,
        public string $stageId,
        public string $title,
        public string $status,
        public int $estimatedAmountMinor,
        public string $currency,
        public int $version = 1,
    ) {}
}

final readonly class SearchLeadsOutput
{
    /**
     * @param list<LeadSummaryItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'sales.leads.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Search Sales leads in active scope.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/leads')]
#[ExposeWire(path: '/internal/v1/sales/leads/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_search_leads',
    description: 'Search Sales leads in active scope.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.lead.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class SearchLeadsQuery
{
    public function __construct(
        private LeadRepository $leads,
    ) {}

    #[\NoDiscard]
    public function execute(SearchLeadsInput $input, OperationContext $ctx): SearchLeadsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Searching leads requires an active company scope.',
        );

        $rows = $this->leads->search(
            $companyId,
            $input->query,
            $input->status,
            max(1, min(100, $input->limit)),
            $input->after,
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = new LeadSummaryItem(
                id: (string) $row['id'],
                pipelineId: (string) $row['pipeline_id'],
                stageId: (string) $row['stage_id'],
                title: (string) ($row['title'] ?? $row['name'] ?? ''),
                status: (string) ($row['status'] ?? 'open'),
                estimatedAmountMinor: (int) ($row['estimated_amount_minor'] ?? $row['amount_minor'] ?? 0),
                currency: (string) ($row['currency'] ?? $row['amount_currency'] ?? 'RUB'),
                version: (int) ($row['version'] ?? 1),
            );
        }

        return new SearchLeadsOutput(items: $items);
    }
}
