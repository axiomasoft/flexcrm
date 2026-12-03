<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class StartTaskTimerInput
{
    public function __construct(
        public string $id,
        public bool $autoStopPrevious = false,
    ) {}
}
