<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

use RuntimeException;

final class ProvisioningProblem extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $detail,
        public readonly bool $retryable,
        public readonly ?int $retryAfter,
    ) {
        parent::__construct($detail, $status);
    }
}
