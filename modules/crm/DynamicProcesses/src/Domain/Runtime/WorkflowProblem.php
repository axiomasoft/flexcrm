<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Runtime;

use RuntimeException;

final class WorkflowProblem extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status = 422)
    {
        parent::__construct($errorCode);
    }
}
