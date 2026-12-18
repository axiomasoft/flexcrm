<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use PDO;
use RuntimeException;

/**
 * Seeds the 5 canonical neutral system roles, their permissions from `architecture/manifests/access-catalog.json`,
 * the owner's active admin role assignment, department membership, and initial access epochs inside the tenant DB.
 */
final class TenantAccessInitialSeeder
{
    private const array DEPARTMENT_PRESETS = [
        'company_owner' => 'system.account_owner',
        'company_admin' => 'system.company_admin',
        'department_head' => 'system.department_head',
    ];

    private const array DEPARTMENT_KEYS = [
        'org.department.view', 'org.member.view', 'org.department.create', 'org.department.edit', 'org.department.delete',
        'org.member.invite', 'org.member.edit',
    ];

    private const array OWNER_POLICY_KEYS = [
        'tasks.project.manage' => 'Tasks', 'projects.member.manage' => 'Projects',
        'files.objects.read' => 'DocumentVault', 'files.objects.write' => 'DocumentVault',
    ];

    private const array SCOPE_RANKS = [
        'none' => 0,
        'own' => 10,
        'assigned_object' => 15,
        'coassignee' => 20,
        'department' => 30,
        'department_tree' => 40,
        'company' => 50,
        'holding_subtree' => 60,
        'holding_all' => 70,
    ];

    /** @var array<string, array{archetype: string, name: string, scope_ceiling: string, hierarchy_rank: int}> */
    private const array SYSTEM_ROLES = [
        'company_owner' => [
            'archetype' => 'system_account_owner',
            'name' => 'Владелец аккаунта',
            'scope_ceiling' => 'holding_all',
            'hierarchy_rank' => 10,
        ],
        'company_admin' => [
            'archetype' => 'system_company_admin',
            'name' => 'Администратор компании',
            'scope_ceiling' => 'company',
            'hierarchy_rank' => 20,
        ],
        'department_head' => [
            'archetype' => 'system_department_head',
            'name' => 'Руководитель отдела',
            'scope_ceiling' => 'department_tree',
            'hierarchy_rank' => 50,
        ],
        'employee' => [
            'archetype' => 'system_employee',
            'name' => 'Сотрудник',
            'scope_ceiling' => 'own',
            'hierarchy_rank' => 100,
        ],
        'external_collaborator' => [
            'archetype' => 'system_external_collaborator',
            'name' => 'Внешний участник',
            'scope_ceiling' => 'own',
            'hierarchy_rank' => 200,
        ],
    ];

    /** @var list<string> */
    private const array BASELINE_UI_PERMISSIONS = [
        'identity.me',
        'org.companies.read',
        'org.companies.manage',
        'org.departments.read',
        'org.departments.manage',
        'org.users.read',
        'org.users.manage',
        'org.settings.read',
        'org.settings.manage',
        'access.roles.view',
        'access.roles.manage',
        'access.assignments.view',
        'access.assignments.manage',
        'access.session.switch_role',
        'crm.deals.read',
        'crm.contacts.read',
        'tasks.task.view',
        'messenger.chats.read',
        'feed.posts.read',
        'files.objects.read',
        'calendar.events.read',
        'analytics.reports.read',
    ];

    /** @var list<string> */
    private const array EMPLOYEE_PERMISSIONS = [
        'identity.me',
        'access.session.switch_role',
        'org.companies.read',
        'org.departments.read',
        'org.users.read',
        'crm.deals.read',
        'crm.contacts.read',
        'tasks.task.view',
        'tasks.task.create',
        'tasks.task.edit',
        'tasks.task.complete',
        'messenger.chats.read',
        'feed.posts.read',
        'files.objects.read',
        'calendar.events.read',
    ];

    /** @var list<string> */
    private const array COLLABORATOR_PERMISSIONS = [
        'identity.me',
        'access.session.switch_role',
        'messenger.chats.read',
        'tasks.task.view',
    ];

