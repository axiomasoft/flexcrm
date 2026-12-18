<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Dtos\ReadMessageReferenceInput;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Services\ChannelPolicy;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\ReadMessageReferenceRepository;

final readonly class ReadMessageReferenceAction
{
    public function __construct(
        private MessengerTransaction $transactions,
        private ChannelPolicy $policy,
        private ChannelRepository $channels,
        private EntityChannelRepository $entities,
        private EnsureEntityChannelHandler $discussions,
        private ReadMessageReferenceRepository $messages,
    ) {}

    #[\NoDiscard]
    public function wire(MessengerAccess $access, WireCall $call): array
    {
        $ctx = $call->context;
        $claims = $access->wireClaims;
        if ($call->operation->name !== 'messenger.channels.read_message_reference' || $call->operation->mutation
            || $call->operation->path !== '/internal/v1/messenger/read-message-reference'
            || $ctx->issuerCell !== 'crm' || $ctx->audienceCell !== 'messenger' || !$call->deadline->remainingMs()
            || $ctx->scopeMode !== $access->scope->scopeMode || $ctx->scopeId !== $access->companyId
            || $ctx->accountId !== $access->scope->accountId || $ctx->incarnation !== $access->scope->incarnation
            || $ctx->actorId !== $access->actorId || $ctx->activeRoleId !== $access->scope->activeRoleId
            || $ctx->activeRoleSlug !== $access->scope->activeRoleSlug
            || $ctx->accessEpoch !== ($claims['access_epoch'] ?? null) || $ctx->roleRevision !== ($claims['role_revision'] ?? null)
            || $ctx->policyEpoch !== ($claims['policy_epoch'] ?? null) || $ctx->orgEpoch !== ($claims['org_epoch'] ?? null)) {
            throw self::missing();
        }
        $result = $this->execute($access, ReadMessageReferenceInput::fromWire($call->payload()));
        if (!$call->deadline->remainingMs()) {
            throw self::missing();
        }

        return $result + ['principalAccessEpoch' => $ctx->accessEpoch, 'roleRevision' => $ctx->roleRevision];
    }

    #[\NoDiscard]
    public function forSubject(MessengerAccess $access, EntityReference $entity, string $message): ReadMessageReferenceInput
    {
        $channel = $this->transactions->run($access->scope, fn () => $this->entities->find($access->companyId, $entity));
        if (!$channel) {
            throw self::missing();
        }

        return new ReadMessageReferenceInput('entity_discussions', $channel->channelId, $message);
    }

    #[\NoDiscard]
    public function execute(MessengerAccess $access, ReadMessageReferenceInput $input): array
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        if ($input->space === 'messenger') {
            return $this->policy->withChannel($access, $input->channelId, function (array $candidate) use ($access, $input): array {
                $row = $this->channels->candidate($input->channelId, $access->actorId, lock: true) ?? throw self::missing();
                foreach (['company_id', 'project_id', 'membership_id', 'membership_revision', 'acl_version'] as $field) {
                    if ($row[$field] !== $candidate[$field]) {
                        throw self::missing();
                    }
                }
                // F2.5 supplies the history floor on the locked membership. Missing proof is not an empty history.
                $floor = $row['history_floor'] ?? null;
                if (!is_int($floor) || $floor < 0 || !$this->messages->visible($input, $floor)) {
                    throw self::missing();
                }

                return ['source' => $input->source(), 'accessEpoch' => $row['acl_version'], 'projectId' => $row['project_id']];
            });
        }

        [$subject, $binding] = $this->transactions->run($access->scope, function () use ($access, $input): array {
            $subject = $this->messages->subject($access->companyId, $input->channelId) ?? throw self::missing();
            $binding = $this->entities->find($access->companyId, $subject) ?? throw self::missing();
            $binding->requireActive();

            return [$subject, $binding];
        });
        $company = $subject->type === 'company' && $subject->id === $access->companyId;
        $decision = $this->discussions->authorizeSubject($access, $subject, $binding, null, $company);
        if (!$decision->allowed || $decision->archived === true) {
            throw self::missing();
        }

        return $this->transactions->run($access->scope, function () use ($access, $input, $subject, $binding, $company): array {
            $current = $this->discussions->authorizedChannel($access, $subject, $binding->aclVersion);
            if ($current->channelId !== $input->channelId || $binding->channelId !== $current->channelId
                || $this->messages->subject($access->companyId, $current->channelId) != $subject || !$this->messages->visible($input)) {
                throw self::missing();
            }

            return [
                'source' => $input->source(), 'accessEpoch' => $current->aclVersion, 'projectId' => null,
                'subject' => ['type' => $company ? 'tenant_company' : $subject->type, 'id' => $subject->id],
            ];
        });
    }

    public static function missing(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message unavailable.');
    }
}
