<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionNotifications;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionRecipientDirectory;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class MentionFanOutJob
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private MentionRecipientDirectory $directory,
        private EntityAclAuthority $authority,
        private MessengerTransaction $transactions,
        private EntityChannelRepository $channels,
        private EntitySubscriptions $subscriptions,
        private MentionNotifications $notifications,
    ) {}

    /** @param list<string> $recipients */
    public function handle(MessengerAccess $author, EntityReference $entity, int $aclVersion, string $messageId, array $recipients): void
    {
        $this->hygiene->assertIdle();
        $allowed = [];
        foreach (array_unique($recipients) as $recipient) {
            $access = $this->directory->accessFor($author, $recipient);
            if ($access !== null && ($this->authority->checkBatch($access, [$entity])[$entity->key()] ?? false) === true) {
                $allowed[] = $recipient;
            }
        }

        $deliver = $this->transactions->run($author->scope, function () use ($author, $entity, $aclVersion, $allowed): array {
            $channel = $this->channels->find($author->companyId, $entity, lockForShare: true);
            if ($channel === null || $channel->status !== 'active' || $channel->isReadOnlyMerged() || $channel->aclVersion !== $aclVersion) {
                return [];
            }
            $deliver = [];
            foreach ($allowed as $recipient) {
                if ($this->subscriptions->bindingState($author->companyId, $channel, $recipient)?->allowsAccess() ?? true) {
                    $this->subscriptions->subscribe($author->companyId, $channel, $recipient, 'mention');
                    $deliver[] = $recipient;
                }
            }

            return $deliver;
        });
        foreach ($deliver as $recipient) {
            $this->notifications->notify($author, $recipient, $messageId, 'comms.mention.received');
        }
        if (array_diff($recipients, $deliver) !== []) {
            $this->notifications->notify($author, $author->actorId, $messageId, 'comms.mention.no_access_warning');
        }
    }
}
