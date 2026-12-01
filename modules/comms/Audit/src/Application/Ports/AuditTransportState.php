<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface AuditTransportState
{
    public function observe(ScopeContext $scope, ?int $publishedCount, bool $ageExceeded): bool;

    public function active(ScopeContext $scope): bool;
}
