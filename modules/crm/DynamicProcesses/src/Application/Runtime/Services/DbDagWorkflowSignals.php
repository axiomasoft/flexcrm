<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Runtime\Services;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\Actions\DecideApprovalAction;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\Actions\SignalWorkflowAction;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowSignalPort;

final readonly class DbDagWorkflowSignals implements WorkflowSignalPort
{
    public function __construct(private DecideApprovalAction $decide, private SignalWorkflowAction $signal) {}

    public function signalApprovalDecision(string $stepId, string $assignmentId, bool $approve, string $commandId): array
    {
        return $this->decide->execute($stepId, $assignmentId, $approve, $commandId);
    }

    public function signalDomainEvent(string $instanceId, string $signal, string $commandId, array $payload = []): array
    {
        return $this->signal->execute('wait_event', $instanceId, $signal, $commandId, $payload);
    }

    public function signalExternalCallback(string $instanceId, string $signal, string $commandId, array $payload = []): array
    {
        return $this->signal->execute('wait_callback', $instanceId, $signal, $commandId, $payload);
    }
}
