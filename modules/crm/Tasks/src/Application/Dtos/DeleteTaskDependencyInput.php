<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class DeleteTaskDependencyInput
{
    public function __construct(
        public string $id,
        public string $successor,
    ) {}
}
