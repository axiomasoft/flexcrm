<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

final readonly class McpDeadline
{
    public function __construct(public int $inboundMs, public int $startedAtNs) {}

    public function remainingMs(): int
    {
        return max(0, $this->inboundMs - intdiv((int) hrtime(true) - $this->startedAtNs + 999_999, 1_000_000));
    }
}
