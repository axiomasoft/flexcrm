<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\PipelineRepository;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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
