<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\KnowKit;

use KnowKit\Bridge\Mcp\Server\McpTool;

final readonly class ToolSlotRequest
{
    /** @param list<McpTool> $tools */
    public function __construct(private array $tools) {}

    public function tools(): array
    {
        return $this->tools;
    }
}
