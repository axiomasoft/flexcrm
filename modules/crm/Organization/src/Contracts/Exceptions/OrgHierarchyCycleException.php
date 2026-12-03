<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Exceptions;

use Throwable;

final class OrgHierarchyCycleException extends OrgStructureException
{
    public function __construct(string $message = 'Cannot move a hierarchy node beneath its own subtree.', ?Throwable $previous = null)
    {
        parent::__construct('cycle_detected', 422, $message, $previous);
    }
}
