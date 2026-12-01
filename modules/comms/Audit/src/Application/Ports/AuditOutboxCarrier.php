<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Contracts\PublishedEventReceipt;

interface AuditOutboxCarrier
{
    /** @param list<string> $consumers */
    public function enqueue(ScopeContext $scope, EventEnvelope $event, array $consumers): PublishedEventReceipt;

    public function relay(ScopeContext $scope, int $limit = 100): ?int;
}
