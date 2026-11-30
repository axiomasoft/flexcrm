<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Ports\CatalogRepositoryPort;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;

final readonly class SeedTariffCatalogAction
{
    public function __construct(
        private TariffCatalog $catalog,
        private CatalogRepositoryPort $repository,
    ) {}

    /** @return array<string, string> Published version IDs by plan code. */
    public function execute(): array
    {
        return $this->repository->seed($this->catalog);
    }
}
