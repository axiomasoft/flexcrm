<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\AgentRuntime\Application\Ports\ToolPolicyStore;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, RuntimePrincipal};

final readonly class VerifyExternalToolPinAction
{
    public function __construct(private ToolPolicyStore $policies, private JcsCanonicalizer $jcs) {}

    public function execute(RuntimePrincipal $scope, string $name, string $description, \stdClass $inputSchema): void
    {
        $definition = json_encode(compact('name', 'description', 'inputSchema'), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $this->jcs->canonicalize($definition));
        if (!$this->policies->matchesExternalPin($scope, $name, $hash)) {
            throw new RuntimeFailure(403, 'external_tool_quarantined');
        }
    }
}
