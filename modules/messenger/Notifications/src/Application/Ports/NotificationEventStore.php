<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface NotificationEventStore
{
    public function clear(ScopeContext $scope, string $event, string $actor, ?string $company): void;

    public function batch(ScopeContext $scope, callable $operation): void;
}
