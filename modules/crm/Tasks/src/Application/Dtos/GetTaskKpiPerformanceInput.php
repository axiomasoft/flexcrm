<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class GetTaskKpiPerformanceInput
{
    public function __construct(
        public ?string $from = null,
        public ?string $through = null,
    ) {}
}
