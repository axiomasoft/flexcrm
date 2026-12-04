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

final readonly class GetPipelineAnalyticsInput
{
    public function __construct(
        #[FromQuery]
        public ?string $pipelineId = null,
    ) {}
}

final readonly class StageAnalyticsBucket
{
    public function __construct(
        public string $stageId,
        public int $dealCount,
        public int $totalAmountMinor,
        public string $currency,
    ) {}
}

final readonly class GetPipelineAnalyticsOutput
{
    /**
     * @param list<StageAnalyticsBucket> $stages
     */
    public function __construct(
        public int $totalDeals,
        public int $wonDeals,
        public int $totalAmountMinor,
        public string $currency,
        public array $stages = [],
    ) {}
}

#[Operation(
    id: 'sales.analytics.get_pipeline',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Aggregate pipeline conversion and revenue analytics in integer minor units.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/analytics/pipelines')]
#[ExposeWire(path: '/internal/v1/sales/analytics/get-pipeline', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'sales_get_pipeline_analytics',
    description: 'Read Sales pipeline funnel analytics and integer minor-unit totals.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.analytics.view')]
#[RequiresEntitlement(featureKey: 'sales.analytics.enabled', appSlot: 'plan:base')]
final readonly class GetPipelineAnalyticsQuery
{
    public function __construct(
        private DealRepository $deals,
    ) {}

    #[\NoDiscard]
    public function execute(GetPipelineAnalyticsInput $input, OperationContext $ctx): GetPipelineAnalyticsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Reading pipeline analytics requires an active company scope.',
        );

        $stats = $this->deals->pipelineAnalytics($companyId, $input->pipelineId);
        $stages = [];
        if (isset($stats['stages']) && is_array($stats['stages'])) {
            foreach ($stats['stages'] as $bucket) {
                if (! is_array($bucket)) {
                    continue;
                }
                $stages[] = new StageAnalyticsBucket(
                    stageId: (string) ($bucket['stage_id'] ?? ''),
                    dealCount: (int) ($bucket['deal_count'] ?? 0),
                    totalAmountMinor: (int) ($bucket['total_amount_minor'] ?? 0),
                    currency: (string) ($bucket['currency'] ?? 'RUB'),
                );
            }
        }

        return new GetPipelineAnalyticsOutput(
            totalDeals: (int) ($stats['total_deals'] ?? 0),
            wonDeals: (int) ($stats['won_deals'] ?? 0),
            totalAmountMinor: (int) ($stats['total_amount_minor'] ?? 0),
            currency: (string) ($stats['currency'] ?? 'RUB'),
            stages: $stages,
        );
    }
}
