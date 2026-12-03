<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class CreateTusUploadInput
{
    public function __construct(
        public string $driveId,
        public ?int $uploadLength = null,
        public ?string $parentId = null,
        public ?string $nodeId = null,
        public ?string $name = null,
        public ?string $mimeType = null,
        public ?string $sha256 = null,
    ) {}
}
