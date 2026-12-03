<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class ArchiveDocumentCommentInput
{
    public function __construct(
        public string $id,
        public string $comment,
        public int $version,
        public bool $value,
    ) {}
}
