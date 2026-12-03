<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class TaskTemplateNodeInput
{
    /**
     * @param list<TaskTemplateIntraDependencyInput> $intraDependenciesJson
     */
    public function __construct(
        public string $nodeKey,
        public string $title,
        public ?string $parentNodeKey = null,
        public ?int $relativeStartOffsetMin = null,
        public ?int $relativeDueOffsetMin = null,
        public string $calendarMode = 'calendar',
        public array $intraDependenciesJson = [],
    ) {}
}
