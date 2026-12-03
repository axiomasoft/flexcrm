<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class ListWorkflowIncidentsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}
