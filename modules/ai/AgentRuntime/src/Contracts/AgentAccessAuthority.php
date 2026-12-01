<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

interface AgentAccessAuthority
{
    /** Resolve current grants for the exact active roles, account, agent and resource. */
    public function grants(
        RunContext $run,
        ToolDefinition $tool,
        ?ToolTarget $target,
        ?RuntimePrincipal $approver = null,
    ): AccessGrants;

    /** Recheck session membership, role and both epochs at the delivery boundary. */
    public function mayDeliver(RunContext $run): bool;
}
