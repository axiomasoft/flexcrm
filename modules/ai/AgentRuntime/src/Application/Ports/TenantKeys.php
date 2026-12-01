<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimePrincipal;

interface TenantKeys
{
    /** Returns a 32-byte key. Missing accounts, purposes or old versions must fail closed. */
    public function key(RuntimePrincipal $tenant, string $purpose, int $version): string;
}
