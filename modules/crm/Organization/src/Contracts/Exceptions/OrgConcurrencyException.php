<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Exceptions;

use Throwable;

final class OrgConcurrencyException extends OrgStructureException
{
    public function __construct(string $message = 'Concurrent org tree operation in progress.', ?Throwable $previous = null)
    {
        parent::__construct('command_in_progress', 409, $message, $previous);
    }
}
