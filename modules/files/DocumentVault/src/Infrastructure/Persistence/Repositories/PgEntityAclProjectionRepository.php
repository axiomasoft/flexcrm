<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\ProjectDriveProfile;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclProjectionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclSnapshot;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;

final readonly class PgEntityAclProjectionRepository implements EntityAclProjectionRepository
{
    public function __construct(
        private DatabaseManager $database,
        private VaulterDatabase $vaulter,
        private OfficeFilesTransactionContext $transaction,
        private RoleRegistry $roles,
    ) {}

    /** Executes inside the same Wire transaction as the committed receipt. */
    #[\NoDiscard]
    public function advanceProjectWriteFence(Connection $db, ScopeContext $scope, string $project, string $drive, int $nextEpoch, string $decision): int
    {
        if ($db !== $this->database->connection('pgsql') || $db !== $this->vaulter->connection()
            || $db->transactionLevel() !== 1 || $db->getConfig('username') !== 'office_files_worker'
            || $scope->scopeId === null || !$scope->verifyBinding || $scope->binding === null
            || ($scope->extensionGucs['vaulter.tenant_id'] ?? null) !== $scope->scopeId
            || !in_array($decision, ['archive', 'revoke', 'restrict'], true) || $nextEpoch < 1) {
            throw new WireError('project_fence_denied', 403, 'A verified Files worker scope is required.');
        }
        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'office_files_worker', restricted: true);
        $query = $db->table('files.v_drives')->where('tenant_id', $scope->scopeId)->where('id', $drive)
            ->where('owner_type', ProjectDriveProfile::OWNER)->where('owner_id', $project)
            ->where('profile', ProjectDriveProfile::PROFILE);
        $row = (clone $query)->lock('for update nowait')->first();
        if (!$row || $row->status === 'deleting' || !$row->root_node_id) {
            throw new WireError('project_drive_missing', 404, 'Project drive unavailable.');
        }
        if ($nextEpoch <= $row->acl_sync_epoch || ($row->status !== 'active' && $decision !== 'archive')) {
            throw new WireError('stale_project_fence', 409, 'Project drive already fenced.');
        }
        $changes = ['acl_sync_epoch' => $nextEpoch, 'version' => $row->version + 1, 'updated_at' => now()];
        if ($decision === 'archive') {
            $changes['status'] = 'archived';
        }
        if ($query->where('acl_sync_epoch', $row->acl_sync_epoch)->update($changes) !== 1) {
            throw new WireError('project_drive_conflict', 409, 'Project drive changed.', true);
        }

        return $nextEpoch;
    }

    public function apply(ScopeContext $scope, string $entityType, string $entity, EntityAclSnapshot $snapshot): void
    {
        $db = $this->database->connection('pgsql');
        if ($db !== $this->vaulter->connection() || $db->getConfig('username') !== 'office_files_worker') {
            throw new LogicException('ACL projection writes require the Files worker.');
        }
        $this->transaction->run($db, $scope, function (Connection $db) use ($scope, $entityType, $entity, $snapshot): void {
            $company = $scope->scopeId;
            $profile = $entityType === 'crm_deal' ? 'crm-entity' : 'vertical-object';
            $ownerType = $entityType === 'crm_deal' ? 'crm_deal' : 'cns_object';
            $driveQuery = $db->table('files.v_drives')->where('tenant_id', $company)->where('profile', $profile)
                ->where('owner_type', $ownerType)->where('owner_id', $entity);
            $drive = (clone $driveQuery)->orderBy('id')->lockForUpdate()->first(['id', 'root_node_id', 'status', 'acl_sync_epoch']);
            if ($drive === null || $drive->status === 'deleting' || $snapshot->epoch <= (int) $drive->acl_sync_epoch) {
                return;
            }
            $driveId = $drive->id;
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
                ['vaulter:drives:'.$driveId], false) !== true) {
                throw new ConcurrentUpdateException();
            }
            if ($drive->root_node_id === null) {
                throw new LogicException('Entity drive has no root for its ACL snapshot.');
            }

            $root = $db->table('files.v_nodes')->where('tenant_id', $company)->where('drive_id', $driveId)
                ->where('id', $drive->root_node_id)->whereNull('parent_id')->whereNull('trashed_at');
            if (!(clone $root)->orderBy('id')->lockForUpdate()->first(['id'])) {
                throw new LogicException('Entity ACL projection requires a live root in the verified drive.');
            }

            $entries = $db->table('files.crm_entity_acl_entries')->where('company_id', $company)->where('drive_id', $driveId);
            $grants = $db->table('files.v_node_grants')->where('tenant_id', $company)
                ->where('node_id', $drive->root_node_id)->where('scope', 'subtree');
            // Entity root subtree grants belong to CRM. Grants inside the drive remain local.
            $grants->delete();
            $entries->delete();

            foreach ($snapshot->entries as $entry) {
                $db->table('files.crm_entity_acl_entries')->insert($entry + [
                    'company_id' => $company, 'drive_id' => $driveId, 'entity_type' => $ownerType,
                    'entity_id' => $entity, 'acl_epoch' => $snapshot->epoch, 'updated_at' => now(),
                ]);
                $db->table('files.v_node_grants')->insert([
                    'id' => (string) Str::uuid7(), 'tenant_id' => $company, 'node_id' => $drive->root_node_id,
                    'subject_type' => $entry['subject_type'], 'subject_id' => $entry['subject_id'],
                    'role_key' => $entry['vaulter_role'], 'role_version' => $this->roles->latest($entry['vaulter_role'])->version,
                    'scope' => 'subtree', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $root->increment('access_version');
            $driveQuery->where('id', $driveId)->update(['acl_sync_epoch' => $snapshot->epoch]);
        });
    }
}
