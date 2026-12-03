<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class AddDocumentCommentInput
{
    /**
     * @param array<string, mixed> $anchor
     */
    public function __construct(
        public string $id,
        public string $body,
        public array $anchor,
        public ?string $idempotencyKey = null,
    ) {}
}
