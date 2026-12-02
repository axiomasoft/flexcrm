<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ChannelPolicy
{
    public function __construct(private ChannelRepository $channels) {}

    /** @return array<string, mixed> */
    public function authorize(MessengerAccess $access, string $channelId, bool $write = false): array
    {
        $access->require('comms.messenger.enabled');
        $channel = $this->channels->forMember($channelId, $access->actorId);
        if ($channel === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }

        if ($write) {
            if ($channel['company_id'] !== null && $channel['company_id'] !== $access->companyId) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
            }

            $this->channels->lock($channelId);
            $channel = $this->channels->forMember($channelId, $access->actorId)
                ?? throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }

        if ($write && $channel['visibility_scope'] === 'holding_dm' && !$access->crossCompanyDirectEnabled) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.cross_company_dm_disabled', 'Cross-company direct messaging is disabled.');
        }

        if ($write && ($channel['is_frozen'] || ($channel['archived_at'] ?? null) !== null || ($channel['locked_at'] ?? null) !== null)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_frozen', 'Channel is frozen or archived.');
        }

        return $channel;
    }
}
