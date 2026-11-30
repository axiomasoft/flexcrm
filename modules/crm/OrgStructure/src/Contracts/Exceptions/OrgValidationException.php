<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Exceptions;

use Throwable;

final class OrgValidationException extends OrgStructureException
{
    public function __construct(string $message, string $errorCode = 'validation_failed', ?Throwable $previous = null)
    {
        parent::__construct($errorCode, 422, $message, $previous);
    }
}
