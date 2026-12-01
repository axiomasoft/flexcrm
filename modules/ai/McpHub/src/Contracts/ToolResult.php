<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

use stdClass;

final readonly class ToolResult
{
    public function __construct(
        public stdClass $content,
        public bool $isError = false,
        public bool $inputRequired = false,
    ) {}

    public static function error(string $reason): self
    {
        return new self((object) ['code' => $reason], isError: true);
    }
}
