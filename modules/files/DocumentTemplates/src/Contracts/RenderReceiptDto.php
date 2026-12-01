<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Contracts;

final readonly class RenderReceiptDto
{
    public function __construct(
        public string $jobId,
        public string $status,
        public ?string $vaulterRef = null,
        public ?string $legalHoldId = null,
        public ?string $sha256 = null,
        public ?int $bytesSize = null,
        public ?string $errorCode = null,
    ) {}

    /** @return array<string, string|int|null> */
    public function fields(): array
    {
        return [
            'render_job_id' => $this->jobId, 'status' => $this->status, 'vaulter_ref' => $this->vaulterRef,
            'legal_hold_id' => $this->legalHoldId, 'sha256' => $this->sha256,
            'bytes_size' => $this->bytesSize, 'error_code' => $this->errorCode,
        ];
    }
}
