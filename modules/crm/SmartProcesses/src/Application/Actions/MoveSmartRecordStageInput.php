<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class MoveSmartRecordStageInput
{
    public function __construct(
        public string $typeSlug,
        public string $recordId,
        public string $targetStageId,
        public int $expectedVersion,
        public ?string $targetPipelineId = null,
    ) {}
}
