<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Contracts\TusSession;
use Vaulter\Drive\Models\Uploads\UploadSession;

final readonly class VaulterTusSession implements TusSession
{
    public function __construct(public UploadSession $row) {}

    public function driveId(): string
    {
        return (string) $this->row->drive_id;
    }

    public function sizeBytes(): int
    {
        return $this->row->total_size_bytes;
    }

    public function receivedBytes(): int
    {
        return (int) $this->row->received_bytes;
    }

    public function expectedSha256(): ?string
    {
        return $this->row->expected_sha256;
    }
}
