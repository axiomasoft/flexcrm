<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application;

use FlexCrm\Modules\Entitlements\Application\Actions\SeedTariffCatalogAction;

final readonly class TariffCatalogSeeder
{
    public function __construct(private SeedTariffCatalogAction $action) {}

    /** @return array<string, string> Published version IDs by plan code. */
    public function seed(): array
    {
        return $this->action->execute();
    }
}
