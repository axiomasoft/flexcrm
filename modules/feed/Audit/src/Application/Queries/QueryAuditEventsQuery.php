<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{AuditEventRecordDto, QueryAuditEventsInput, QueryAuditEventsOutput};
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'audit.events.query',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Query immutable audit log entries in the active company or account scope.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/audit/events')]
#[ExposeWire(path: '/internal/v1/audit/events/query', allowedCallers: ['feed', 'ai'], mutation: false)]
#[ExposeMcp(name: 'audit_query_events', description: 'Search and paginate WORM audit log records.', readOnlyHint: true)]
#[RequiresPermission('audit.log.view')]
#[RequiresEntitlement(featureKey: 'audit.core.enabled', appSlot: 'plan:base')]
final readonly class QueryAuditEventsQuery
{
    public function __construct(private ?AuditLogRepository $log = null) {}

    #[\NoDiscard]
    public function execute(QueryAuditEventsInput $input, OperationContext $ctx): QueryAuditEventsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_limit', 'Audit query limit must be between 1 and 100.');
        }
        if ($this->log === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.log_unavailable', 'Audit log repository is unavailable.');
        }

        /** @var list<AuditEventRecordDto> $items */
        $items = [];

        return new QueryAuditEventsOutput($items, null);
    }
}
