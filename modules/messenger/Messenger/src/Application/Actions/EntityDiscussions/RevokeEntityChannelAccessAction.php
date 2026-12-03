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
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class RevokeEntityChannelAccessAction
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private MessengerTransaction $transactions,
        private EntityChannelRepository $channels,
        private EntitySubscriptions $subscriptions,
        private EntityDiscussionEvents $events,
        private EntityAclCache $cache,
    ) {}

    public function handle(MessengerAccess $access, EntityReference $entity, string $user, int $expectedVersion): int
    {
        $this->hygiene->assertIdle();
        $version = $this->transactions->run($access->scope, function () use ($access, $entity, $user, $expectedVersion): int {
            $this->channels->lockProvisioning($access->companyId, $entity);
            $current = $this->channels->find($access->companyId, $entity);
            if ($current === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.entity_channel_missing', 'Entity discussion channel is missing.');
            }
            if ($current->aclVersion > $expectedVersion
                && $this->subscriptions->bindingState($access->companyId, $current, $user) === DiscussionBindingState::Revoked) {
                return $current->aclVersion;
            }
            $version = $this->channels->rotate($access->companyId, $entity, $user, $expectedVersion);
            if ($version === null) {
                throw new DomainProblem(ProblemCategory::Conflict, 'messenger.acl_version_conflict', 'Entity channel ACL version conflict.');
            }
            $this->events->enqueue($access, 'comms.channel.rotated', 'entity:'.$current->channelId, $version, [
                'channel_id' => $current->channelId, 'acl_version' => $version,
                'previous_acl_version' => $expectedVersion, 'revoked_user_id' => $user,
            ]);

            return $version;
        });
        $this->cache->rotate($access, $entity, $version);

        return $version;
    }
}
