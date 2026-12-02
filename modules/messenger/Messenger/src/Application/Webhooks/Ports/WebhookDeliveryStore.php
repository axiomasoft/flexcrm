<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;

interface WebhookDeliveryStore
{
    public function claim(ScopeContext $scope, string $id, string $token): ?array;

    public function prepare(ScopeContext $scope, string $id, string $token, array $headers): bool;

    public function settle(ScopeContext $scope, string $id, string $token, DeliveryResult $result,
        string $status, ?int $delaySeconds): void;
}
