<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenToolsPlatform\Laravel\Managed\HostBindings;

interface ManagedHostBindingsFactory
{
    /** Build the qualified host ports anew for the admitted request or job. */
    public function bindings(): HostBindings;
}
