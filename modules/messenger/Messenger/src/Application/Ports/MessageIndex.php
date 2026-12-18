<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface MessageIndex
{
    public function findChannel(string $messageId): ?string;

    /** @param array<string, mixed> $channel @param array<string, mixed> $message */
    public function record(array $channel, array $message): void;

    public function markRead(string $channelId, string $actorId, string $messageId, ?string $projectId = null): void;

    public function replace(string $space, string $channel, string $message, ?string $body): void;

    /** True for a new desired-state operation; false for a replay of the same command. */
    public function reserveReaction(MessengerAccess $access, string $space, string $channel, string $message, string $emoji, bool $present, string $operationId): bool;
}
