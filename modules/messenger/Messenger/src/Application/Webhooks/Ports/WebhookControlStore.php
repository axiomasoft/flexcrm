<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface WebhookControlStore
{
    public function page(ScopeContext $scope, bool $deliveries, ?string $after, int $limit): array;

    public function delivery(ScopeContext $scope, string $id): array;

    public function create(ScopeContext $scope, string $id, string $key, string $digest, array $values): array;

    public function mutate(ScopeContext $scope, string $command, string $id, string $key, string $digest,
        string $revision, array $values): array;
}
