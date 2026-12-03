<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class DeleteTaskInput
{
    public function __construct(
        public string $id,
        public int $version,
    ) {}
}
