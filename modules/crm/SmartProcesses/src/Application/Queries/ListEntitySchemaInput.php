<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class ListEntitySchemaInput
{
    public function __construct(
        public string $entityTypeKey,
    ) {}
}
