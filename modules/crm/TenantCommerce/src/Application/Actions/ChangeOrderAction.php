<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Application\Actions;

use FlexCrm\Modules\TenantCommerce\Contracts\TenantCommercePort;
use FlexCrm\Modules\TenantCommerce\Domain\StoreScopeGuard;

final readonly class ChangeOrderAction
{
    public function __construct(private TenantCommercePort $commerce, private StoreScopeGuard $scope) {}

    public function execute(array $store, string $operation, string $id, array $input): array
    {
        $order = $this->scope->requireRecord($store, 'orders', $id, lock: true);
        if ($operation === 'cancel' && $order['state'] === 'cancelled') {
            return $order;
        }
        $updated = $this->commerce->changeOrder($store, $operation, $order, $input);
        $revision = max((int) $order['version'] + 1, (int) $updated['version']);
        $this->commerce->publish('commerce.order.changed', 'order', $id, $revision, [
            'state' => $updated['state'], 'total_minor' => (string) $updated['total_minor'],
        ]);

        return $updated;
    }
}
