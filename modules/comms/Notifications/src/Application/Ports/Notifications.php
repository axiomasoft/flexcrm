<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;

interface Notifications
{
    public function stage(?string $company, NotificationInput $input, bool $publishRealtime = true): bool;

    public function inbox(ScopeContext $scope, ?string $before, bool $unreadOnly): array;

    public function markRead(ScopeContext $scope, ?string $id): int;

    public function preferences(ScopeContext $scope): array;

    public function savePreference(ScopeContext $scope, string $category, string $mode, ?array $quiet): void;

    public function dueDigest(ScopeContext $scope): array;

    public function markEmailed(ScopeContext $scope, array $items): int;
}
