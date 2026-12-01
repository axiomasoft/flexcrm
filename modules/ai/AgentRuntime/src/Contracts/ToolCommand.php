<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use stdClass;

final readonly class ToolCommand
{
    public const ACTOR_TYPE = 'ai_agent';

    /** @param list<string> $effectiveCapabilities */
    public function __construct(
        public RunContext $run,
        public ToolDefinition $tool,
        public ToolTarget $target,
        #[\SensitiveParameter] public stdClass $arguments,
        public string $operationId,
        public ?int $expectedVersion,
        public array $effectiveCapabilities,
        public ?RuntimePrincipal $approver = null,
    ) {}
}
