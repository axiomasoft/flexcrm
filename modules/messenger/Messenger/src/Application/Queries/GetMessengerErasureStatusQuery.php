<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{GetMessengerErasureStatusInput, GetMessengerErasureStatusOutput};
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.erasure.get_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Inspect cross-cell 152-FZ erasure status in Messenger and Notifications.',
)]
#[ExposeWire(path: '/internal/v1/messenger/erasure/get-status', allowedCallers: ['feed', 'central'], mutation: false)]
#[RequiresPermission('wire.messenger.erasure')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetMessengerErasureStatusQuery
{
    public function __construct(private ?MessengerSubjectErasureHandler $handler = null) {}

    #[\NoDiscard]
    public function execute(GetMessengerErasureStatusInput $input, OperationContext $ctx): GetMessengerErasureStatusOutput
    {
        if (!Uuid::isValid($input->erasureJobId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_erasure_job', 'Erasure job ID must be a valid UUID.');
        }
        if ($this->handler === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.erasure_unavailable', 'Erasure handler is unavailable.');
        }

        $status = $this->handler->getStatus(MessengerOperationScope::system($ctx), $input->erasureJobId);
        if ($status === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.erasure_job_not_found', 'Messenger erasure job was not found.');
        }

        return new GetMessengerErasureStatusOutput(
            (string) $status['erasure_job_id'],
            (string) $status['status'],
            (int) $status['redacted_count'],
            0,
        );
    }
}
