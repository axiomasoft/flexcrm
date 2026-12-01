<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface AuditOutboxLoad
{
    public function oldestPendingAgeMs(ScopeContext $scope): ?int;
}
