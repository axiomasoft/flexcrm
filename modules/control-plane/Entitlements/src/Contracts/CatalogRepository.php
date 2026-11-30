<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;

interface CatalogRepository
{
    /** @return array<string, string> Published version IDs by plan code. */
    public function seed(TariffCatalog $catalog): array;
}
