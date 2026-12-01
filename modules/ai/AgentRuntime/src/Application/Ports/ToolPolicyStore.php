<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;

interface ToolPolicyStore
{
    public function matchesExternalPin(RuntimePrincipal $scope, string $tool, string $hash): bool;
}
