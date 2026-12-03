<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class CreateBlueprintOutput
{
    public function __construct(
        public string $blueprintId,
        public string $blueprintKind,
        public string $title,
        public int $tasksCount,
        public int $dagEdgesCount,
    ) {}
}
