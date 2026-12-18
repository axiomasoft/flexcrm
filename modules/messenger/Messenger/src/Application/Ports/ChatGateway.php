<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

interface ChatGateway
{
    public function openDirect(string $actorId, string $recipientId): string;

    /** @param list<string> $members */
    public function createChannel(string $actorId, string $kind, string $title, array $members = [], ?string $projectId = null): string;

    /** @return array{items: list<array<string, mixed>>, next_cursor: ?string} */
    public function messages(string $actorId, string $channelId, ?string $cursor, ?string $projectId = null): array;

    /** @return array<string, mixed> */
    public function send(string $actorId, string $channelId, string $body, string $clientMessageId, ?string $replyTo = null, ?string $projectId = null): array;

    public function react(string $actorId, string $messageId, string $emoji): void;

    /** @param list<string> $options @return array<string, mixed> */
    public function createPoll(string $actorId, string $channelId, string $question, array $options, string $clientMessageId): array;

    /**
     * Persists an idempotent message carrying structured UI blocks into the default Chatom space.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    public function sendStructuredBlocks(
        string $actorId,
        string $channelId,
        string $body,
        array $blocks,
        string $clientMessageId,
        ?string $runId = null,
    ): array;
}
