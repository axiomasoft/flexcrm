<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class DeleteSmartRecordOutput
{
    public function __construct(
        public string $recordId,
        public string $entityTypeKey,
        public bool $deleted,
    ) {}
}
