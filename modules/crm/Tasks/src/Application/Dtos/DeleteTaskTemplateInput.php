<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class DeleteTaskTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}
