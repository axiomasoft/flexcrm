<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Domain;

use FlexCrm\Modules\TenantCommerce\Contracts\TenantCommercePort;

final readonly class StoreScopeGuard
{
    public function __construct(private TenantCommercePort $commerce) {}

    public function requireStore(string $company, string $store, string $channel): array
    {
        return $this->commerce->findStore($company, $store, $channel) ?? throw TenantCommerceException::missing();
    }

    public function requireRecord(array $store, string $kind, string $id, bool $lock = false): array
    {
        return $this->commerce->findRecord($store, $kind, $id, $lock) ?? throw TenantCommerceException::missing();
    }
}
