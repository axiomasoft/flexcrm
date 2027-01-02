<?php

declare(strict_types=1);

use FlexCrm\Central\Providers\AiMeteringAuthorityServiceProvider;
use FlexCrm\Central\Providers\BillingEntitlementsServiceProvider;
use FlexCrm\Central\Providers\BilliumInvoiceServiceProvider;
use FlexCrm\Central\Providers\ContextBoundaryServiceProvider;
use FlexCrm\Central\Providers\TarifflerMigrationPrunerServiceProvider;
use FlexCrm\Central\Providers\WireServiceProvider;
use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Identity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;

return [
    ContextBoundaryServiceProvider::class,
    WireServiceProvider::class,
    GlobalIdentityServiceProvider::class,
    EntitlementsServiceProvider::class,
    TarifflerMigrationPrunerServiceProvider::class,
    AiMeteringAuthorityServiceProvider::class,
    AiMeteringServiceProvider::class,
    ProvisioningServiceProvider::class,
    SaasBillingServiceProvider::class,
    BillingEntitlementsServiceProvider::class,
    BilliumInvoiceServiceProvider::class,
];
