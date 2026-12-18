<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Domain\RealtimeIntent;

interface RealtimeIntents
{
    public function claim(ScopeContext $scope, bool $notification, bool $reconcile): ?RealtimeIntent;

    public function canPublish(ScopeContext $scope, RealtimeIntent $intent): bool;

    /** @return array{state: string, nextAt: ?string} */
    public function notificationDecision(ScopeContext $scope, RealtimeIntent $intent): array;

    public function deferNotification(ScopeContext $scope, RealtimeIntent $intent, DateTimeImmutable $nextAt, bool $reconcile): bool;

    public function finish(ScopeContext $scope, RealtimeIntent $intent, string $state): bool;

    public function expireLeases(ScopeContext $scope): int;
}
