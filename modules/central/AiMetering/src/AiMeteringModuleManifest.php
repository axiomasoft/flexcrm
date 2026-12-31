<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering;

use FlexCrm\Modules\AiMetering\Application\Actions\GrantCreditPackAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReleaseAiReservationAction;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveAiCreditsAction;
use FlexCrm\Modules\AiMetering\Application\Actions\SettleAiUsageAction;
use FlexCrm\Modules\AiMetering\Application\Queries\GetAiCreditBalanceQuery;
use FlexCrm\Modules\AiMetering\Application\Queries\ListRateCardsQuery;
use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `AiMetering` module manifest for the Control Plane cell (`ADR-N02`, `ADR-N08`, `ADR-N17`, `ADR-N33`).
 */
final readonly class AiMeteringModuleManifest implements CellModuleManifest, PermissionCatalogContributor
{
    public function moduleSlug(): string
    {
        return 'ai-metering';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-ai-metering';
    }

    public function ownedSchemas(): array
    {
        return ['ai_metering'];
    }

    public function operationClasses(): array
    {
        return [
            GrantCreditPackAction::class,
            ReserveAiCreditsAction::class,
            SettleAiUsageAction::class,
            ReleaseAiReservationAction::class,
            GetAiCreditBalanceQuery::class,
            ListRateCardsQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return AiMeteringServiceProvider::class;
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
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'ai_metering.usage.read',
                domain: 'ai_metering',
                title: 'Read AI credit balance and rate cards',
                description: 'View account ControLLM AI credit balance, reservations, and model rate cards.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'ai_metering.credits.grant',
                domain: 'ai_metering',
                title: 'Grant AI credit packs',
                description: 'Credit purchased AI credit packs to an account ControLLM quota pool upon settlement.',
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
                'ai_metering.usage.read',
                'ai_metering.credits.grant',
            ]),
            new RolePresetGrant('system_company_admin', [
                'ai_metering.usage.read',
            ]),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        return [
            'ai_metering.usage.read' => [
                'risk_class' => 'low',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'ai_metering.credits.grant' => [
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
