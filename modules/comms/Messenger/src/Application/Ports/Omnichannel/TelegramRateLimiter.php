<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\Omnichannel;

interface TelegramRateLimiter
{
    public function allow(string $connector, string $chat, bool $isGroup): bool;
}
