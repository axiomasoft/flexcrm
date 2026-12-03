<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class ListProjectsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}
