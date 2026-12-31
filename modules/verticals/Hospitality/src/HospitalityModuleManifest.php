<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality;

use FlexCrm\Sdk\VerticalModuleContract;
use FlexCrm\Verticals\Hospitality\Application\Actions\AssignRoomAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CancelBookingAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckInAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckoutFolioAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CreateBookingAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\ModifyBookingAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\PostFolioChargeAction;
use FlexCrm\Verticals\Hospitality\Application\Queries\CalculateStayQuoteQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetChessboardGridQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetFolioStatementQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetReservationQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\ListReservationsQuery;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityEntityTypeContributor;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityPermissionCatalog;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalitySettingsContributor;

/**
 * Declarative SDK manifest for the native Hospitality PMS vertical (10 MCP tools + REST operations).
 */
final readonly class HospitalityModuleManifest implements VerticalModuleContract
{
    public function moduleSlug(): string
    {
        return 'hospitality';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/vertical-hospitality';
    }

    public function ownedSchemas(): array
    {
        return ['vert_hospitality'];
    }

    public function verticalSlug(): string
    {
        return 'hospitality';
    }

    public function verticalSchema(): string
    {
        return 'vert_hospitality';
    }

    public function requiredAppSlot(): string
    {
        return 'app:hospitality';
    }

    public function appManifestPath(): string
    {
        return 'modules/verticals/Hospitality/manifest/app-manifest.v2.json';
    }

    public function operationClasses(): array
    {
        return [
            CheckAvailabilityQuery::class,
            GetChessboardGridQuery::class,
            ListReservationsQuery::class,
            GetReservationQuery::class,
            CalculateStayQuoteQuery::class,
            GetFolioStatementQuery::class,
            CreateBookingAction::class,
            ModifyBookingAction::class,
            CheckInAction::class,
            CheckoutFolioAction::class,
            CancelBookingAction::class,
            PostFolioChargeAction::class,
            AssignRoomAction::class,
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
        return [HospitalityEntityTypeContributor::class];
    }

    public function permissionCatalogContributors(): array
    {
        return [HospitalityPermissionCatalog::class];
    }

    public function settingsContributors(): array
    {
        return [HospitalitySettingsContributor::class];
    }

    public function placements(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
