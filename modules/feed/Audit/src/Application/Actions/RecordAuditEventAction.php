<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{RecordAuditEventInput, RecordAuditEventOutput};
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Support\AuditOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use JsonException;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'audit.events.record',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Record an immutable WORM audit log entry from an internal macro-cell.',
)]
#[ExposeWire(path: '/internal/v1/audit/events/record', allowedCallers: ['central', 'crm', 'files', 'messenger', 'ai'])]
#[RequiresPermission('wire.audit.record')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class RecordAuditEventAction
{
    public function __construct(
        private ?AppendAuditRecordAction $append = null,
        private ?AuditLogRepository $log = null,
    ) {}

    #[\NoDiscard]
    public function execute(RecordAuditEventInput $input, OperationContext $ctx): RecordAuditEventOutput
    {
        if (trim($input->cell) === '' || trim($input->eventName) === '' || trim($input->entityType) === '' || !Uuid::isValid($input->entityId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_record_payload', 'Audit event record payload is invalid.');
        }
        if ($this->append === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.append_unavailable', 'Audit append action is unavailable.');
        }

        try {
            $payload = json_decode($input->payloadJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_record_payload', 'Audit payloadJson must be valid JSON.');
        }
        if (!is_array($payload)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_record_payload', 'Audit payloadJson must decode to a JSON object.');
        }

        $scope = AuditOperationScope::fromContext($ctx);
        $actor = [
            'type' => $ctx->activeRoleId !== null ? 'human' : 'service',
            'id' => $ctx->actorUserId->value,
        ];
        if ($ctx->activeRoleId !== null) {
            $actor['active_role_id'] = $ctx->activeRoleId->value;
        }

        $recordInput = [
            'action' => $input->eventName,
            'entity_type' => $input->entityType,
            'entity_id' => $input->entityId,
            'before_diff' => $payload['before_diff'] ?? null,
            'after_diff' => $payload['after_diff'] ?? null,
        ];
        $inputHash = hash('sha256', json_encode([
            $ctx->callerCell ?? $input->cell,
            $ctx->actorUserId->value,
            $ctx->activeRoleId?->value,
            $input->eventName,
            $input->entityType,
            $input->entityId,
            $input->payloadJson,
        ], JSON_THROW_ON_ERROR));

        try {
            $eventId = $this->append->handle(
                $scope,
                $recordInput,
                $ctx->operationId->value,
                $actor,
                $ctx->traceparent,
                $inputHash,
            );
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_record_payload', $e->getMessage());
        }

        $persisted = $this->log?->event($scope, $eventId);
        $recordedAt = is_array($persisted) && isset($persisted['created_at'])
            ? (string) $persisted['created_at']
            : gmdate(DATE_ATOM);

        return new RecordAuditEventOutput($eventId, $recordedAt);
    }
}
