<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;

interface CatalogRepositoryPort
{
    /** @return array<string, string> Published version IDs by plan code. */
    public function seed(TariffCatalog $catalog): array;
}
