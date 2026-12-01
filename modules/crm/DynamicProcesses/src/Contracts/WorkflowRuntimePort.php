<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface WorkflowRuntimePort
{
    /** Uses the admitted principal and company at transaction level zero. */
    public function startInstance(string $definitionId, string $subjectType, string $subjectId, string $commandId, array $context = []): array;

    public function cancelInstance(string $instanceId): array;

    public function describeInstance(string $instanceId): array;
}
