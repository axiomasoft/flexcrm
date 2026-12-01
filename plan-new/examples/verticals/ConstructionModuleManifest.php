<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\VerticalModuleContract;
use FlexCrm\Verticals\Construction\Application\Actions\ApproveKs2ActAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteObjectAction;
use FlexCrm\Verticals\Construction\Application\Contributors\ConstructionEntitiesContributor;
use FlexCrm\Verticals\Construction\Application\Contributors\ConstructionPermissionsContributor;
use FlexCrm\Verticals\Construction\Application\Contributors\ConstructionSettingsContributor;
use FlexCrm\Verticals\Construction\Application\Queries\GetEstimateSummaryQuery;
use FlexCrm\Verticals\Construction\Infrastructure\Lifecycle\ConstructionLifecycleHandler;
use FlexCrm\Verticals\Construction\Infrastructure\Providers\ConstructionServiceProvider;

/**
 * Golden reference Native Vertical (`Tier 2`):
 * - Schema `vert_construction` pre-installed in Golden Template (0 runtime DDL!);
 * - Per-seat commercial slot `app:construction` (`requiresPersonalAppSeat() === true`, NO company_owner bypass!);
 * - External subcontractor pool `app:construction_external`;
 * - Emits canonical `core.finance.document_ready.v1` to Outbox (consumed by `Billing` or `iFina` with 0 vertical->vertical imports).
 */
final readonly class ConstructionModuleManifest implements VerticalModuleContract
{
    public function moduleId(): string
    {
        return 'construction';
    }

    public function cell(): string
    {
        return 'crm';
    }

    public function ownedSchemas(): array
    {
        return ['vert_construction'];
    }

    public function tariffSlot(): string
    {
        return 'app:construction';
    }

    public function externalCollaboratorSlot(): ?string
    {
        return 'app:construction_external';
    }

    public function requiresPersonalAppSeat(): bool
    {
        return true;
    }

    public function lifecycleHandler(): ?string
    {
        return ConstructionLifecycleHandler::class;
    }

    public function operations(): array
    {
        return [
            CreateSiteObjectAction::class,
            ApproveKs2ActAction::class,
            GetEstimateSummaryQuery::class,
        ];
    }

    public function serviceProvider(): string
    {
        return ConstructionServiceProvider::class;
    }

    public function permissions(): ?PermissionCatalogContributor
    {
        return new ConstructionPermissionsContributor();
    }

    public function settings(): ?ModuleSettingsContributor
    {
        return new ConstructionSettingsContributor();
    }

    public function entities(): ?EntityTypeContributor
    {
        return new ConstructionEntitiesContributor();
    }

    public function consumers(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [
            new AppPlacementDescriptor(
                placementId: 'construction.deal.site_objects_tab',
                slot: PlacementSlot::EntityCardTab,
                surfaceMode: PlacementSurfaceMode::DeclarativeSdui,
                title: 'Объекты строительства и КС-2/КС-3',
                requiredTariffSlot: 'app:construction',
                requiresAppSeat: true,
                requiredPermission: 'construction.site_object.view',
                targetEntityTypes: ['sales.deal', 'projects.project'],
                dataOperationId: 'construction.estimate.get_summary',
            ),
        ];
    }
}
