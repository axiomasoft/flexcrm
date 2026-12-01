<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface ErasureAuditEvidence
{
    /** Ensure the job has an idempotent audit record and return its audit record ID. */
    public function appendRecord(ScopeContext $scope, string $jobId): string;
}
