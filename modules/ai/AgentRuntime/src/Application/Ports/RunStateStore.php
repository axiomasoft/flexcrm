<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimePrincipal};
use FlexCrm\Modules\AgentRuntime\Domain\{Integrity, RunState};

interface RunStateStore
{
    public function active(RunContext $run): RunState;

    public function load(RuntimePrincipal $viewer, string $runId): RunState;

    public function latch(RunContext $run, Integrity $integrity): void;

    /** Fence affected threads and waiting approvals before the caller acknowledges a verified change. */
    public function fence(RuntimePrincipal $scope, string $changeId, int $watermark, ?string $previousRole): void;
}
