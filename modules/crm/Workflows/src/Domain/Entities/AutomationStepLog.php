<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;

/**
 * Step execution audit log (`workflows.automation_step_logs`).
 */
final readonly class AutomationStepLog
{
    /**
     * @param array<string, mixed> $evalTrace
     * @param array<string, mixed> $inputSnapshot
     * @param array<string, mixed> $outputSnapshot
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $runId,
        public int $stepIdx,
        public string $robotCode,
        public ?string $providerAppId,
        public StepOutcomeState $status,
        public int $attempt = 1,
        public int $durationMs = 0,
        public array $evalTrace = [],
        public array $inputSnapshot = [],
        public array $outputSnapshot = [],
        public ?string $errorCode = null,
        public ?string $errorDetail = null,
        public ?string $createdAtIso = null,
    ) {}
}