    /** @param list<string> $extraRoleCodes */
    public function seed(
        PDO $db,
        string $accountId,
        string $primaryCompanyId,
        string $ownerId,
        array $extraRoleCodes = [],
    ): void {
        if ($db->query("SELECT pg_catalog.to_regclass('access.acc_roles') IS NOT NULL")->fetchColumn() !== true) {
            return;
        }

        $db->exec("SELECT pg_catalog.set_config('flexcrm.allow_system_seed', 'on', true)");

        $catalog = $this->loadCatalogPermissions();
        $roleColumns = $this->tableColumns($db, 'access', 'roles') ?: $this->tableColumns($db, 'access', 'acc_roles');
        $permColumns = $this->tableColumns($db, 'access', 'role_permissions') ?: $this->tableColumns($db, 'access', 'acc_role_permissions');

        $roleIds = [];
        foreach (self::SYSTEM_ROLES as $code => $spec) {
            $roleId = $this->insertSystemRole($db, $accountId, $code, $spec, $roleColumns);
            $roleIds[$code] = $roleId;
            $grants = $this->resolveGrantsForRole($code, $spec['scope_ceiling'], $catalog);
            if ($code === 'company_owner') {
                $grants = array_diff_key($grants, $catalog['owner_policies']);
                $this->insertPolicyGrants($db, $accountId, $roleId, $catalog['owner_policies']);
            }
            $this->insertRolePermissions($db, $accountId, $roleId, $grants, $permColumns);
            if (isset($catalog['departments'][$code])) {
                $this->insertPolicyGrants($db, $accountId, $roleId, $catalog['departments'][$code]);
            }
        }

        $ownerRoleId = $roleIds['company_owner'] ?? throw new RuntimeException('System owner role was not seeded.');
        $assignStmt = $db->prepare(<<<'SQL'
            INSERT INTO access.acc_user_role_assignments (
                id, principal_type, principal_id, role_id, company_id, is_default, origin, granted_by_principal_id
            ) VALUES (?, 'user', ?, ?, ?, ?::boolean, 'provisioning', ?)
            SQL);
        $assignStmt->execute([UuidV7::generate(), $ownerId, $ownerRoleId, $primaryCompanyId, 'true', $ownerId]);

        foreach (array_unique($extraRoleCodes) as $extraCode) {
            if ($extraCode === 'company_owner' || !isset($roleIds[$extraCode])) {
                continue;
            }
            $assignStmt->execute([UuidV7::generate(), $ownerId, $roleIds[$extraCode], $primaryCompanyId, 'false', $ownerId]);
        }

        $this->seedRootDepartmentMembership($db, $primaryCompanyId, $ownerId);
        $this->seedEpochMetadata($db, $accountId, $ownerId, $catalog['epoch_tag']);
    }

