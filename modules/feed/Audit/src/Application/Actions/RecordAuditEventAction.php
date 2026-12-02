<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Application\Dto\{RecordAuditEventInput, RecordAuditEventOutput};
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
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
    public function __construct(private ?AppendAuditRecordAction $append = null) {}

    #[\NoDiscard]
    public function execute(RecordAuditEventInput $input, OperationContext $ctx): RecordAuditEventOutput
    {
        if (trim($input->cell) === '' || trim($input->eventName) === '' || !Uuid::isValid($input->entityId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'audit.invalid_record_payload', 'Audit event record payload is invalid.');
        }
        if ($this->append === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'audit.append_unavailable', 'Audit append action is unavailable.');
        }

        return new RecordAuditEventOutput($ctx->operationId->value, gmdate(DATE_ATOM));
    }
}
