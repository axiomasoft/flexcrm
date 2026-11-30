<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;


final readonly class AttachmentUpload
{
    public function __construct(
        public string $operationId,
        public string $channelId,
        public string $messageId,
        public string $path,
        public bool $voice,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $operationId) !== 1) {
            throw new MessengerProblem(422, 'invalid_upload_operation_id');
        }
    }

    /** @return array{size: int, sha256: string, mime: string} */
    public function inspect(): array
    {
        $size = filesize($this->path);
        if (!is_int($size) || $size < 1 || $size > ($this->voice ? 25 : 100) * 1024 * 1024) {
            throw new MessengerProblem(413, 'file_size_exceeded');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($this->path);
        if (!is_string($mime) || ($this->voice && !in_array($mime, [
            'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm', 'audio/mp4',
            'audio/flac', 'application/ogg', 'video/webm',
        ], true))) {
            throw new MessengerProblem(422, 'unsupported_media_type');
        }

        $digest = hash_file('sha256', $this->path);
        if ($digest === false) {
            throw new MessengerProblem(422, 'unreadable_upload');
        }

        return ['size' => $size, 'sha256' => $digest, 'mime' => $mime];
    }
}