    /** @return array{epoch_tag: string, keys: array<string, string>, departments: array<string, array>, owner_policies: array<string, array>} */
    private function loadCatalogPermissions(): array
    {
        $path = dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json';
        if (!is_file($path)) {
            throw new RuntimeException('The published permission catalog is required for AccountSeed.');
        }

        $jcs = new JcsCanonicalizer();
        $decoded = json_decode($jcs->canonicalize((string) file_get_contents($path), zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
        $payload = array_diff_key($decoded, array_flip(['$schema', 'epoch_tag', 'catalog_sha256']));
        $hash = hash('sha256', $jcs->canonicalizeValue($payload, zeroFloat: true));
        if (($decoded['catalog_sha256'] ?? null) !== $hash || ($decoded['epoch_tag'] ?? null) !== substr($hash, 0, 16)) {
            throw new RuntimeException('Unverified permission catalog.');
        }

        $keys = [];
        foreach ((array) ($decoded['permissions'] ?? []) as $key => $meta) {
            if (!is_string($key) || !$this->validPermissionKey($key) || in_array($key, self::DEPARTMENT_KEYS, true)) {
                continue;
            }
            $supported = is_array($meta['supported_scopes'] ?? null) ? $meta['supported_scopes'] : ['company'];
            $keys[$key] = $this->highestScope($supported);
        }
        foreach (self::BASELINE_UI_PERMISSIONS as $perm) {
            if (!isset($keys[$perm]) && $this->validPermissionKey($perm)) {
                $keys[$perm] = 'company';
            }
        }

        return ['epoch_tag' => $decoded['epoch_tag'], 'keys' => $keys, 'departments' => $this->departmentGrants($decoded), 'owner_policies' => $this->ownerPolicyGrants($decoded)];
    }

    /** @return array<string, array{data_scope: string, field_policy: array}> */
    private function ownerPolicyGrants(array $catalog): array
    {
        $preset = $catalog['presets']['system.account_owner'] ?? null;
        if (($preset['role_code'] ?? null) !== 'system_account_owner' || ($preset['target_archetype'] ?? null) !== 'system.account_owner'
            || !array_key_exists('required_app_slot', $preset) || $preset['required_app_slot'] !== null || ($preset['requires_app_seat'] ?? null) !== false) {
            throw new RuntimeException('Invalid owner policy preset.');
        }
        $grants = [];
        foreach (self::OWNER_POLICY_KEYS as $permission => $owner) {
            $grant = $preset['grants'][$permission] ?? null;
            if (($catalog['permissions'][$permission]['owner_module'] ?? null) !== $owner
                || !in_array($permission, $preset['permission_keys'], true)
                || ($grant['data_scope'] ?? null) !== 'company'
                || ($grant['field_policy']['default_mode'] ?? null) !== 'hidden'
                || empty($grant['field_policy']['fields'])) {
                throw new RuntimeException('Invalid owner policy preset grant.');
            }
            $grants[$permission] = $grant;
        }
        return $grants;
    }

    /** @return array<string, array<string, array{data_scope: string, field_policy: array}>> */
    private function departmentGrants(array $catalog): array
    {
        $grants = [];
        foreach (self::DEPARTMENT_PRESETS as $code => $key) {
            $archetype = self::SYSTEM_ROLES[$code]['archetype'];
            $matches = array_filter($catalog['presets'], static fn (array $preset): bool =>
                $preset['role_code'] === $archetype || $preset['target_archetype'] === $key);
            $preset = $matches[$key] ?? null;
            if (count($matches) !== 1 || $preset === null || $preset['preset_key'] !== $key
                || $preset['role_code'] !== $archetype || $preset['target_archetype'] !== $key
                || $preset['required_app_slot'] !== null || $preset['requires_app_seat'] !== false) {
                throw new RuntimeException('Missing or ambiguous Department system preset.');
            }

            $head = $code === 'department_head';
            foreach (self::DEPARTMENT_KEYS as $permission) {
                $grant = $preset['grants'][$permission] ?? null;
                if ($head && !in_array($permission, ['org.department.view', 'org.member.view'], true)) {
                    if ($grant !== null) {
                        throw new RuntimeException('Unexpected Department head mutation grant.');
                    }
                    continue;
                }
                if (($catalog['permissions'][$permission]['owner_module'] ?? null) !== 'Organization'
                    || !in_array($permission, $preset['permission_keys'], true)
                    || ($grant['data_scope'] ?? null) !== ($head ? 'department_tree' : 'company')
                    || ($grant['field_policy']['default_mode'] ?? null) !== 'hidden'
                    || empty($grant['field_policy']['fields'])) {
                    throw new RuntimeException('Invalid Department preset grant.');
                }
                $grants[$code][$permission] = $grant;
            }
        }

        return $grants;
    }

    /**
     * @param array{archetype: string, name: string, scope_ceiling: string, hierarchy_rank: int} $spec
     * @param list<string> $columns
     */
    private function insertSystemRole(PDO $db, string $accountId, string $code, array $spec, array $columns): string
    {
        $roleId = UuidV7::generate();
        $hasV2Columns = in_array('account_id', $columns, true) && in_array('slug', $columns, true);

        if ($hasV2Columns) {
            $db->prepare(<<<'SQL'
                INSERT INTO access.acc_roles (
                    id, account_id, company_id, code, slug, name, archetype, azguard_panel,
                    is_system, is_archived, role_revision, version, scope_ceiling, hierarchy_rank
                ) VALUES (?, ?, NULL, ?, ?, ?, ?, 'crm', true, false, 1, 1, ?, ?)
                SQL)->execute([
                $roleId, $accountId, $code, $code, $spec['name'], $spec['archetype'],
                $spec['scope_ceiling'], $spec['hierarchy_rank'],
            ]);
        } else {
            $db->prepare(<<<'SQL'
                INSERT INTO access.acc_roles (
                    id, company_id, code, name, azguard_panel, is_system, is_archived, role_revision, scope_ceiling, hierarchy_rank
                ) VALUES (?, NULL, ?, ?, 'crm', true, false, 1, ?, ?)
                SQL)->execute([
                $roleId, $code, $spec['name'], $spec['scope_ceiling'], $spec['hierarchy_rank'],
            ]);
        }

        return $roleId;
    }

    /**
     * @param array{epoch_tag: string, keys: array<string, string>} $catalog
     * @return array<string, string>
     */
    private function resolveGrantsForRole(string $code, string $ceiling, array $catalog): array
    {
        $grants = [];
        $ceilingRank = self::SCOPE_RANKS[$ceiling] ?? 10;

        if ($code === 'company_owner') {
            foreach ($catalog['keys'] as $key => $scope) {
                $grants[$key] = $this->clampScope($scope, $ceilingRank);
            }

            return $grants;
        }

        if ($code === 'company_admin') {
            foreach ($catalog['keys'] as $key => $scope) {
                if (str_starts_with($key, 'billing.') && str_ends_with($key, '.manage')) {
                    continue;
                }
                $grants[$key] = $this->clampScope($scope, $ceilingRank);
            }

            return $grants;
        }

        if ($code === 'department_head') {
            foreach ($catalog['keys'] as $key => $scope) {
                if (str_starts_with($key, 'access.roles.') || str_starts_with($key, 'access.assignments.')
                    || str_starts_with($key, 'org.settings.') || str_starts_with($key, 'org.companies.manage')
                    || str_starts_with($key, 'billing.') || str_starts_with($key, 'wire.')) {
                    continue;
                }
                $grants[$key] = $this->clampScope($scope, $ceilingRank);
            }
            foreach (self::EMPLOYEE_PERMISSIONS as $perm) {
                $grants[$perm] = $this->clampScope('department_tree', $ceilingRank);
            }

            return $grants;
        }

        $list = $code === 'employee' ? self::EMPLOYEE_PERMISSIONS : self::COLLABORATOR_PERMISSIONS;
        foreach ($list as $perm) {
            if ($this->validPermissionKey($perm)) {
                $grants[$perm] = $this->clampScope('own', $ceilingRank);
            }
        }

        return $grants;
    }

    /**
     * @param array<string, string> $grants
     * @param list<string> $columns
     */
    private function insertRolePermissions(PDO $db, string $accountId, string $roleId, array $grants, array $columns): void
    {
        $hasAccountId = in_array('account_id', $columns, true);
        $sql = $hasAccountId
            ? <<<'SQL'
                INSERT INTO access.acc_role_permissions (
                    id, account_id, role_id, company_id, module_key, entity_key, action, permission_key, effect, data_scope
                ) VALUES (?, ?, ?, NULL, ?, ?, ?, ?, 'allow', ?)
                SQL
            : <<<'SQL'
                INSERT INTO access.acc_role_permissions (
                    id, role_id, company_id, module_key, entity_key, action, permission_key, effect, data_scope
                ) VALUES (?, ?, NULL, ?, ?, ?, ?, 'allow', ?)
                SQL;
        $stmt = $db->prepare($sql);

        foreach ($grants as $permissionKey => $dataScope) {
            $parts = explode('.', $permissionKey);
            $moduleKey = substr($parts[0] ?? 'access', 0, 48);
            $entityKey = substr($parts[1] ?? 'resource', 0, 64);
            $action = substr($parts[2] ?? ($parts[1] ?? 'access'), 0, 48);

            $params = $hasAccountId
                ? [UuidV7::generate(), $accountId, $roleId, $moduleKey, $entityKey, $action, $permissionKey, $dataScope]
                : [UuidV7::generate(), $roleId, $moduleKey, $entityKey, $action, $permissionKey, $dataScope];
            $stmt->execute($params);
        }
    }

    /** @param array<string, array{data_scope: string, field_policy: array}> $grants */
    private function insertPolicyGrants(PDO $db, string $accountId, string $roleId, array $grants): void
    {
        $insert = $db->prepare(<<<'SQL'
            INSERT INTO access.acc_role_permissions
                (account_id, role_id, module_key, entity_key, action, permission_key, effect, data_scope, field_policy_json, fls_overrides)
            VALUES (?::uuid, ?::uuid, ?, ?, ?, ?, 'allow', ?, ?::jsonb, ?::jsonb)
            SQL);
        foreach ($grants as $key => $grant) {
            [$module, $entity, $action] = explode('.', $key);
            $policy = json_encode($grant['field_policy'], JSON_THROW_ON_ERROR);
            $insert->execute([$accountId, $roleId, $module, $entity, $action, $key, $grant['data_scope'], $policy, $policy]);
        }
    }

    private function seedRootDepartmentMembership(PDO $db, string $companyId, string $ownerId): void
    {
        if ($db->query("SELECT pg_catalog.to_regclass('org.org_department_members') IS NOT NULL")->fetchColumn() !== true) {
            return;
        }
        $stmt = $db->prepare("SELECT id FROM org.org_departments WHERE company_id = ? AND code = 'root' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$companyId]);
        $deptId = $stmt->fetchColumn();
        if (!is_string($deptId) || $deptId === '') {
            return;
        }
        $db->prepare(<<<'SQL'
            INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary)
            VALUES (?, ?, ?, ?, 'head', true)
            ON CONFLICT DO NOTHING
            SQL)->execute([UuidV7::generate(), $companyId, $deptId, $ownerId]);
    }

    private function seedEpochMetadata(PDO $db, string $accountId, string $ownerId, string $epochTag): void
    {
        if ($db->query("SELECT pg_catalog.to_regclass('access.acc_account_epochs') IS NOT NULL")->fetchColumn() === true) {
            $db->prepare(<<<'SQL'
                INSERT INTO access.acc_account_epochs (account_id, policy_epoch, catalog_hash)
                VALUES (?, 1, ?)
                ON CONFLICT (account_id) DO NOTHING
                SQL)->execute([$accountId, $epochTag]);
        }
        if ($db->query("SELECT pg_catalog.to_regclass('access.acc_subject_epochs') IS NOT NULL")->fetchColumn() === true) {
            $db->prepare(<<<'SQL'
                INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch)
                VALUES (?, ?, 1, 1, 1)
                ON CONFLICT (account_id, actor_id) DO NOTHING
                SQL)->execute([$accountId, $ownerId]);
        }
    }

    /** @return list<string> */
    private function tableColumns(PDO $db, string $schema, string $table): array
    {
        $stmt = $db->prepare(<<<'SQL'
            SELECT a.attname
              FROM pg_catalog.pg_attribute a
              JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind IN ('r', 'v')
               AND a.attnum > 0 AND NOT a.attisdropped
            SQL);
        $stmt->execute([$schema, $table]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function validPermissionKey(string $key): bool
    {
        return !str_starts_with($key, 'ai.')
            && !str_contains($key, '*')
            && preg_match('/\A[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}\z/', $key) === 1;
    }

    /** @param list<string> $supported */
    private function highestScope(array $supported): string
    {
        $best = 'company';
        $bestRank = -1;
        foreach ($supported as $scope) {
            $rank = self::SCOPE_RANKS[$scope] ?? -1;
            if ($rank > $bestRank) {
                $best = $scope;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    private function clampScope(string $scope, int $ceilingRank): string
    {
        $rank = self::SCOPE_RANKS[$scope] ?? 0;
        if ($rank <= $ceilingRank) {
            return $scope;
        }
        $best = 'none';
        $bestRank = 0;
        foreach (self::SCOPE_RANKS as $candidate => $candRank) {
            if ($candRank <= $ceilingRank && $candRank > $bestRank) {
                $best = $candidate;
                $bestRank = $candRank;
            }
        }

        return $best;
    }
}
