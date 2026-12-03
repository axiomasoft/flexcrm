<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

/**
 * Pure contract verifying external I/O executes strictly outside active database transactions (`S04`).
 */
interface TransactionBoundaryGuard
{
    public function assertOutsideTransaction(string $sinkName): void;
}
