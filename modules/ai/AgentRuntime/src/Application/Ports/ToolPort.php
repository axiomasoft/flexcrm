<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

use FlexCrm\Modules\AgentRuntime\Contracts\ToolCommand;

interface ToolPort
{
    /** @return array<string, mixed> */
    public function call(ToolCommand $command): array;

    /** @return array<string, mixed>|null */
    public function reconcile(ToolCommand $command): ?array;
}
