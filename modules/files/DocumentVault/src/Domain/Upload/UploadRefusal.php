<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Upload;

use RuntimeException;

final class UploadRefusal extends RuntimeException
{
    public function __construct(public readonly string $problem, public readonly int $status, public readonly bool $retryable = false)
    {
        parent::__construct($problem);
    }
}
