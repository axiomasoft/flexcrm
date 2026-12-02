<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Contracts;

/**
 * MVP uses Reverb. A Centrifugo >= 6.9 adapter can be activated only when raw non-WebSocket HTTP SSE
 * exceeds 200 concurrent clients. The adapter must preserve tenant isolation and revocable socket identity.
 */
interface RealtimePublisherPort
{
    /** @param non-empty-list<string> $channels */
    public function publish(array $channels, string $event, array $metadata): void;

    public function terminate(string $userKey): void;
}
