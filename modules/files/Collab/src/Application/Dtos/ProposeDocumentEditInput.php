<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class ProposeDocumentEditInput
{
    /**
     * @param array<string, mixed> $selector
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $documentId,
        public string $id,
        public int $generation,
        public int $basePosition,
        public int $schemaVersion,
        public string $kind,
        public string $blockId,
        public ?string $groupId = null,
        public ?int $fromUtf16 = null,
        public ?int $toUtf16 = null,
        public ?string $before = null,
        public ?string $after = null,
        public array $selector = [],
        public array $payload = [],
    ) {}
}
