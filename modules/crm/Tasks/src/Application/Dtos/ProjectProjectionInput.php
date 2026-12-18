<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class ProjectProjectionInput
{
    /** @param array<string,mixed> $fields */
    public function __construct(
        public string $companyId,
        public string $projectId,
        public array $fields,
        public bool $delete = false,
    ) {}
}
