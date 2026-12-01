<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface WorkflowSignalPort
{
    public function signalApprovalDecision(string $stepId, string $assignmentId, bool $approve, string $commandId): array;

    public function signalDomainEvent(string $instanceId, string $signal, string $commandId, array $payload = []): array;

    public function signalExternalCallback(string $instanceId, string $signal, string $commandId, array $payload = []): array;
}
