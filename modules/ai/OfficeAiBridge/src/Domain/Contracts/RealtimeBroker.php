<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Domain\Contracts;

/**
 * Pure role interface for account-isolated Office AI realtime streaming (`CF-13`, `ADR-N29`).
 */
interface RealtimeBroker
{
    /**
     * Publishes an event payload to the durable stream and dispatches realtime wakeup.
     *
     * @param array<string, mixed> $payload
     * @return array{stream_id: string, channel: string, published: bool}
     */
    #[\NoDiscard]
    public function publish(
        string $accountId,
        string $sessionId,
        string $eventType,
        array $payload,
        ?string $cursorId = null,
    ): array;

    /**
     * Reads durable stream entries strictly after `$afterCursor` for cursor-based recovery.
     *
     * @return list<array{cursor: string, event_type: string, payload: array<string, mixed>}>
     */
    #[\NoDiscard]
    public function readSinceCursor(string $accountId, string $sessionId, string $afterCursor = '0-0', int $limit = 100): array;

    /**
     * Authorizes a WebSocket client for private account-isolated channel + `pusher:signin`.
     *
     * @return array{channel: string, auth: string, user_data: string, user_auth: string}
     */
    #[\NoDiscard]
    public function authorizeChannel(string $accountId, string $sessionId, string $socketId): array;
}
