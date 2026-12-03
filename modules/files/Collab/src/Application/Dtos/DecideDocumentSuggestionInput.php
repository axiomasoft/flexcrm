<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class DecideDocumentSuggestionInput
{
    public function __construct(
        public string $id,
        public string $suggestion,
        public int $generation,
        public int $version,
        public string $commandId,
        public ?bool $accept = null,
    ) {}
}
