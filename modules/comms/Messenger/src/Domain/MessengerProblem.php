<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use RuntimeException;

final class MessengerProblem extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $problemCode)
    {
        parent::__construct($problemCode);
    }
}
