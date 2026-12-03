<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class EvolveSmartProcessSchemaOutput
{
    public function __construct(
        public string $processTypeId,
        public string $slug,
        public string $entityTypeKey,
        public string $title,
        public int $schemaVersion,
        public bool $dryRun,
        public bool $registeredInEntityDirectory,
        public int $stagesUpserted,
        public int $flsPoliciesUpserted,
        public int $ddlStatementsExecuted = 0,
    ) {}
}
