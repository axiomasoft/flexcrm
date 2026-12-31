<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction;

use FlexCrm\Sdk\VerticalModuleContract;
use FlexCrm\Verticals\Construction\Application\Actions\AcceptWorkOrderProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\ApplySmetaRepairAction;
use FlexCrm\Verticals\Construction\Application\Actions\ApproveEstimateAction;
use FlexCrm\Verticals\Construction\Application\Actions\AssignExternalContractorAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderAction;
use FlexCrm\Verticals\Construction\Application\Actions\DispatchKs2Edo691Action;
use FlexCrm\Verticals\Construction\Application\Actions\FinalizeKs2ActAction;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs2ActAction;
use FlexCrm\Verticals\Construction\Application\Actions\GenerateKs3CertificateAction;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateAction;
use FlexCrm\Verticals\Construction\Application\Actions\LogWorkProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitExternalPackageAction;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitKsActAction;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitWorkOrderProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\UpdateSiteWbsAction;
use FlexCrm\Verticals\Construction\Application\Actions\ValidateEstimate421PrAction;
use FlexCrm\Verticals\Construction\Application\Queries\GetEstimateDetailsQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2ActConfirmedRevisionQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2Ks3SummaryQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetOverbillingHeadroomQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetSiteBudgetQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetSiteDashboardQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetSmetaValidationReportQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ListWorkOrdersQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ProposeSmetaRepairQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ReconcileExternalSubmissionQuery;
use FlexCrm\Verticals\Construction\Application\Queries\SearchConstructionNormativesQuery;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionEntityTypeContributor;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionPermissionCatalog;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionSettingsContributor;

/**
 * Declarative SDK manifest for the native Construction vertical (17 MCP tools + REST/Wire operations).
 */
final readonly class ConstructionModuleManifest implements VerticalModuleContract
{
    public function moduleSlug(): string
    {
        return 'construction';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/vertical-construction';
    }

    public function ownedSchemas(): array
    {
        return ['vert_construction'];
    }

    public function verticalSlug(): string
    {
        return 'construction';
    }

    public function verticalSchema(): string
    {
        return 'vert_construction';
    }

    public function requiredAppSlot(): string
    {
        return 'app:construction';
    }

    public function appManifestPath(): string
    {
        return 'modules/verticals/Construction/manifest/app-manifest.v2.json';
    }

    public function operationClasses(): array
    {
        return [
            ListSitesQuery::class,
            GetSiteBudgetQuery::class,
            ListWorkOrdersQuery::class,
            GetSmetaValidationReportQuery::class,
            GetOverbillingHeadroomQuery::class,
            SearchConstructionNormativesQuery::class,
            ReconcileExternalSubmissionQuery::class,
            ProposeSmetaRepairQuery::class,
            GetKs2ActConfirmedRevisionQuery::class,
            GetKs2Ks3SummaryQuery::class,
            GetSiteDashboardQuery::class,
            GetEstimateDetailsQuery::class,
            ValidateEstimate421PrAction::class,
            CreateWorkOrderAction::class,
            LogWorkProgressAction::class,
            ApplySmetaRepairAction::class,
            ApproveEstimateAction::class,
            GenerateKs2ActAction::class,
            SubmitKsActAction::class,
            SubmitExternalPackageAction::class,
            AcceptWorkOrderProgressAction::class,
            CreateSiteAction::class,
            DispatchKs2Edo691Action::class,
            AssignExternalContractorAction::class,
            FinalizeKs2ActAction::class,
            GenerateKs3CertificateAction::class,
            ImportEstimateAction::class,
            SubmitWorkOrderProgressAction::class,
            UpdateSiteWbsAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return null;
    }

    public function entityTypeContributors(): array
    {
        return [ConstructionEntityTypeContributor::class];
    }

    public function permissionCatalogContributors(): array
    {
        return [ConstructionPermissionCatalog::class];
    }

    public function settingsContributors(): array
    {
        return [ConstructionSettingsContributor::class];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
