<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{AuditEventRecordDto, QueryAuditEventsInput, QueryAuditEventsOutput};
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Support\AuditOperationScope;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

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
#[ExposeMcp(name: 'audit_events_query', description: 'Search and paginate WORM audit log records.', readOnlyHint: true)]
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
        if ($input->entityId !== null && !Uuid::isValid($input->entityId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_entity_id', 'Audit entityId filter must be a valid UUID.');
        }
        if ($this->log === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.log_unavailable', 'Audit log repository is unavailable.');
        }

        [$cursorCreatedAt, $cursorSeq] = self::decodeCursor($input->cursor);
        $scope = AuditOperationScope::fromContext($ctx);
        $rows = $this->log->page($scope, $cursorCreatedAt, $cursorSeq, $input->limit + 1);

        $hasNext = count($rows) > $input->limit;
        $rows = array_slice($rows, 0, $input->limit);
        $last = $hasNext && $rows !== [] ? $rows[count($rows) - 1] : null;

        $items = [];
        foreach ($rows as $rawRow) {
            $row = AuditCanonicalRow::project($rawRow);
            if ($input->entityType !== null && ($row['entity_type'] ?? null) !== $input->entityType) {
                continue;
            }
            if ($input->entityId !== null && ($row['entity_id'] ?? null) !== $input->entityId) {
                continue;
            }
            if ($input->eventName !== null && ($row['action'] ?? null) !== $input->eventName) {
                continue;
            }
            $items[] = new AuditEventRecordDto(
                (string) ($row['id'] ?? ''),
                (string) ($row['action'] ?? ''),
                (string) ($row['entity_type'] ?? ''),
                (string) ($row['entity_id'] ?? ''),
                (string) ($row['created_at'] ?? ''),
                (string) ($row['leaf_hash'] ?? ''),
            );
        }

        $nextCursor = $last !== null && isset($last['created_at'], $last['seq'])
            ? base64_encode(json_encode(['created_at' => (string) $last['created_at'], 'seq' => (string) $last['seq']], JSON_THROW_ON_ERROR))
            : null;

        return new QueryAuditEventsOutput($items, $nextCursor);
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [null, null];
        }
        $decoded = base64_decode($cursor, true);
        if ($decoded === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_cursor', 'Audit query cursor is invalid.');
        }
        $data = json_decode($decoded, true);
        if (!is_array($data) || !is_string($data['created_at'] ?? null) || !is_string($data['seq'] ?? null)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_cursor', 'Audit query cursor is malformed.');
        }

        return [$data['created_at'], $data['seq']];
    }
}
