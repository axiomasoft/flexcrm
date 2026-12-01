<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

final readonly class RunContext
{
    public function __construct(
        public RuntimePrincipal $initiator,
        public string $runId,
        public string $sessionId,
        public string $agentRoleId,
        public bool $rfLocalOnly = true,
    ) {}
}
