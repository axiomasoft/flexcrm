<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class GetWorkflowInstanceInput
{
    public function __construct(
        public string $id,
    ) {}
}
