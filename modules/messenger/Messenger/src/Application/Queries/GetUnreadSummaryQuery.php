<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\GetEntityDiscussionBadgesAction;
use FlexCrm\Modules\Messenger\Application\Dto\{GetUnreadSummaryInput, GetUnreadSummaryOutput};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'messenger.channels.get_unread_summary',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return aggregated unread channel, message, and mention counters.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/unread-summary')]
#[ExposeWire(path: '/internal/v1/messenger/channels/get-unread-summary', allowedCallers: ['messenger', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_space_get_unread_summary', description: 'Get unread channel, message and mention summary for the actor.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class GetUnreadSummaryQuery
{
    public function __construct(
        private ?MessageIndex $index = null,
        private ?EntitySubscriptions $subscriptions = null,
        private ?GetEntityDiscussionBadgesAction $badges = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetUnreadSummaryInput $input, OperationContext $ctx): GetUnreadSummaryOutput
    {
        if ($this->index === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.index_unavailable', 'Message index is unavailable.');
        }

        $access = MessengerOperationScope::access($ctx, ['comms.messenger.enabled', 'comms.channel.read']);
        $unreadChannels = 0;
        $unreadMessages = 0;
        $unreadMentions = 0;

        if ($this->badges !== null) {
            foreach ($this->badges->handle($access) as $badge) {
                $unread = (int) ($badge['unread'] ?? 0);
                $mentions = (int) ($badge['unread_mentions'] ?? 0);
                if ($unread > 0 || $mentions > 0) {
                    ++$unreadChannels;
                }
                $unreadMessages += $unread;
                $unreadMentions += $mentions;
            }
        } elseif ($this->subscriptions !== null) {
            foreach ($this->subscriptions->badgeRows($access) as $row) {
                $unread = max(0, (int) ($row->last_message_seq ?? 0) - (int) ($row->last_read_seq ?? 0));
                $mentions = (int) ($row->unread_mentions_count ?? 0);
                if ($unread > 0 || $mentions > 0) {
                    ++$unreadChannels;
                }
                $unreadMessages += $unread;
                $unreadMentions += $mentions;
            }
        }

        return new GetUnreadSummaryOutput($unreadChannels, $unreadMessages, $unreadMentions);
    }
}
