<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class SubscribeToEntityDiscussionAction
{
    public function __construct(
        private EnsureEntityChannelHandler $ensure,
        private MessengerTransaction $transactions,
        private EntitySubscriptions $subscriptions,
    ) {}

    public function handle(MessengerAccess $access, EntityReference $entity, ?string $cap): void
    {
        $channel = $this->ensure->handle($access, $entity, $cap);
        $this->transactions->run($access->scope, function () use ($access, $entity, $channel): void {
            $this->ensure->authorizedChannel($access, $entity, $channel->aclVersion);
            $this->subscriptions->subscribe($access->companyId, $channel, $access->actorId);
        });
    }
}
