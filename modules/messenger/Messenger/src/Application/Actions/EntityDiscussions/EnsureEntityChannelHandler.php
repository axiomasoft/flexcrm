<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\CrmEntityChannelPolicy;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\{EntityAccessDecision, EntityChannel};
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class EnsureEntityChannelHandler
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private MessengerTransaction $transactions,
        private CrmEntityChannelPolicy $policy,
        private EntityChannelRepository $channels,
        private SpaceChatGateway $chat,
        private EntitySubscriptions $subscriptions,
        private EntityDiscussionEvents $events,
        private EntityAclCache $cache,
    ) {}

    public function handle(MessengerAccess $access, EntityReference $entity, ?string $cap = null, bool $workspaceCompany = false): EntityChannel
    {
        $this->hygiene->assertIdle();
        $channel = $this->transactions->run($access->scope, fn () => $this->channels->find($access->companyId, $entity));
        $decision = $this->authorizeSubject($access, $entity, $channel, $cap, $workspaceCompany);

        if ($channel !== null) {
            $channel->requireActive();

            return $this->transactions->run($access->scope, function () use ($access, $entity, $channel): EntityChannel {
                return $this->authorizedChannel($access, $entity, $channel->aclVersion);
            });
        }

        $channel = $this->transactions->run($access->scope, function () use ($access, $entity, $decision): EntityChannel {
            $this->channels->lockProvisioning($access->companyId, $entity);
            $existing = $this->channels->find($access->companyId, $entity);
            if ($existing !== null) {
                return $this->authorizedChannel($access, $entity, 1);
            }

            $created = $this->channels->create($access->companyId, $entity, $this->chat->createEntityChannel($access->actorId, $access->companyId, $entity));
            $this->subscriptions->seed($access->companyId, $created, $decision->subscribers);
            $this->events->enqueue($access, 'comms.entity_discussion.created', 'entity:'.$created->channelId, 1, [
                'entity_type' => $entity->type, 'entity_id' => $entity->id,
                'channel_id' => $created->channelId, 'acl_version' => $created->aclVersion,
            ]);

            return $created;
        });
        $this->cache->rotate($access, $entity, $channel->aclVersion);

        return $channel;
    }

    public function authorizeSubject(MessengerAccess $access, EntityReference $entity, ?EntityChannel $channel, ?string $cap, bool $workspaceCompany): EntityAccessDecision
    {
        $isTenantCompany = $entity->type === 'company' && $entity->id === $access->companyId;
        if ($workspaceCompany) {
            $access->require('messenger.channel.read');
            if ($isTenantCompany) {
                return new EntityAccessDecision(true, false, [$access->actorId => 'participant']);
            }
        } elseif (!$isTenantCompany) {
            return $this->policy->authorize($access, $entity, $channel, $cap);
        }

        throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
    }

    /** Must be called under the tenant transaction after Tx0 authorization. */
    public function authorizedChannel(MessengerAccess $access, EntityReference $entity, int $aclVersion): EntityChannel
    {
        $current = $this->channels->find($access->companyId, $entity, lockForShare: true);
        // Suspended (role / seat) and revoked bindings are denied alike; only `active` (or no binding yet) passes.
        if ($current === null || ($this->subscriptions->bindingState($access->companyId, $current, $access->actorId)?->allowsAccess() ?? true) === false) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
        }
        $current->requireVersion($aclVersion);

        return $current;
    }
}
