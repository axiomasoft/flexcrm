<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class ExportComplianceBundleInput
{
    public function __construct(
        public string $fromDate,
        public string $toDate,
        public string $format = 'jcs_ndjson',
    ) {}
}
