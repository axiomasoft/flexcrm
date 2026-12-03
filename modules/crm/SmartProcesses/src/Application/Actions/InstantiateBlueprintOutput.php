<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class InstantiateBlueprintOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $tasks
     * @param list<array<string, string|int|bool|null>> $dagEdges
     */
    public function __construct(
        public string $blueprintId,
        public string $blueprintKind,
        public string $anchorDate,
        public ?string $recurrenceRrule,
        public array $tasks,
        public array $dagEdges,
    ) {}
}
