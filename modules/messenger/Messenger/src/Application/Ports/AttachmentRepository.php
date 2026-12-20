<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;

interface AttachmentRepository
{
    /** @param array{size: int, sha256: string, mime: string} $file @return array{state: string, lease: ?string, pointer: ?string} */
    public function claim(AttachmentUpload $upload, string $actor, ?string $company, array $file): array;

    public function finish(string $id, string $lease, VaulterPointer $pointer, string $definitions, bool $clean): void;

    public function markUncertain(string $id, string $lease, ?string $entityChannel = null): void;

    /** @return array{channel_id: string, message_id: string, pointer: string}|null */
    public function cleanAttachment(string $id): ?array;

    /**
     * @param list<string> $messageIds
     * @return array<string, list<array{id: string, type: string, size_bytes: ?int, waveform: ?list<int>}>>
     */
    public function forMessages(string $channelId, array $messageIds): array;

    public function claimReference(string $operation, array $binding): ?string;

    public function finishReference(string $operation, array $binding, string $lease, array $receipt): void;

    public function reference(string $id, ?string $entityChannel = null, ?string $message = null): ?array;

    public function entityReferences(string $channel, array $messages): array;

    public function rejectVoice(string $id): void;

    public function pendingVoice(string $id): ?string;

    /** @param list<int> $peaks */
    public function saveWaveform(string $id, array $peaks): void;
}
