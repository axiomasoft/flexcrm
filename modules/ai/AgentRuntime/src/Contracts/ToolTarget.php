<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use InvalidArgumentException;

final readonly class ToolTarget
{
    public function __construct(
        public string $type,
        public string $id,
        public int $records = 1,
        public ?string $recipient = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $type)
            || !preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id) || $records < 0) {
            throw new InvalidArgumentException('Invalid registered tool target.');
        }
    }
}
