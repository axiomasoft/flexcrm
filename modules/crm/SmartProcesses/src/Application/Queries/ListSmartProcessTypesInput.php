<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class ListSmartProcessTypesInput
{
    public function __construct(
        public int $limit = 50,
    ) {}
}
