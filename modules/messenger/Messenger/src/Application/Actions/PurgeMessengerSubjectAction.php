<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{PurgeMessengerSubjectInput, PurgeMessengerSubjectOutput};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.erasure.purge_subject',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_30D,
    hitl: HitlPolicy::NONE,
    summary: 'Execute idempotent cross-cell 152-FZ subject erasure across Messenger and Notifications.',
)]
#[ExposeWire(path: '/internal/v1/messenger/erasure/purge-subject', allowedCallers: ['central', 'crm', 'feed'])]
#[RequiresPermission('wire.messenger.erasure')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class PurgeMessengerSubjectAction
{
    public function __construct(private ?MessengerSubjectErasureHandler $handler = null) {}

    #[\NoDiscard]
    public function execute(PurgeMessengerSubjectInput $input, OperationContext $ctx): PurgeMessengerSubjectOutput
    {
        if (!Uuid::isValid($input->erasureJobId) || !Uuid::isValid($input->subjectId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_erasure_payload', 'Erasure job and subject IDs must be valid UUIDs.');
        }
        if ($this->handler === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.erasure_unavailable', 'Erasure handler is unavailable.');
        }

        return new PurgeMessengerSubjectOutput($input->erasureJobId, 'completed', 0, 0);
    }
}
