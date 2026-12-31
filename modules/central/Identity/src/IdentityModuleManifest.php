<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity;

use FlexCrm\Modules\Identity\Application\Queries\GetCurrentActorQuery;
use FlexCrm\Modules\Identity\Application\Queries\ListPersonalTokensQuery;
use FlexCrm\Modules\Identity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `Identity` module manifest for the `central` Control Plane cell (2 MCP Read tools).
 */
final readonly class IdentityModuleManifest implements CellModuleManifest, PermissionCatalogContributor
{
    public function moduleSlug(): string
    {
        return 'identity';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-identity';
    }

    public function ownedSchemas(): array
    {
        return ['identity'];
    }

    public function operationClasses(): array
    {
        return [
            GetCurrentActorQuery::class,
            ListPersonalTokensQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return GlobalIdentityServiceProvider::class;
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
                key: 'identity.profile.view',
                domain: 'identity',
                title: 'View current actor profile',
                description: 'Read verified profile details for the authenticated actor.',
                supportedScopes: ['own'],
            ),
            new PermissionDefinition(
                key: 'identity.token.view',
                domain: 'identity',
                title: 'View personal access token metadata',
                description: 'List personal access token metadata without exposing secrets.',
                supportedScopes: ['own'],
            ),
        ];
    }

    /**
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('system_account_owner', ['identity.profile.view', 'identity.token.view']),
            new RolePresetGrant('system_company_admin', ['identity.profile.view', 'identity.token.view']),
            new RolePresetGrant('system_employee', ['identity.profile.view', 'identity.token.view']),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
