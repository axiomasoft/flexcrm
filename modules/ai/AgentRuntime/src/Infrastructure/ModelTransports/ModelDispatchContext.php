<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;

interface ModelDispatchContext
{
    /** Resolve a persisted, authorized intent for this invocation. */
    public function current(RunContext $run): ModelDispatch;
}
