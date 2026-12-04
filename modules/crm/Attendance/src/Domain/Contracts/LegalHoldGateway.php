<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Places statutory 402-FZ / Rosarchiv № 236 Legal Hold via `apps/files` (`files.legal_hold.place`).
 * Strictly executed OUTSIDE any open database transaction (`S04`).
 */
interface LegalHoldGateway
{
    /**
     * @return array{hold_id: string, retention_policy: string}
     */
    #[\NoDiscard]
    public function placeHold(
        string $nodeId,
        string $periodMonthYmd,
        string $retentionPolicy,
        OperationContext $ctx,
    ): array;
}
