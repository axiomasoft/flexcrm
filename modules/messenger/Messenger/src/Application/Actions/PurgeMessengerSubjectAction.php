<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{PurgeMessengerSubjectInput, PurgeMessengerSubjectOutput};
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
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
        if (!Uuid::isValid($input->erasureJobId)
            || !Uuid::isValid($input->subjectId)
            || !in_array($input->subjectType, ['user', 'external_contact'], true)
            || !in_array($input->erasureMode, ['anonymize_business_context', 'full_purge'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_erasure_payload', 'Erasure job, subject ID, subject type, or erasure mode is invalid.');
        }
        if ($this->handler === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.erasure_unavailable', 'Erasure handler is unavailable.');
        }

        $scope = MessengerOperationScope::system($ctx);
        try {
            $receipt = $this->handler->purgeSubject(
                $scope,
                $input->erasureJobId,
                $input->subjectId,
                $input->subjectType,
                $input->erasureMode,
                [],
                $input->filesTerminal,
            );
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_erasure_payload', $e->getMessage());
        }

        return new PurgeMessengerSubjectOutput(
            (string) $receipt['erasure_job_id'],
            (string) $receipt['status'],
            (int) $receipt['redacted_count'],
            0,
        );
    }
}
