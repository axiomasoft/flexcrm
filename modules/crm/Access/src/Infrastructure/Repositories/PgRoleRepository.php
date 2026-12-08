<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class PgRoleRepository implements RoleRepository
{
    public function listRoles(object $db, string $companyId): array
    {
        assert($db instanceof ConnectionInterface);

        return $this->roleQuery($db, $companyId)
            ->whereNull('deleted_at')
            ->orderByDesc('is_system')
            ->orderBy('code')
            ->get()
            ->all();
    }

    public function findRole(
        object $db,
        string $companyId,
        string $roleId,
        bool $lock,
        bool $write = false,
        bool $includeArchived = false,
    ): object {
        assert($db instanceof ConnectionInterface);
        $query = $this->roleQuery($db, $companyId)->where('id', $roleId);
        if (!$includeArchived) {
            $query->whereNull('deleted_at')->where('is_archived', false);
        }
        $role = $query->first() ?? throw AccessControlProblems::fromCode('resource_not_found', 404);

        return $lock && !$role->is_system
            ? ($query->lock($write ? 'FOR UPDATE NOWAIT' : 'FOR SHARE NOWAIT')->first()
                ?? throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true))
            : $role;
    }

    public function matrix(object $db, string $roleId): array
    {
        assert($db instanceof ConnectionInterface);
        $grants = [];
        foreach ($db->table('access.acc_role_permissions')->where('role_id', $roleId)->orderBy('permission_key')->get() as $row) {
            $grants[$row->permission_key] = [
                'permission_key' => $row->permission_key,
                'effect' => $row->effect,
                'module_key' => $row->module_key,
                'entity_key' => $row->entity_key,
                'action' => $row->action,
                'data_scope' => $row->data_scope,
            ];
            foreach (['stage_scope', 'condition', 'field_policy'] as $column) {
                $grants[$row->permission_key][$column] = json_decode($row->{$column.'_json'} ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $grants;
    }

    public function fetchCurrentEntitlementPolicy(object $db, string $accountId, int $policyEpoch, bool $lock): object
    {
        assert($db instanceof ConnectionInterface);
        $query = $db->table('org.org_entitlement_cache')
            ->where('id', 1)
            ->where('account_id', $accountId)
            ->where('policy_epoch', $policyEpoch)
            ->whereRaw('expires_at > pg_catalog.clock_timestamp()');
        if ($lock) {
            $query->lock('FOR SHARE NOWAIT');
        }

        return $query->first(['policy_epoch', 'payload_jcs', 'ed25519_sig', 'key_id'])
            ?? throw AccessControlProblems::fromCode('entitlement_snapshot_stale', 503, retryable: true);
    }

    public function insertClonedRole(
        object $db,
        string $id,
        string $companyId,
        string $code,
        string $name,
        string $scopeCeiling,
        string $sourceRoleId,
        int $hierarchyRank,
    ): void {
        assert($db instanceof ConnectionInterface);
        $db->table('access.acc_roles')->insert([
            'id' => $id,
            'company_id' => $companyId,
            'code' => $code,
            'name' => $name,
            'scope_ceiling' => $scopeCeiling,
            'cloned_from_role_id' => $sourceRoleId,
            'hierarchy_rank' => $hierarchyRank,
        ]);
    }

    public function archiveRole(object $db, string $roleId): void
    {
        assert($db instanceof ConnectionInterface);
        $db->table('access.acc_roles')->where('id', $roleId)->update(['is_archived' => true]);
    }

    public function replacePermissions(
        object $db,
        string $roleId,
        string $companyId,
        string $scopeCeiling,
        array $matrix,
        bool $deleteExisting,
    ): void {
        assert($db instanceof ConnectionInterface);
        if ($deleteExisting) {
            $db->table('access.acc_role_permissions')->where('role_id', $roleId)->delete();
            $db->table('access.acc_roles')->where('id', $roleId)->update(['scope_ceiling' => $scopeCeiling]);
        }
        foreach (array_chunk($matrix, 100, preserve_keys: true) as $chunk) {
            $rows = [];
            foreach ($chunk as $permission => $grant) {
                $parts = explode('.', $permission);
                $module = array_shift($parts);
                $action = array_pop($parts);
                $rows[] = [
                    'role_id' => $roleId,
                    'company_id' => $companyId,
                    'permission_key' => $permission,
                    'module_key' => $grant['module_key'] ?? $module,
                    'entity_key' => $grant['entity_key'] ?? implode('.', $parts),
                    'action' => $grant['action'] ?? $action,
                    'data_scope' => $grant['data_scope'],
                    'effect' => $grant['effect'],
                    'stage_scope_json' => json_encode((object) $grant['stage_scope'], JSON_THROW_ON_ERROR),
                    'condition_json' => json_encode((object) $grant['condition'], JSON_THROW_ON_ERROR),
                    'field_policy_json' => json_encode((object) $grant['field_policy'], JSON_THROW_ON_ERROR),
                ];
            }
            $db->table('access.acc_role_permissions')->insert($rows);
        }
    }

    public function bumpRoleHoldersAndActorEpoch(
        object $db,
        string $companyId,
        string $roleId,
        string $actorPrincipalType,
        string $actorPrincipalId,
        bool $bumpHolders,
    ): array {
        assert($db instanceof ConnectionInterface);
        if ($bumpHolders) {
            $db->statement(<<<'SQL'
                UPDATE access.acc_epoch_fence f SET access_epoch = f.access_epoch + 1, updated_at = pg_catalog.clock_timestamp()
                WHERE f.company_id = ? AND EXISTS (
                    SELECT 1 FROM access.acc_user_role_assignments a WHERE a.company_id = f.company_id AND a.role_id = ?
                        AND a.principal_type = f.principal_type AND a.principal_id = f.principal_id AND a.revoked_at IS NULL
                )
                SQL, [$companyId, $roleId]);
        }
        $now = $db->raw('pg_catalog.clock_timestamp()');
        $fence = $db->table('access.acc_epoch_fence')
            ->where('company_id', $companyId)
            ->where('principal_type', $actorPrincipalType)
            ->where('principal_id', $actorPrincipalId);
        $fence->increment('access_epoch', 1, ['updated_at' => $now]);

        return [
            'access_epoch' => (int) $fence->value('access_epoch'),
            'role_revision' => (int) $db->table('access.acc_roles')->where('id', $roleId)->value('role_revision'),
        ];
    }

    private function roleQuery(ConnectionInterface $db, string $companyId): Builder
    {
        return $db->table('access.acc_roles')
            ->where('azguard_panel', 'crm')
            ->where(static fn (Builder $q) => $q->where('company_id', $companyId)->orWhereNull('company_id'));
    }
}
