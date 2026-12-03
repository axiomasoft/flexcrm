<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class CreatedProjectOutput
{
    public function __construct(
        public string $id,
    ) {}
}
