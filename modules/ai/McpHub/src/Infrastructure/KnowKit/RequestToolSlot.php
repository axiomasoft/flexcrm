<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\KnowKit;

use KnowKit\Bridge\Mcp\Server\McpTool;
use KnowKit\Bridge\Mcp\Server\McpToolSlot;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
final readonly class RequestToolSlot implements McpToolSlot
{
    /** @param list<McpTool> $tools */
    public function __construct(private array $tools) {}

    public function tools(): array
    {
        return $this->tools;
    }
}
