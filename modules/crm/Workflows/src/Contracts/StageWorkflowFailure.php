<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Contracts;

use RuntimeException;
use Throwable;

final class StageWorkflowFailure extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 422,
        ?Throwable $previous = null,
    ) {
        parent::__construct($errorCode, $status, $previous);
    }
}
