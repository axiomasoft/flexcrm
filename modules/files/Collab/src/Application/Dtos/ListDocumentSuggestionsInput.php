<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class ListDocumentSuggestionsInput
{
    public function __construct(
        public string $id,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {}
}
