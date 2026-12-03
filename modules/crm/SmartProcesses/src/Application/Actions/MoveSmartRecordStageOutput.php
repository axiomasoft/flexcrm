<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class MoveSmartRecordStageOutput
{
    public function __construct(
        public string $recordId,
        public string $entityTypeKey,
        public ?string $previousStageId,
        public string $currentStageId,
        public ?string $pipelineId,
        public int $version,
    ) {}
}
