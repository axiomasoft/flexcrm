<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class OmnichannelChannelItemDto
{
    public function __construct(
        public string $bindingId,
        public string $channelId,
        public string $provider,
        public string $status,
        public ?string $customerWindowExpiresAt = null,
    ) {}
}
