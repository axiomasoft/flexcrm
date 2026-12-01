<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales;

use FlexCrm\Modules\Sales\Application\Actions\CreateDealAction;
use FlexCrm\Modules\Sales\Application\Actions\MoveDealStageAction;
use FlexCrm\Modules\Sales\Application\Contributors\SalesEntitiesContributor;
use FlexCrm\Modules\Sales\Application\Contributors\SalesPermissionsContributor;
use FlexCrm\Modules\Sales\Application\Contributors\SalesSettingsContributor;
use FlexCrm\Modules\Sales\Application\Queries\GetDealQuery;
use FlexCrm\Modules\Sales\Application\Queries\ListDealsQuery;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\SyncQuoteToDealConsumer;
use FlexCrm\Modules\Sales\Infrastructure\Providers\SalesServiceProvider;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Golden reference ModuleManifest for `modules/crm/Sales` (renamed from tautological `modules/crm/Crm`).
 */
final readonly class SalesModuleManifest implements ModuleManifest
{
    public function moduleId(): string
    {
        return 'sales';
    }

    public function cell(): string
    {
        return 'crm';
    }

    public function ownedSchemas(): array
    {
        return ['sales'];
    }

    public function operations(): array
    {
        return [
            CreateDealAction::class,
            MoveDealStageAction::class,
            GetDealQuery::class,
            ListDealsQuery::class,
        ];
    }

    public function serviceProvider(): string
    {
        return SalesServiceProvider::class;
    }

    public function permissions(): ?PermissionCatalogContributor
    {
        return new SalesPermissionsContributor();
    }

    public function settings(): ?ModuleSettingsContributor
    {
        return new SalesSettingsContributor();
    }

    public function entities(): ?EntityTypeContributor
    {
        return new SalesEntitiesContributor();
    }

    public function consumers(): array
    {
        return [
            new ConsumerRegistration(
                eventName: 'commerce.quote.finalized.v1',
                consumerClass: SyncQuoteToDealConsumer::class,
            ),
        ];
    }

    public function placements(): array
    {
        return [];
    }
}
