<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class ExportComplianceBundleOutput
{
    public function __construct(
        public string $exportId,
        public string $snapshotXmin,
        public int $eventCount,
    ) {}
}
