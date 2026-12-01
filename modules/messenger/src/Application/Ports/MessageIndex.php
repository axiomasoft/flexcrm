<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

interface MessageIndex
{
    public function findChannel(string $messageId): ?string;

    /** @param array<string, mixed> $channel @param array<string, mixed> $message */
    public function record(array $channel, array $message): void;

    public function markRead(string $channelId, string $actorId, string $messageId): void;
}
