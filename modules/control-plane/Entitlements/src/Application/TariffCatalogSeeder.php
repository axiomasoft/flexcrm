<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application;

use FlexCrm\Modules\Entitlements\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;

final readonly class TariffCatalogSeeder
{
    public function __construct(private TariffCatalog $catalog, private CatalogRepository $repository) {}

    /** @return array<string, string> Published version IDs by plan code. */
    public function seed(): array
    {
        return $this->repository->seed($this->catalog);
    }
}
