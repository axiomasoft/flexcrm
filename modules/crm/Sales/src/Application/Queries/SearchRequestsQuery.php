<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\LeadRequestRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\FromQuery;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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
