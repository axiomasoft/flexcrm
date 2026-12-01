<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

use RuntimeException;

final class McpFailure extends RuntimeException
{
    public function __construct(
        string $reason,
        public readonly int $status = 400,
        int $rpcCode = -32602,
        public readonly int|string|null $rpcId = null,
    ) {
        parent::__construct($reason, $rpcCode);
    }
}
