<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Catalog;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

/**
 * Entitlements module permission contributor (`S05` §1.3.А).
 */
final readonly class EntitlementsPermissionContributor implements PermissionCatalogContributor
{
    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'entitlements.catalog.view',
                domain: 'entitlements',
                title: 'View tariff catalog',
                description: 'Read tariff plans, app slots, and price tiers.',
                supportedScopes: ['account', 'company'],
            ),
            new PermissionDefinition(
                key: 'entitlements.subscription.read',
                domain: 'entitlements',
                title: 'Read account subscription',
                description: 'Read active subscription, seat pools, grace state, and limits.',
                supportedScopes: ['account', 'company'],
            ),
            new PermissionDefinition(
                key: 'entitlements.apps.manage',
                domain: 'entitlements',
                title: 'Manage account apps and tariff slots',
                description: 'Enable or disable modules, verticals, and tariff upgrades (System Capability).',
                supportedScopes: ['account'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'entitlements.snapshot.sync',
                domain: 'entitlements',
                title: 'Synchronize entitlement snapshot',
                description: 'Force resynchronization of signed Ed25519 EntitlementSnapshot v2.',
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
                'entitlements.catalog.view',
                'entitlements.subscription.read',
                'entitlements.apps.manage',
                'entitlements.snapshot.sync',
            ]),
            new RolePresetGrant('system_company_admin', [
                'entitlements.catalog.view',
                'entitlements.subscription.read',
            ]),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        return [
            'entitlements.catalog.view' => [
                'risk_class' => 'low',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'entitlements.subscription.read' => [
                'risk_class' => 'low',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'entitlements.apps.manage' => [
                'risk_class' => 'critical',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'is_system_capability' => true,
                'grantable_to_custom_roles' => true,
            ],
            'entitlements.snapshot.sync' => [
                'risk_class' => 'elevated',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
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
}
