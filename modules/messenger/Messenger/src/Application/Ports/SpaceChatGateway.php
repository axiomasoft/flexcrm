<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;

interface SpaceChatGateway
{
    public function createEntityChannel(string $actorId, ?string $company = null, ?EntityReference $entity = null): string;

    public function history(string $space, string $channelId, ?string $cursor, ?string $actorId = null): array;

    public function search(string $space, string $channelId, string $actorId, string $text, ?string $cursor): array;
    public function message(string $space, string $channelId, string $actorId, string $messageId): array;
    public function edit(string $space, string $channelId, string $actorId, string $messageId, string $body, int $revision): array;
    public function remove(string $space, string $channelId, string $actorId, string $messageId, int $revision): void;
    public function setReaction(string $space, string $channelId, string $actorId, string $messageId, string $emoji, bool $present): array;

    public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = [], ?string $replyTo = null): array;
}
