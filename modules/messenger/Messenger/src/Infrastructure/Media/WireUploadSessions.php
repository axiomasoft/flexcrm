<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Messenger\Application\Ports\UploadSessions;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use FlexCrm\Modules\Messenger\Domain\VaulterUploadSession;
use InvalidArgumentException;

final readonly class WireUploadSessions implements UploadSessions
{
    public function __construct(private MessengerWireClient $wire) {}

    public function create(MessengerAccess $access, AttachmentUpload $upload, array $file): VaulterUploadSession
    {
        $operation = new WireOperation('files.uploads.create_session', 'POST', '/internal/v1/files/uploads/create-session');
        $result = $this->wire->call($access, 'files', $operation, $upload->operationId, $upload->operationId, [
            'channel_id' => $upload->channelId,
            'message_id' => $upload->messageId,
            'size_bytes' => $file['size'],
            'content_sha256' => $file['sha256'],
            'media_type' => $file['mime'],
            'voice' => $upload->voice,
        ]);

        if ($result->status === 402) {
            throw new MessengerProblem(402, 'quota_storage_exceeded');
        }
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200) {
            throw new MessengerProblem(503, 'files_upload_session_unavailable');
        }
        $data = $result->data;
        if (!is_string($data?->pointer) || !is_string($data->upload_url ?? null)
            || str_contains($data->upload_url, "\r") || str_contains($data->upload_url, "\n")) {
            throw new MessengerProblem(503, 'files_upload_session_unavailable');
        }

        try {
            $pointer = VaulterPointer::parse($data->pointer);
        } catch (InvalidArgumentException) {
            throw new MessengerProblem(503, 'files_upload_session_unavailable');
        }
        if (!hash_equals($file['sha256'], $pointer->blobRef)) {
            throw new MessengerProblem(503, 'files_upload_session_unavailable');
        }
        $prior = $data->prior_clean_definitions ?? null;

        return new VaulterUploadSession($pointer, $data->upload_url, is_string($prior) ? $prior : null);
    }
}
