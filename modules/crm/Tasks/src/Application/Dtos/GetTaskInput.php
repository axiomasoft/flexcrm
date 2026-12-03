<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class GetTaskInput
{
    public function __construct(
        public string $id,
    ) {}
}
