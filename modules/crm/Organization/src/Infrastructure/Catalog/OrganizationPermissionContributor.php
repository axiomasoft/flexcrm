<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Catalog;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

/**
 * Organization module permission contributor (`ADR-N17`, `S05` §1.3).
 */
final readonly class OrganizationPermissionContributor implements PermissionCatalogContributor
{
    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'org.account.manage_ownership',
                domain: 'org',
                title: 'Manage account ownership',
                description: 'Transfer account ownership and manage root account-level entitlement bindings (System Capability).',
                supportedScopes: ['account'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'org.seats.read',
                domain: 'org',
                title: 'Read organization seat assignments',
                description: 'List live per-user AppSeat assignments, seat ordinals, pin flags, and pool epochs.',
                supportedScopes: ['account', 'company'],
            ),
            new PermissionDefinition(
                key: 'org.seats.manage',
                domain: 'org',
                title: 'Manage organization seats',
                description: 'Acquire and release seat allocations for organization members (System Capability).',
                supportedScopes: ['account', 'company'],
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
                'org.account.manage_ownership',
                'org.seats.manage',
                'org.seats.read',
            ]),
            new RolePresetGrant('system_company_admin', [
                'org.seats.manage',
                'org.seats.read',
            ]),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        return [
            'org.account.manage_ownership' => [
                'risk_class' => 'critical',
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'is_system_capability' => true,
                'grantable_to_custom_roles' => true,
            ],
            'org.seats.read' => ['risk_class' => 'low'],
            'org.seats.manage' => [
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
}
