<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Domain;

use RuntimeException;

final class IdentityProblem extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status)
    {
        parent::__construct($errorCode);
    }
}
