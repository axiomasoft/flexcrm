<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

use FlexCrm\Modules\AgentRuntime\Contracts\ToolTarget;

final readonly class ToolPreview
{
    public function __construct(
        public string $id,
        public string $runId,
        public string $sessionId,
        public string $tool,
        public string $contractHash,
        public string $capability,
        public string $key,
        public string $fingerprint,
        public ToolTarget $target,
        public int $expectedVersion,
        public string $actor,
        public string $role,
        public int $policyEpoch,
        public int $tariffEpoch,
        public string $sealed,
        public string $status = 'prepared_awaiting_hitl',
        public bool $expired = false,
    ) {}
}
