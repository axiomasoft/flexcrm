<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing;

use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction;
use FlexCrm\Modules\Billing\Application\Actions\FinalizePaymentSettlementAction;
use FlexCrm\Modules\Billing\Application\Actions\HandlePastDueRollbackAction;
use FlexCrm\Modules\Billing\Application\Actions\IssueRefundWithFreezeAction;
use FlexCrm\Modules\Billing\Application\Queries\CalculateQuoteQuery;
use FlexCrm\Modules\Billing\Application\Queries\GetAccountBalanceQuery;
use FlexCrm\Modules\Billing\Application\Queries\ListInvoicesQuery;
use FlexCrm\Modules\Billing\Infrastructure\AiFina\AiFinaFederatedManifest;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `Billing` module manifest for the Control Plane cell (`ADR-N02`, `ADR-N08`, `ADR-N17`, `ADR-N22`, `ADR-N24`).
 */
final readonly class BillingModuleManifest implements CellModuleManifest, PermissionCatalogContributor
{
    public function moduleSlug(): string
    {
        return 'billing';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-billing';
    }

    public function ownedSchemas(): array
    {
        return ['billing'];
    }

    public function operationClasses(): array
    {
        return [
            CalculateQuoteQuery::class,
            GetAccountBalanceQuery::class,
            ListInvoicesQuery::class,
            CreateAmendmentDraftAction::class,
            FinalizePaymentSettlementAction::class,
            HandlePastDueRollbackAction::class,
            IssueRefundWithFreezeAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return SaasBillingServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [
            self::class,
        ];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    /**
     * @return list<class-string>
     */
    public function federatedModules(): array
    {
        return [
            AiFinaFederatedManifest::class,
        ];
    }

    #[\NoDiscard]
    public function aiFinaSiblingManifest(): AiFinaFederatedManifest
    {
        return new AiFinaFederatedManifest();
    }

    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'billing.quote.calculate',
                domain: 'billing',
                title: 'Calculate tariff quote',
                description: 'Calculate exact kopek modular tariff quotes across plans, app slots, discounts, and VAT.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'billing.amendment.create_draft',
                domain: 'billing',
                title: 'Create subscription amendment draft',
                description: 'Lock a 15-minute pricing quote and create a draft amendment invoice with checkout URL (No Auto-Charge).',
                supportedScopes: ['account'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'billing.invoices.read',
                domain: 'billing',
                title: 'Read billing invoices',
                description: 'View account AR invoices, tax breakdowns, and payment settlement status.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'billing.portal.view',
                domain: 'billing',
                title: 'View billing account portal',
                description: 'View account billing balance, credit reserves, and dunning posture.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'billing.settlement.manage',
                domain: 'billing',
                title: 'Manage billing settlements and refunds',
                description: 'Execute internal payment settlement, mid-cycle addon dunning rollback, and pre-frozen refunds.',
                supportedScopes: ['account'],
                sensitive: true,
            ),
        ];
    }

    /**
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('system_account_owner', [
                'billing.quote.calculate',
                'billing.amendment.create_draft',
                'billing.invoices.read',
                'billing.portal.view',
                'billing.settlement.manage',
            ]),
            new RolePresetGrant('system_company_admin', [
                'billing.quote.calculate',
                'billing.invoices.read',
                'billing.portal.view',
            ]),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        return [
            'billing.quote.calculate' => [
                'risk_class' => 'low',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'billing.amendment.create_draft' => [
                'risk_class' => 'critical',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'is_system_capability' => true,
                'grantable_to_custom_roles' => true,
            ],
            'billing.invoices.read' => [
                'risk_class' => 'low',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'billing.settlement.manage' => [
                'risk_class' => 'critical',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'is_system_capability' => true,
                'grantable_to_custom_roles' => true,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function presetMetadata(): array
    {
        return [
            'system_account_owner' => [
                'target_archetype' => 'system.account_owner',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
            'system_company_admin' => [
                'target_archetype' => 'system.company_admin',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
