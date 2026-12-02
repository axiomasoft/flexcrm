<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{EnsureProjectSpaceInput, EnsureProjectSpaceOutput};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.spaces.ensure_project_space',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Ensure a deterministic UUIDv5 project discussion space exists for a CRM project.',
)]
#[ExposeWire(path: '/internal/v1/messenger/spaces/ensure-project-space', allowedCallers: ['crm'])]
#[RequiresPermission('wire.messenger.ensure_space')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EnsureProjectSpaceAction
{
    private const string NAMESPACE_UUID = '018f1500-0000-7000-8000-00000000c4a7';

    public function __construct(private ?ChannelRepository $channels = null) {}

    #[\NoDiscard]
    public function execute(EnsureProjectSpaceInput $input, OperationContext $ctx): EnsureProjectSpaceOutput
    {
        if (!Uuid::isValid($input->projectId) || trim($input->title) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_project_space', 'Invalid project space parameters.');
        }
        if ($this->channels === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.channels_unavailable', 'Channel repository is unavailable.');
        }

        $channelId = Uuid::uuid5(self::NAMESPACE_UUID, $ctx->accountId->value.':'.$input->projectId)->toString();
        $existing = $this->channels->forMember($channelId, $ctx->actorUserId->value);
        if ($existing === null) {
            $this->channels->register(
                $channelId,
                $ctx->activeCompanyId?->value,
                'company_private',
                'project',
                $ctx->actorUserId->value,
            );
        }

        return new EnsureProjectSpaceOutput($channelId, $input->projectId, $existing === null);
    }
}
