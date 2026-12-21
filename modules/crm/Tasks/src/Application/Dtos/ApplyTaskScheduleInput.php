<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class ApplyTaskScheduleInput
{
    /**
     * @param array<string, int> $expectedVersions
     */
    public function __construct(
        public string $id,
        public string $planToken,
        public array $expectedVersions = [],
    ) {}
}
