<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class CompleteVaultUploadInput
{
    public function __construct(
        public string $uploadId,
        public ?string $idempotencyKey = null,
    ) {}
}
