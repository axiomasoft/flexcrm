<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Contracts\TenantCommercePort;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;

final readonly class ManageCatalogHandler
{
    public function __construct(private TenantCommercePort $commerce, private StoreScopeGuard $scope) {}

    public function execute(array $store, string $kind, string $operation, ?string $id, array $input): array
    {
        if ($operation === 'list') {
            return $this->commerce->listRecords($store, $kind, $input['after'] ?? null);
        }
        if ($id !== null) {
            $record = $this->scope->requireRecord($store, $kind, $id, $operation !== 'show');
            if ($operation === 'show') {
                return $record;
            }
        }

        return $this->commerce->writeCatalog($store, $kind, $operation, $id, $input);
    }
}
