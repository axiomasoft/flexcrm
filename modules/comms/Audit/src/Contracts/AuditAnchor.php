<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

interface AuditAnchor
{
    /** Publish or reconcile the exact signed head under its stable operation ID. */
    public function anchor(string $operationId, string $head, array $signature): string;
}
