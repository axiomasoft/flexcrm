<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\AiFina;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\FederatedModuleContract;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Reference Seam Blueprint (`Deferred Post-iFina Seam Fixture`) for 1st-Party Sibling Federation (`iFina`, slug `aifina`).
 * NOTE (`DECISIONS.md` ADR-N24 / CF-22): `iFina` itself is developed separately and is NOT built in Phase 00..11.
 * In Phase 09 (`E9.4`) and Phase 10 (`E10.1`), this fixture serves as the contract mock verifying that
 * `VerticalHost`, `AppPlacements` (`FederatedShellMfe`), `Access` (`app:accounting` seat gate), and `McpHub`
 * (`FederatedMcpNamespaceMount`) are 100% ready to mount `iFina` later without any FlexCRM core changes.
 */
final readonly class AiFinaFederatedManifest implements FederatedModuleContract
{
    public function appSlug(): string
    {
        return 'aifina';
    }

    public function displayName(): string
    {
        return 'iFina Бухгалтерия и Учёт';
    }

    public function trustTier(): string
    {
        return 'first_party_sibling';
    }

    public function tariffSlot(): string
    {
        return 'app:accounting';
    }

    public function requiresPersonalAppSeat(): bool
    {
        return true;
    }

    public function permissions(): ?PermissionCatalogContributor
    {
        return null; // Contributed via AccountingPermissionsContributor (`aifina.ledger.view`, `aifina.voucher.post`, etc.)
    }

    public function settings(): ?ModuleSettingsContributor
    {
        return null;
    }

    public function federatedEntities(): array
    {
        return [
            new EntityTypeDescriptor(
                type: new EntityTypeKey('aifina.invoice'),
                authorityCell: 'crm', // Federated proxy adapter in crm/Commerce or central/Billing
                authorityWirePrefix: '/internal/v1/aifina/entities',
                tariffSlot: 'app:accounting',
                requiresPersonalAppSeat: true,
                discussion: new DiscussionProfile(enabled: true, historyVisibility: 'full_on_grant'),
                drive: new DriveProfile(enabled: true, profileCode: 'statutory_accounting', supportsStatutoryLegalHold: true),
                erasurePolicy: 'statutory_402fz_hold_5y',
            ),
            new EntityTypeDescriptor(
                type: new EntityTypeKey('aifina.act_reconciliation'),
                authorityCell: 'crm',
                authorityWirePrefix: '/internal/v1/aifina/entities',
                tariffSlot: 'app:accounting',
                requiresPersonalAppSeat: true,
                erasurePolicy: 'statutory_402fz_hold_5y',
            ),
        ];
    }

    public function placements(): array
    {
        return [
            new AppPlacementDescriptor(
                placementId: 'aifina.nav.accounting_workspace',
                slot: PlacementSlot::GlobalNavigation,
                surfaceMode: PlacementSurfaceMode::FederatedShellMfe,
                title: 'Бухгалтерия (iFina)',
                requiredTariffSlot: 'app:accounting',
                requiresAppSeat: true,
                requiredPermission: 'aifina.ledger.view',
                frameLaunchEndpoint: '/api/v1/aifina/sso/launch-workspace',
            ),
            new AppPlacementDescriptor(
                placementId: 'aifina.card.counterparty_balance_sidebar',
                slot: PlacementSlot::EntityCardSidebar,
                surfaceMode: PlacementSurfaceMode::DeclarativeSdui,
                title: 'Сальдо расчётов (сч. 60/62)',
                requiredTariffSlot: 'app:accounting',
                requiresAppSeat: true,
                requiredPermission: 'aifina.ledger.view',
                targetEntityTypes: ['sales.company'],
                dataOperationId: 'aifina.settlements.get_summary',
            ),
        ];
    }

    public function pinnedMcpTools(): array
    {
        return [
            'aifina_get_counterparty_balance' => 'jcs-sha256-v1:8f3c4e29a1b07d62c5f94180e2d31a7b6c5409f1e2a3b4c5d6e7f8091a2b3c4d',
            'aifina_list_journal_entries' => 'jcs-sha256-v1:4a1b2c3d4e5f60718293a4b5c6d7e8f90123456789abcdef0123456789abcdef',
            'aifina_create_payment_draft' => 'jcs-sha256-v1:9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3b2c1d0e9f8a7b6c5d4e3f2a1b0c9d8e',
        ];
    }
}
