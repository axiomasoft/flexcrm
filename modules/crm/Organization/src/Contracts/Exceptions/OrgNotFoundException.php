<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Exceptions;

use Throwable;

final class OrgNotFoundException extends OrgStructureException
{
    public function __construct(string $message = 'Organization record not found.', ?Throwable $previous = null)
    {
        parent::__construct('not_found', 404, $message, $previous);
    }
}
