<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

interface ModelBackend
{
    /**
     * A route identifies a deployment qualified by the host. The backend must use the
     * durable ControLLM dispatch guard and emit only structured, payload-free telemetry.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function respond(RunContext $run, #[\SensitiveParameter] array $input, string $route): array;
}
