<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Erasure;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureAuditEvidence;

final readonly class AuditErasureEvidence implements ErasureAuditEvidence
{
    /** @param Closure(ScopeContext, array, string, array, ?string): string $append */
    public function __construct(private Closure $append) {}

    public function appendRecord(ScopeContext $scope, string $jobId): string
    {
        return ($this->append)($scope, [
            'producer_cell' => 'comms', 'action' => 'audit.erasure.completed',
            'entity_type' => 'erasure', 'entity_id' => $jobId,
        ], $jobId, ['type' => 'system'], null);
    }
}
