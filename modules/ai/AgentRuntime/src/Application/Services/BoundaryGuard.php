<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Contracts\{AccessGrants, RuntimeFailure, ToolDefinition, ToolRisk};
use FlexCrm\Modules\AgentRuntime\Domain\{Integrity, RunState};

final class BoundaryGuard
{
    public function assertAllowed(RunState $state, ToolDefinition $tool, AccessGrants $grants): void
    {
        if ($state->integrity->value < Integrity::InternalContent->value || !$tool->risk->crossesTrustBoundary()) {
            return;
        }
        if (!in_array($tool->intentClass, $state->trustedIntents, true)
            || ($tool->risk === ToolRisk::ExternalEgress && !$grants->trustedRecipient)) {
            throw new RuntimeFailure(403, 'tainted_control_flow_denied');
        }
    }
}
