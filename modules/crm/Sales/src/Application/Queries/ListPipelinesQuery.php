<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListPipelinesInput
{
    public function __construct(
        public bool $includeStages = true,
    ) {}
}

final readonly class PipelineStageSummary
{
    public function __construct(
        public string $id,
        public string $code,
        public string $title,
        public string $semantics,
        public int $sortOrder,
    ) {}
}

final readonly class PipelineSummaryItem
{
    /**
     * @param list<PipelineStageSummary> $stages
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $title,
        public string $leadMode,
        public array $stages = [],
    ) {}
}

final readonly class ListPipelinesOutput
{
    /**
     * @param list<PipelineSummaryItem> $pipelines
     */
    public function __construct(
        public array $pipelines,
    ) {}
}

#[Operation(
    id: 'sales.pipelines.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List Sales pipelines and stages with lead_mode.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/pipelines')]
#[ExposeWire(path: '/internal/v1/sales/pipelines/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_list_pipelines',
    description: 'List Sales pipelines, ordered stages, and configured lead_mode.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.pipeline.view')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class ListPipelinesQuery
{
    public function __construct(
        private PipelineRepository $pipelines,
    ) {}

    #[\NoDiscard]
    public function execute(ListPipelinesInput $input, OperationContext $ctx): ListPipelinesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Listing pipelines requires an active company scope.',
        );

        $rows = $this->pipelines->listPipelinesWithStages($companyId);
        $items = [];
        foreach ($rows as $entry) {
            $p = $entry['pipeline'];
            $stages = [];
            if ($input->includeStages) {
                foreach ($entry['stages'] as $s) {
                    $stages[] = new PipelineStageSummary(
                        id: (string) $s['id'],
                        code: (string) $s['code'],
                        title: (string) ($s['title'] ?? $s['name'] ?? ''),
                        semantics: (string) ($s['semantics'] ?? 'open'),
                        sortOrder: (int) ($s['sort_order'] ?? 100),
                    );
                }
            }
            $items[] = new PipelineSummaryItem(
                id: (string) $p['id'],
                code: (string) $p['code'],
                title: (string) ($p['title'] ?? $p['name'] ?? ''),
                leadMode: (string) ($p['lead_mode'] ?? 'optional'),
                stages: $stages,
            );
        }

        return new ListPipelinesOutput(pipelines: $items);
    }
}
