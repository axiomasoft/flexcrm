<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use FlexCrm\Modules\AgentRuntime\Application\Ports\ToolExecutor;
use FlexCrm\Modules\AgentRuntime\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\AgentRuntime\Contracts\ToolCommand;

final readonly class RegisteredToolExecutor implements ToolExecutor
{
    public function __construct(private CanonicalToolRegistry $registry) {}

    public function call(ToolCommand $command): array
    {
        return $this->registry->resolve($command->tool->name)->execute($command);
    }

    public function reconcile(ToolCommand $command): ?array
    {
        return $this->registry->resolve($command->tool->name)->reconcile($command);
    }
}
