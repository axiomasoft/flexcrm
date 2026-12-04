<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Security;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;

final readonly class VerticalHostPermissionCatalog implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'entitlements.apps.manage',
                domain: 'entitlements',
                title: 'Manage installed applications and verticals',
                description: 'Install, upgrade, disable, and start offboarding exports for account applications.',
                supportedScopes: ['account', 'company'],
                requiredAppSlot: 'plan:base',
                sensitive: true,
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

    public function rolePresetGrants(): array
    {
        return [];
    }
}
