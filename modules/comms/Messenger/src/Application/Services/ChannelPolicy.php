<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

final readonly class ChannelPolicy
{
    public function __construct(private ChannelRepository $channels) {}

    /** @return array<string, mixed> */
    public function authorize(MessengerAccess $access, string $channelId, bool $write = false): array
    {
        $access->require('comms.messenger.enabled');
        $channel = $this->channels->forMember($channelId, $access->actorId);
        if ($channel === null) {
            throw new MessengerProblem(403, 'channel_access_denied');
        }

        if ($write) {
            $company = $channel['company_id'];
            if (($company !== null && $company !== $access->companyId)
                || ($company === null && $access->scope->scopeMode !== ScopeMode::HoldingAll)) {
                throw new MessengerProblem(403, 'channel_access_denied');
            }

            $this->channels->lock($channelId);
            $channel = $this->channels->forMember($channelId, $access->actorId)
                ?? throw new MessengerProblem(403, 'channel_access_denied');
        }

        if ($write && $channel['visibility_scope'] === 'holding_dm' && !$access->crossCompanyDirectEnabled) {
            throw new MessengerProblem(403, 'cross_company_dm_disabled');
        }

        if ($write && ($channel['is_frozen'] || ($channel['archived_at'] ?? null) !== null || ($channel['locked_at'] ?? null) !== null)) {
            throw new MessengerProblem(403, 'channel_frozen');
        }

        return $channel;
    }
}
