<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class ResolveInboundConversationInput
{
    public function __construct(
        public string $channelType,
        public string $externalThreadKey,
        public string $receivedAt,
        public ?string $externalChannelId = null,
        public ?string $chatomChannelId = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}
}
