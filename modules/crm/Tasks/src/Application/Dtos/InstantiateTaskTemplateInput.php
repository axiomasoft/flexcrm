<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class InstantiateTaskTemplateInput
{
    public function __construct(
        public string $id,
        public string $projectId,
        public string $anchorAt,
    ) {}
}
