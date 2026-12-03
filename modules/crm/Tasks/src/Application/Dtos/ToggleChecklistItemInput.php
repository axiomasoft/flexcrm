<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class ToggleChecklistItemInput
{
    public function __construct(
        public string $id,
        public string $item,
        public ?bool $isCompleted = null,
    ) {}
}
