<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface NotificationEventStore
{
    public function clear(ScopeContext $scope, string $event, string $actor, ?string $company): void;

    /** @param callable(list<string>, bool): void $stage */
    public function forTargets(ScopeContext $scope, string $company, string $post, string $event, ?string $after, callable $stage): ?string;

    public function batch(ScopeContext $scope, callable $operation): void;
}
