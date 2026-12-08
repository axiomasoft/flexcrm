<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Security;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

final readonly class VerticalHostPermissionCatalog implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'vertical_host.placement.read',
                domain: 'vertical_host',
                title: 'Read UI placements',
                description: 'Resolve visible UI placements across native modules, verticals, and federated sibling apps.',
                supportedScopes: ['account', 'company', 'own'],
            ),
            new PermissionDefinition(
                key: 'vertical_host.apps.view',
                domain: 'vertical_host',
                title: 'View installed applications',
                description: 'View installed vertical and federated application states.',
                supportedScopes: ['account', 'company'],
                requiredAppSlot: 'plan:base',
                sensitive: false,
            ),
            new PermissionDefinition(
                key: 'vertical_host.placements.view',
                domain: 'vertical_host',
                title: 'Resolve UI placements',
                description: 'Resolve authorized AppPlacements across entity cards and navigation slots.',
                supportedScopes: ['account', 'company', 'department', 'resource'],
                requiredAppSlot: 'plan:base',
                sensitive: false,
            ),
        ];
    }

    public function permissionMetadata(): array
    {
        return ['vertical_host.placement.read' => ['risk_class' => 'low']];
    }

    public function rolePresetGrants(): array
    {
        return array_map(
            static fn (string $role): RolePresetGrant => new RolePresetGrant($role, ['vertical_host.placement.read']),
            ['system_account_owner', 'system_company_admin', 'system_department_head', 'system_employee', 'system_external_collaborator'],
        );
    }

    public function presetMetadata(): array
    {
        return ['system_employee' => ['grants' => ['vertical_host.placement.read' => ['data_scope' => 'own']]]];
    }
}
