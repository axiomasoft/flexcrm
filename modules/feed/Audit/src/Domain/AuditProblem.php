<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use RuntimeException;

final class AuditProblem extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $problemCode)
    {
        parent::__construct($problemCode);
    }
}
