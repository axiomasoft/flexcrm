<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class ListWorkflowApprovalsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}
