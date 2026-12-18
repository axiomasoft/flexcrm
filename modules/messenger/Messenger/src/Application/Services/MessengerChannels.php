<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class MessengerChannels
{
    public function __construct(
        private MessengerTransaction $transactions,
        private ChannelRepository $channels,
        private ChatGateway $chat,
        private ChannelPolicy $policy,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(MessengerAccess $access, ?string $after): array
    {
        $access->require('comms.messenger.enabled');

        $rows = $this->transactions->run($access->scope, fn (): array => $this->channels->candidatesForMember($access->actorId, $after));

        return $this->policy->readableChannels($access, $rows);
    }

    /** @return array<string, mixed> */
    public function create(MessengerAccess $access, string $kind, string $title): array
    {
        $access->require('comms.messenger.enabled');
        $access->require('comms.channel.create');

        return $this->transactions->run($access->scope, function () use ($access, $kind, $title): array {
            $actor = $access->actorId;
            $channel = $this->chat->createChannel($actor, $kind, $title);
            $visibility = $kind === 'team_public' ? 'company_public' : 'company_private';
            $this->channels->register($channel, $access->companyId, $visibility, $kind, $actor);

            return $this->channels->forMember($channel, $actor)
                ?? throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        });
    }
}
