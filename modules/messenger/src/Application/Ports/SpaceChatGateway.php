<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

interface SpaceChatGateway
{
    public function createEntityChannel(string $actorId): string;

    public function history(string $space, string $channelId, ?string $cursor): array;

    public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = []): array;
}
