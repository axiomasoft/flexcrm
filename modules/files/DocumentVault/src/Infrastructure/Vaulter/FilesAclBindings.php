<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgDriveRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\AccountRoleReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\ConstructionObjectReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\CrmDealReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Enums\Access\Effect;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Vaulter\AzGuard\AzGuardPermissionDriver;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionGuard;

final readonly class FilesAclBindings implements PermissionDriver
{
    public function __construct(private EnumeratingAzGuardPermissionDriver $base, private Application $app) {}

    /** A project decision can only remove a veto. Vaulter must still resolve the node grants. */
    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        if ($scope->driveOwner->type !== ProjectDriveProfile::OWNER) {
            return $this->base->override($actor, $scope);
        }

        return $this->app->make(ReadProjectWriteScopeClient::class)->admits($actor, $scope) ? null : Effect::Deny;
    }

    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $scope->driveOwner->type === ProjectDriveProfile::OWNER
            ? $this->app->make(ReadProjectWriteScopeClient::class)->admits($actor, $scope)
            : $this->base->canCreateIn($actor, $scope);
    }

    public function subjectsFor(Authorizable $actor): array
    {
        $id = $this->app->make(ReadProjectWriteScopeClient::class)->admittedActor($actor);

        return $id === null ? $this->base->subjectsFor($actor) : [Subject::make('org_user', $id)];
    }

    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        return $scope->driveOwner->type === ProjectDriveProfile::OWNER ? null : $this->base->resolve($subject, $actor, $scope);
    }

    /** Enable the write-capable driver only in a host with signed Projects admission. */
    public static function registerProjectAdmission(Application $app): void
    {
        $app->scoped(ReadProjectWriteScopeClient::class);
        $app->bind(CrmEntityDriveProfile::class, static fn () => new CrmEntityDriveProfile('crm_bound'));
    }

    public static function register(Application $app): void
    {
        $config = $app->make('config');
        $config->set('vaulter-drive.access.permission_driver', 'azguard_enumerating');
        $config->set('vaulter-drive.access.permission_drivers.azguard_enumerating', EnumeratingAzGuardPermissionDriver::class);
        $config->set('vaulter-drive.access.permission_drivers.crm_bound', self::class);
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

        $app->bind(DriveRepository::class, PgDriveRepository::class);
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
            ProjectDriveProfile::OWNER => ProjectDriveProfile::class,
            'crm_deal' => CrmDealReference::class,
            'cns_object' => ConstructionObjectReference::class,
        ]);
    }
}
