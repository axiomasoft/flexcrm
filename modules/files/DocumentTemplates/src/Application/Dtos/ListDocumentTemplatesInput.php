<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class ListDocumentTemplatesInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}
