<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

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
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_upload_operation_id', 'Invalid attachment upload operation_id.');
        }
    }

    /** @return array{size: int, sha256: string, mime: string} */
    public function inspect(): array
    {
        $size = filesize($this->path);
        if (!is_int($size) || $size < 1 || $size > ($this->voice ? 25 : 100) * 1024 * 1024) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.file_size_exceeded', 'Uploaded file size is outside allowed bounds.', httpStatusOverride: 413);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($this->path);
        if (!is_string($mime) || ($this->voice && !in_array($mime, [
            'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm', 'audio/mp4',
            'audio/flac', 'application/ogg', 'video/webm',
        ], true))) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.unsupported_media_type', 'Unsupported attachment media type.');
        }

        $digest = hash_file('sha256', $this->path);
        if ($digest === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.unreadable_upload', 'Uploaded file is unreadable.');
        }

        return ['size' => $size, 'sha256' => $digest, 'mime' => $mime];
    }
}
