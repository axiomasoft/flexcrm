<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class ListTasksInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}
