<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

use RuntimeException;

final class RuntimeFailure extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
