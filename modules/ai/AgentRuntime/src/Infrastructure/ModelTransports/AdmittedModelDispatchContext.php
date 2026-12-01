<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports;

use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure};
use Illuminate\Contracts\Foundation\Application;

final readonly class AdmittedModelDispatchContext implements ModelDispatchContext
{
    public function __construct(private Application $app) {}

    public function current(RunContext $run): ModelDispatch
    {
        // The admitted job binds this record from its persisted metering intent.
        if (!$this->app->bound(ModelDispatch::class)) {
            throw new RuntimeFailure(503, 'model_dispatch_unavailable');
        }
        $dispatch = $this->app->make(ModelDispatch::class);
        if ($dispatch->runId !== $run->runId) {
            throw new RuntimeFailure(403, 'model_dispatch_scope_mismatch');
        }

        return $dispatch;
    }
}
