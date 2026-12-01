<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Application;

use Closure;
use FlexCrm\Modules\AgentRuntime\Contracts\RunContext;
use LogicException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class CurrentOfficeRun
{
    private ?RunContext $run = null;

    public function get(): RunContext
    {
        return $this->run ?? throw new AccessDeniedHttpException('office_run_required');
    }

    public function within(RunContext $run, Closure $work): mixed
    {
        if ($this->run !== null) {
            throw new LogicException('An Office run is already active.');
        }
        $this->run = $run;
        try {
            return $work();
        } finally {
            $this->run = null;
        }
    }
}
