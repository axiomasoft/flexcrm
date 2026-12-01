<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Contracts\{AccessGrants, AgentAccessAuthority, RunContext, RuntimeFailure, RuntimePrincipal, ToolDefinition, ToolTarget};

final readonly class DualNarrowingAuthorizer
{
    public function __construct(private AgentAccessAuthority $authority) {}

    public function authorize(
        RunContext $run,
        ToolDefinition $tool,
        ?ToolTarget $target = null,
        ?RuntimePrincipal $approver = null,
    ): AccessGrants {
        $initiator = $run->initiator;
        if ($approver !== null && ($approver->company() !== $initiator->company()
            || $approver->scope->accountId !== $initiator->scope->accountId
            || $approver->scope->incarnation !== $initiator->scope->incarnation)) {
            throw new RuntimeFailure(403, 'tool_forbidden');
        }
        $grants = $this->authority->grants($run, $tool, $target, $approver);
        foreach ($approver === null ? [$initiator] : [$initiator, $approver] as $principal) {
            if ($principal->policyEpoch !== $grants->policyEpoch || $principal->tariffEpoch !== $grants->tariffEpoch) {
                throw new RuntimeFailure(403, 'invalidated_policy_drift');
            }
        }
        if (!in_array($tool->feature, $grants->tariffFeatures, true)
            || !in_array($tool->name, $grants->allowedTools, true)
            || !in_array($tool->capability, $grants->agentCapabilities, true)
            || !in_array($tool->capability, $grants->initiatorCapabilities, true)
            || ($target !== null && !$grants->resourceAllowed)) {
            throw new RuntimeFailure(403, 'tool_forbidden');
        }
        if ($approver !== null && (!in_array($tool->capability, $grants->approverCapabilities, true)
            || !$grants->approverResourceAllowed
            || ($approver->actor() !== $initiator->actor()
                && !in_array('ai.hitl.approve_delegated', $grants->approverCapabilities, true)))) {
            throw new RuntimeFailure(403, 'approval_forbidden');
        }

        return $grants;
    }

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }
}
