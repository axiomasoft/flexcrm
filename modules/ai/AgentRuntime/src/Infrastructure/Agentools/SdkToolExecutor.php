<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenTools\Contracts\ToolPort;
use AgenTools\Error\{ToolError, ToolExecutionResult};
use FlexCrm\Modules\AgentRuntime\Application\Actions\InvokeAgentToolAction;
use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure};

final readonly class SdkToolExecutor implements ToolPort
{
    public function __construct(private RunContext $run, private InvokeAgentToolAction $invoke) {}

    public function call(string $tool, #[\SensitiveParameter] array $arguments, string $idempotencyKey): ToolExecutionResult
    {
        try {
            return ToolExecutionResult::success($this->invoke->execute($this->run, $tool,
                json_encode((object) $arguments, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $idempotencyKey));
        } catch (RuntimeFailure $error) {
            return ToolExecutionResult::failure(new ToolError(
                'flexcrm.policy.'.$error->reason, 'policy', $error->reason === 'command_in_progress', $error->reason,
                context: ['http_status' => $error->status],
            ));
        }
    }
}
