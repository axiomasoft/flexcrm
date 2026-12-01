<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

final readonly class McpCallContext
{
    public function __construct(
        public McpPrincipal $principal,
        public McpDeadline $deadline,
        public ?string $traceparent,
    ) {}
}
