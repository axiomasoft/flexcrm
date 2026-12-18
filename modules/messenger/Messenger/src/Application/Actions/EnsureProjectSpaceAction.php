<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{EnsureProjectSpaceInput, EnsureProjectSpaceOutput};
use FlexCrm\Modules\Messenger\Application\Ports\{ChannelRepository, ChatGateway};
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: self::OPERATION,
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Ensure a private Chatom channel for a CRM project.',
)]
#[ExposeWire(path: self::PATH, allowedCallers: ['crm'])]
#[RequiresPermission('wire.messenger.ensure_space')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class EnsureProjectSpaceAction
{
    public const string PATH = '/internal/v1/messenger/spaces/ensure-project-space';
    public const string OPERATION = 'messenger.spaces.ensure_project_space';

    public function __construct(private ChannelRepository $channels, private ChatGateway $chat) {}

    #[\NoDiscard]
    public function execute(EnsureProjectSpaceInput $input, OperationContext $ctx): EnsureProjectSpaceOutput
    {
        $company = $ctx->activeCompanyId?->value;
        $actor = $ctx->actorUserId->value;
        if ($company === null || $ctx->callerCell !== 'crm' || $ctx->channel !== 'wire' || $ctx->companyMode !== 'scoped'
            || $ctx->activeRoleId === null || !UuidV7::isValid($input->projectId)
            || trim($input->title) === '' || mb_strlen($input->title) > 255 || str_contains($input->title, "\0")
            || !array_is_list($input->memberUserIds)
            || array_any($input->memberUserIds, static fn ($id) => !is_string($id) || !UuidV7::isValid($id))
            || count(array_unique($input->memberUserIds)) !== count($input->memberUserIds)
            || !in_array($actor, $input->memberUserIds, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_project_space', 'Invalid project space parameters.');
        }

        $channel = $this->channels->lockProject($company, $input->projectId);
        $created = $channel === null;
        if ($created) {
            $channel = $this->chat->createChannel($actor, 'team_private', $input->title, $input->memberUserIds, $input->projectId);
            if (!UuidV7::isValid($channel)) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.invalid_project_channel', 'Channel creation was not confirmed.');
            }
            $this->channels->bindProject($company, $input->projectId, $channel, $actor);
        }
        $this->channels->confirmProject($company, $input->projectId, $channel, $input->memberUserIds);

        return new EnsureProjectSpaceOutput($channel, $input->projectId, $created);
    }
}
