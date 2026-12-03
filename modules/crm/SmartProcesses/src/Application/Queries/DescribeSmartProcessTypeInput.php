<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class DescribeSmartProcessTypeInput
{
    public function __construct(
        public string $typeSlug,
    ) {}
}
