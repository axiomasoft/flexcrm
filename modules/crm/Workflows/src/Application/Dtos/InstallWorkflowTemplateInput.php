<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class InstallWorkflowTemplateInput
{
    public function __construct(
        public string $id,
        public string $definitionId,
        public int $revision,
    ) {}
}
