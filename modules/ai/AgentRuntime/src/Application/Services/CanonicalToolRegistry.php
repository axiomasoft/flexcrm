<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Services;

use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Contracts\ToolHandler;
use LogicException;

final class CanonicalToolRegistry
{
    /** @var array<string, ToolHandler> */
    private array $handlers = [];

    /** @param iterable<ToolHandler> $handlers */
    public function __construct(iterable $handlers)
    {
        foreach ($handlers as $handler) {
            $name = $handler->definition()->name;
            // CF-22: aifina tools are permitted for licensed app:accounting seats; marketing/campaign/psp remain blocked.
            if (preg_match('/(?:\A|[._])(?:marketing|campaign|campaigns|psp)(?:[._]|\z)/', $name)) {
                continue;
            }
            if (isset($this->handlers[$name])) {
                throw new LogicException('Duplicate canonical agent tool.');
            }
            $this->handlers[$name] = $handler;
        }
    }

    public function resolve(string $name): ToolHandler
    {
        return $this->handlers[$name] ?? throw new RuntimeFailure(403, 'tool_unavailable');
    }
}
