<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class DeleteProjectInput
{
    public function __construct(
        public string $id,
    ) {}
}
