<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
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

final readonly class SearchRequestsInput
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

final readonly class LeadRequestSummaryItem
{
    public function __construct(
        public string $id,
        public string $pipelineId,
        public string $stageId,
        public string $title,
        public string $status,
        public ?string $sourceChannel = null,
        public int $version = 1,
    ) {}
}

final readonly class SearchRequestsOutput
{
    /**
     * @param list<LeadRequestSummaryItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'sales.requests.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Search inbound Sales requests in active scope.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/requests')]
#[ExposeWire(path: '/internal/v1/sales/requests/search', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_search_requests',
    description: 'Search inbound triage requests in Sales.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.request.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class SearchRequestsQuery
{
    public function __construct(
        private LeadRequestRepository $requests,
    ) {}

    #[\NoDiscard]
    public function execute(SearchRequestsInput $input, OperationContext $ctx): SearchRequestsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Searching requests requires an active company scope.',
        );

        $rows = $this->requests->search(
            $companyId,
            $input->query,
            $input->status,
            max(1, min(100, $input->limit)),
            $input->after,
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = new LeadRequestSummaryItem(
                id: (string) $row['id'],
                pipelineId: (string) $row['pipeline_id'],
                stageId: (string) $row['stage_id'],
                title: (string) ($row['title'] ?? $row['subject'] ?? ''),
                status: (string) ($row['status'] ?? 'new'),
                sourceChannel: isset($row['source_channel']) && is_string($row['source_channel']) ? $row['source_channel'] : null,
                version: (int) ($row['version'] ?? 1),
            );
        }

        return new SearchRequestsOutput(items: $items);
    }
}
