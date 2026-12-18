<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

final readonly class TusUploadOptions
{
    public function __construct(
        public int $length,
        public ?string $parent,
        public ?string $node,
        public ?string $name,
        public ?string $mime,
        public ?string $sha256,
        public ?int $expectedSequence = null,
    ) {}
}
