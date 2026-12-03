<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class GetDocumentTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}
