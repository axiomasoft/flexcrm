<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ProjectDriveProfile;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Content\ScanPolicyResolver;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Operations\DriveContext;

final readonly class PgDriveRepository implements DriveRepository
{
    public function __construct(
        private DatabaseManager $database,
        private TenantSqlGuard $guard,
        private ResolvesOwnerTenant $tenants,
        private RoleRegistry $roles,
        private VaulterDatabase $vaulter,
        private ScanPolicyResolver $scanPolicies,
    ) {}

    private function connection(string $accountId, string $companyId): Connection
    {
        $db = $this->database->connection('pgsql');
        $scope = $this->guard->context($db);
        if (!$scope->verifyBinding || $scope->binding === null || $scope->accountId !== $accountId
            || $scope->scopeId !== $companyId || $scope->visibleScopeIds !== [$companyId]
            || $scope->actorId === null || $scope->activeRoleId === null
            || ($scope->extensionGucs['vaulter.tenant_id'] ?? null) !== $companyId) {
            throw self::denied();
        }

        return $db;
    }

    public function findById(string $accountId, string $companyId, string $driveId): ?array
    {
        $drive = $this->connection($accountId, $companyId)->table('files.v_drives')->where('tenant_id', $companyId)
            ->where('id', $driveId)->first();

        return $drive === null ? null : ['drive_id' => $drive->id] + (array) $drive;
    }

    public function findByEntity(string $accountId, string $companyId, string $entityType, string $entityId): ?array
    {
        $drive = $this->connection($accountId, $companyId)->table('files.v_drives')->where('tenant_id', $companyId)
            ->where('owner_type', self::ownerType($entityType))->where('owner_id', $entityId)->limit(2)->get();
        $drive = $drive->isEmpty() ? null : $drive->sole();

        return $drive === null ? null : ['drive_id' => $drive->id] + (array) $drive;
    }

    private static function ownerType(string $entityType): string
    {
        return match ($entityType) {
            'org.user', 'org_user' => 'org_user',
            'org.company', 'org_company' => 'org_company',
            'org.department', 'org_department' => 'org_department',
            'sales.deal', 'crm.deal', 'crm_deal' => 'crm_deal',
            'construction.object', 'vertical_object', 'cns_object' => 'cns_object',
            ProjectDriveProfile::OWNER => ProjectDriveProfile::OWNER,
            default => throw self::denied(),
        };
    }

    public function ensureEntityDrive(
        string $accountId, string $companyId, string $profileCode, string $entityType, string $entityId,
        string $deterministicDriveId, string $rootFolderId, array $seedFolders = [], array $principalUrns = [], int $aclSeq = 1,
    ): array {
        $db = $this->connection($accountId, $companyId);
        $actor = $this->guard->context($db)->actorId;
        $ownerType = self::ownerType($entityType);
        $profile = match ([$profileCode, $ownerType]) {
            ['entity_drive', ProjectDriveProfile::OWNER], ['entity_drive', 'crm_deal'] => ProjectDriveProfile::PROFILE,
            ['entity_drive', 'cns_object'] => 'vertical-object',
            ['company_drive', 'org_company'] => 'company',
            ['company_drive', 'org_department'] => 'department',
            ['personal_drive', 'org_user'] => 'personal',
            default => throw self::denied(),
        };
        $model = match ($ownerType) {
            'org_department' => OrgDepartmentReference::class,
            'org_user' => OrgUserReference::class,
            default => OrgCompanyReference::class,
        };
        $owner = $model::on('pgsql')->useWritePdo()->where('company_id', $companyId)
            ->whereKey($model === OrgCompanyReference::class ? $companyId : $entityId)->first();
        if ($owner === null || $this->tenants->tenantOf($owner) !== $companyId
            || ($ownerType === 'org_company' && $entityId !== $companyId)
            || ($ownerType === 'org_user' && $entityId !== $actor)) {
            throw self::denied();
        }
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ["files:ensure:$companyId:$ownerType:$entityId"], false) !== true) {
            throw new WireError('drive_busy', 409, 'Drive provisioning is in progress.', true);
        }
        $drives = $db->table('files.v_drives')->where('tenant_id', $companyId)->where('owner_type', $ownerType)
            ->where('owner_id', $entityId);
        $rows = (clone $drives)->limit(2)->lock('for update nowait')->get();
        if ($rows->count() > 1) {
            throw self::denied();
        }
        if ($rows->isEmpty()) {
            if (in_array($ownerType, ['crm_deal', 'cns_object'], true)) {
                // These surfaces require their existing, separately maintained ACL projection.
                throw self::denied();
            }
            $db->table('files.v_drives')->insert([
                'id' => $deterministicDriveId, 'tenant_id' => $companyId, 'owner_type' => $ownerType,
                'owner_id' => $entityId, 'profile' => $profile, 'name' => 'Файлы', 'disk' => 'vaulter_s3',
                'root_node_id' => $rootFolderId, 'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $base = ['tenant_id' => $companyId, 'drive_id' => $deterministicDriveId, 'profile' => $profile,
                'kind' => 'folder', 'created_at' => now(), 'updated_at' => now()];
            $db->table('files.v_nodes')->insert($base + ['id' => $rootFolderId, 'name' => 'Файлы', 'name_key' => 'файлы']);
            foreach ($seedFolders as $name) {
                $key = mb_strtolower($name);
                $db->table('files.v_nodes')->insert($base + [
                    'id' => EnsureEntityDriveAction::uuidV5($rootFolderId, $key), 'parent_id' => $rootFolderId,
                    'name' => $name, 'name_key' => $key,
                ]);
            }
            $db->table('files.v_node_grants')->insert([
                'id' => UuidV7::generate(), 'tenant_id' => $companyId, 'node_id' => $rootFolderId,
                'subject_type' => 'org_user', 'subject_id' => $actor, 'role_key' => 'writer',
                'role_version' => $this->roles->latest('writer')->version, 'scope' => 'subtree',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $drive = $drives->where('profile', $profile)->where('status', 'active')->first();
        if ($drive === null || $drive->root_node_id === null || $drive->id === $drive->root_node_id
            || !$db->table('files.v_nodes')->where('tenant_id', $companyId)->where('drive_id', $drive->id)
                ->where('id', $drive->root_node_id)->where('profile', $profile)->where('kind', 'folder')
                ->whereNull('parent_id')->whereNull('trashed_at')->lock('for share nowait')->first()
            || !$db->table('files.v_node_grants')->where('tenant_id', $companyId)->where('node_id', $drive->root_node_id)
                ->where('scope', 'subtree')->where('subject_type', 'org_user')->where('subject_id', $actor)
                ->whereIn('role_key', ['writer', 'organizer', 'owner'])->lock('for share nowait')->first()) {
            throw self::denied();
        }
        if ($ownerType === ProjectDriveProfile::OWNER) {
            $project = ProjectDriveProfile::on('pgsql')->where('tenant_id', $companyId)
                ->where('id', $drive->id)->whereKey($entityId)->first();
            if (!$project || $this->tenants->tenantOf($project) !== $companyId) {
                throw self::denied();
            }
        }

        if ($rows->isEmpty()) {
            if ($this->vaulter->connection() !== $db || $db->transactionLevel() < 1) {
                throw self::denied();
            }
            $storage = Drive::on('pgsql')->useWritePdo()->where('tenant_id', $companyId)->findOrFail($drive->id);
            $this->vaulter->write(function () use ($storage): void {
                $this->scanPolicies->initialize($storage, DriveContext::system($storage, 'drive provisioning'));
            });
        }

        return ['drive_id' => $drive->id, 'root_node_id' => $drive->root_node_id];
    }

    public function markFrozenOnOffboard(string $accountId, string $companyId, string $userId): void
    {
        $this->archiveEntityDrive($accountId, $companyId, 'org.user', $userId);
    }

    public function archiveEntityDrive(string $accountId, string $companyId, string $entityType, string $entityId): void
    {
        if ($entityType === ProjectDriveProfile::OWNER) {
            throw self::denied();
        }
        $this->connection($accountId, $companyId)->table('files.v_drives')->where('tenant_id', $companyId)
            ->where('owner_type', self::ownerType($entityType))->where('owner_id', $entityId)
            ->where('status', 'active')->update(['status' => 'archived']);
    }

    public function transferEntityCompany(string $accountId, string $fromCompanyId, string $toCompanyId, string $entityType, string $entityId): void
    {
        // A single-company frame cannot authorize transfer into a different company.
        throw self::denied();
    }

    private static function denied(): WireError
    {
        return new WireError('drive_scope_denied', 403, 'A verified drive owner and root grant are required.');
    }
}
