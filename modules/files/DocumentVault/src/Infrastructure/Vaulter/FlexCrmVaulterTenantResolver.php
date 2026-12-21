<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;

final readonly class FlexCrmVaulterTenantResolver implements HostTenantResolver, ResolvesOwnerTenant
{
    public function __construct(private TenantSqlGuard $guard, private DatabaseManager $database) {}

    public function current(): string
    {
        $scope = $this->guard->activeContextOrNull(AclReadConnection::active($this->database));
        if ($scope === null || !$scope->verifyBinding || $scope->binding === null || $scope->scopeMode->isSystem()
            || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company' || !is_string($scope->scopeId) || ($scope->extensionGucs['vaulter.tenant_id'] ?? null) !== $scope->scopeId
            || $scope->visibleScopeIds !== [$scope->scopeId]) {
            throw new ScopeUnavailableException('Vaulter requires a binding-verified Files company frame.');
        }

        return $scope->scopeId;
    }

    public function tenantOf(Model $owner): ?string
    {
        $company = $this->current();
        if ($owner instanceof ProjectDriveProfile) {
            if (!$owner->exists || $owner->getConnectionName() !== 'pgsql'
                || $owner->getAttribute('tenant_id') !== $company || $owner->getRawOriginal('tenant_id') !== $company
                || $owner->isDirty() || !is_string($owner->getKey()) || !is_string($owner->getAttribute('id'))
                || AclReadConnection::active($this->database) !== $this->database->connection('pgsql')) {
                return null;
            }

            return ProjectDriveProfile::on('pgsql')->useWritePdo()->where('tenant_id', $company)
                ->whereKey($owner->getKey())->where('id', $owner->getAttribute('id'))->exists() ? $company : null;
        }
        if (!$owner->exists || $owner->getConnectionName() !== 'pgsql'
            || !in_array($owner::class, [OrgCompanyReference::class, OrgDepartmentReference::class, OrgUserReference::class], true)
            || $owner->getRawOriginal('company_id') !== $company || $owner->getAttribute('company_id') !== $company
            || !is_string($owner->getKey()) || $owner->getKey() !== $owner->getRawOriginal('id')) {
            return null;
        }

        return $this->owns($owner::class, $owner->getKey(), $company) ? $company : null;
    }

    public function admitsDrive(string $profile, string $ownerType, string $ownerId, string $actor): bool
    {
        $company = $this->current();
        if ($profile === 'company' && $ownerType === 'org_company') {
            if (!$this->owns(OrgCompanyReference::class, $company, $company)) {
                return false;
            }
            if ($ownerId === $company) {
                return true;
            }
            $db = AclReadConnection::active($this->database);
            if ($db !== $this->database->connection('pgsql')) {
                return false;
            }

            return $db->table('files.v_drives')
                ->where('tenant_id', $company)
                ->where('id', $ownerId)
                ->where('owner_type', 'org_company')
                ->where('owner_id', $ownerId)
                ->where('profile', 'company')
                ->exists();
        }
        $model = match ([$profile, $ownerType]) {
            ['department', 'org_department'] => OrgDepartmentReference::class,
            ['personal', 'org_user'] => $ownerId === $actor ? OrgUserReference::class : null,
            default => null,
        };

        return $model !== null && $this->owns($model, $ownerId, $company);
    }

    /** @param class-string<Model> $model */
    private function owns(string $model, string $id, string $company): bool
    {
        $db = AclReadConnection::active($this->database);
        if ($db !== $this->database->connection('pgsql')) {
            return false;
        }
        $query = $model::on('pgsql')->useWritePdo()->whereKey($id)->where('company_id', $company);
        if ($model === OrgUserReference::class) {
            $query->where('is_active', true);
        }

        return $query->exists();
    }
}
