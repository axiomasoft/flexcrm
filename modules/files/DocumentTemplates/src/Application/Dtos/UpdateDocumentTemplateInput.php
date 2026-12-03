<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class UpdateDocumentTemplateInput
{
    /**
     * @param list<string> $schemaVariables
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $title,
        public string $engine,
        public string $entityScope,
        public string $sourceNodeId,
        public string $sourceRevisionId,
        public array $schemaVariables = [],
    ) {}
}
