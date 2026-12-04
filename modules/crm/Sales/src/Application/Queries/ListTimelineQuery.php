<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListTimelineInput
{
    public function __construct(
        #[FromRoute]
        public string $entityType,
        #[FromRoute]
        public string $entityId,
        #[FromQuery]
        public int $limit = 50,
        #[FromQuery]
        public ?string $beforeOccurredAt = null,
    ) {}
}

final readonly class TimelineEntryItem
{
    public function __construct(
        public string $id,
        public string $entityType,
        public string $entityId,
        public string $entryKind,
        public string $visibilityScope,
        public string $payloadJson,
        public ?string $authorUserId = null,
        public ?string $occurredAt = null,
    ) {}
}

final readonly class ListTimelineOutput
{
    /**
     * @param list<TimelineEntryItem> $entries
     */
    public function __construct(
        public array $entries,
    ) {}
}

#[Operation(
    id: 'sales.timeline.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List monthly-partitioned Sales timeline entries for an entity.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sales/entities/{entityType}/{entityId}/timeline')]
#[ExposeWire(path: '/internal/v1/sales/timeline/list', allowedCallers: ['crm', 'ai', 'messenger'], mutation: false)]
#[ExposeMcp(
    name: 'sales_list_timeline',
    description: 'List chronological timeline entries for a Sales entity.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.entity.view', resourceParam: 'entityId')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class ListTimelineQuery
{
    public function __construct(
        private TimelineRepository $timeline,
    ) {}

    #[\NoDiscard]
    public function execute(ListTimelineInput $input, OperationContext $ctx): ListTimelineOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Listing timeline requires an active company scope.',
        );

        $rows = $this->timeline->listTimeline(
            $companyId,
            $input->entityType,
            $input->entityId,
            max(1, min(200, $input->limit)),
            $input->beforeOccurredAt,
        );

        $items = [];
        foreach ($rows as $row) {
            $payload = $row['payload_json'] ?? [];
            $payloadStr = is_string($payload)
                ? $payload
                : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $items[] = new TimelineEntryItem(
                id: (string) $row['id'],
                entityType: (string) $row['entity_type'],
                entityId: (string) $row['entity_id'],
                entryKind: (string) ($row['entry_kind'] ?? $row['entry_type'] ?? ''),
                visibilityScope: (string) ($row['visibility_scope'] ?? 'internal_team'),
                payloadJson: $payloadStr,
                authorUserId: isset($row['actor_id']) && is_string($row['actor_id']) ? $row['actor_id'] : null,
                occurredAt: isset($row['occurred_at']) && is_string($row['occurred_at']) ? $row['occurred_at'] : null,
            );
        }

        return new ListTimelineOutput(entries: $items);
    }
}
