<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\AccountRoleReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\ConstructionObjectReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\CrmDealReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Vaulter\AzGuard\AzGuardPermissionDriver;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionGuard;

final class FilesAclBindings
{
    public static function register(Application $app): void
    {
        $config = $app->make('config');
        $config->set('vaulter-drive.access.permission_driver', 'azguard_enumerating');
        $config->set('vaulter-drive.access.permission_drivers.azguard_enumerating', EnumeratingAzGuardPermissionDriver::class);
        $config->set('vaulter-azguard.guard', FlexCrmDrivePermissionGuard::class);
        $config->set('vaulter.routes.middleware.authenticated', [
            ...$config->get('vaulter.routes.middleware.authenticated', []),
            ScopeVaulterDeletion::class,
        ]);
        $config->set('vaulter-drive.profiles', [
            'default' => PersonalDriveProfile::class,
            'providers' => [
                CompanyDriveProfile::class, DepartmentDriveProfile::class,
                CrmEntityDriveProfile::class, VerticalObjectDriveProfile::class,
            ],
        ]);

        $app->bind(ResolvesOwnerTenant::class, FlexCrmVaulterTenantResolver::class);
        $app->scoped(EnumeratingAzGuardPermissionDriver::class, static fn (Application $app) => new EnumeratingAzGuardPermissionDriver(
            $app->make(AzGuardPermissionDriver::class),
            $app->make(RequireProjectedSubjects::class),
            $app->make(FlexCrmDrivePermissionGuard::class),
            $app->make(SubjectDirectory::class),
            $app->make(FlexCrmVaulterTenantResolver::class),
        ));
        $app->bind(PermissionDriver::class, EnumeratingAzGuardPermissionDriver::class);
        $app->bind(NodeDeletionGuard::class, FlexCrmNodeDeletionGuard::class);
    }

    public static function morphs(): void
    {
        Relation::enforceMorphMap([
            'org_user' => OrgUserReference::class,
            'acc_role' => AccountRoleReference::class,
            'org_company' => OrgCompanyReference::class,
            'org_department' => OrgDepartmentReference::class,
            'crm_deal' => CrmDealReference::class,
            'cns_object' => ConstructionObjectReference::class,
        ]);
    }
}
