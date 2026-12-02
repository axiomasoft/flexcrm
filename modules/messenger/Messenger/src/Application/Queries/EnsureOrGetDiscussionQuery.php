<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Dto\{EnsureOrGetDiscussionInput, EnsureOrGetDiscussionOutput};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.discussions.ensure_or_get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Ensure or retrieve the discussion channel bound to a CRM or Files entity.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/discussions/ensure')]
#[ExposeWire(path: '/internal/v1/messenger/discussions/ensure-or-get', allowedCallers: ['messenger', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_discussion_ensure_or_get', description: 'Get or ensure a discussion channel bound to an entity.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class EnsureOrGetDiscussionQuery
{
    public function __construct(
        private ?EntityChannelRepository $channels = null,
        private ?EnsureEntityChannelHandler $ensure = null,
    ) {}

    #[\NoDiscard]
    public function execute(EnsureOrGetDiscussionInput $input, OperationContext $ctx): EnsureOrGetDiscussionOutput
    {
        if (trim($input->entityType) === '' || !Uuid::isValid($input->entityId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_entity_ref', 'Invalid discussion entity reference.');
        }
        if ($this->channels === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.channels_unavailable', 'Discussion channel repository is unavailable.');
        }

        $access = MessengerOperationScope::access($ctx, ['comms.messenger.enabled', 'comms.channel.read']);
        $entity = new EntityReference($input->entityType, $input->entityId);
        $existing = $this->channels->find($access->companyId, $entity);
        if ($existing !== null) {
            return new EnsureOrGetDiscussionOutput($existing->channelId, $existing->aclVersion, $existing->status, false);
        }

        if ($this->ensure === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.discussion_not_found', 'Discussion channel was not found.');
        }

        $created = $this->ensure->handle($access, $entity);

        return new EnsureOrGetDiscussionOutput($created->channelId, $created->aclVersion, $created->status, true);
    }
}
