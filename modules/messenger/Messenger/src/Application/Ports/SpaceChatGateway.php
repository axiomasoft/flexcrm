<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;

interface SpaceChatGateway
{
    public function createEntityChannel(string $actorId, ?string $company = null, ?EntityReference $entity = null): string;

    public function history(string $space, string $channelId, ?string $cursor): array;

    public function sendToSpace(string $space, string $actorId, string $channelId, string $body, string $clientId, array $metadata = []): array;
}
