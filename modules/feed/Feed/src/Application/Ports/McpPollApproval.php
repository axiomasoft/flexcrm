<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface McpPollApproval
{
    /** Consume the host's confirmed, request-bound tool invocation and resolve its admitted principal. */
    public function consume(ScopeContext $scope, string $toolName, array $arguments): FeedAccess;
}
