<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

interface McpQuotaRepository
{
    /** @return int|null Retry delay in seconds, or null when admitted. */
    public function admit(McpPrincipal $principal, bool $isToolCall): ?int;
}
