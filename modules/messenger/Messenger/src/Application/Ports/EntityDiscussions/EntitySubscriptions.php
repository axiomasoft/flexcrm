<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntitySubscriptions
{
    public function seed(string $company, EntityChannel $channel, array $subscribers): void;

    public function subscribe(string $company, EntityChannel $channel, string $user, string $reason = 'manual'): void;

    /** Current 4-state binding of the user, or null when the user has no binding row in the channel. */
    public function bindingState(string $company, EntityChannel $channel, string $user): ?DiscussionBindingState;

    /** @return array{state: DiscussionBindingState, last_acl_version: int}|null */
    public function binding(string $company, EntityChannel $channel, string $user): ?array;

    /**
     * Compare-and-set transition `$from -> $to` fenced by the monotonic `last_acl_version <= $aclVersion`.
     * Returns false when the row changed concurrently or the ACL version is stale.
     */
    public function transitionBinding(
        string $company,
        EntityChannel $channel,
        string $user,
        DiscussionBindingState $from,
        DiscussionBindingState $to,
        int $aclVersion,
    ): bool;

    public function badgeRows(MessengerAccess $access): array;
}
