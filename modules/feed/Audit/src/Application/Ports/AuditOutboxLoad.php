<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface AuditOutboxLoad
{
    /** @return array{published_count: int, oldest_pending_age_ms: int}|null */
    public function sample(ScopeContext $scope): ?array;
}
