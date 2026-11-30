<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Exceptions;

use RuntimeException;
use Throwable;

abstract class OrgStructureException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
