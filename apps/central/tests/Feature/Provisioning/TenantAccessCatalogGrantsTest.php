<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantAccessInitialSeeder;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

#[Group('integration')]
final class TenantAccessCatalogGrantsTest extends TestCase
{
    public function test_account_seed_copies_exact_department_grants_only_for_named_system_roles(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $port = self::env('TEST_PGPORT');
        $user = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $server = new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $user, $password);
        $provisioner = new GuardedPostgresProvisioner($guard, $server->catalog(), new TestRunJournal($guard));
        $database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
        $dsn = "pgsql:host=$host;port=$port;dbname=$database;connect_timeout=5";
        $provisioner->create($database, 'flexcrm_test_'.$guard->runId().'_tpl_v1');
        try {
            $admin = new PDO($dsn, $user, $password);
            PostgresIdentity::verify($admin, $database, $user, restricted: false);
            self::assertSame(19, intdiv((int) $admin->query('SHOW server_version_num')->fetchColumn(), 10000));
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $role) {
                $passwords[$role] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
            }
            (new ClusterRoleBootstrapper())->bootstrapClusterRoles($admin, $passwords);
            $admin->exec('GRANT CONNECT ON DATABASE "'.$database.'" TO crm_core_maintenance');
            $admin = null;
            $db = new PDO($dsn, 'crm_core_maintenance', $passwords['crm_core_maintenance'], [
                PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false, Pgsql::ATTR_DISABLE_PREPARES => true,
            ]);
            PostgresIdentity::verify($db, $database, 'crm_core_maintenance', restricted: true);
            $this->verifySeed($db);
            $db->rollBack();
        } finally {
            $db = $admin = null;
            $provisioner->drop($database, $database);
        }
    }

    private function verifySeed(PDO $db): void
    {
        $account = $db->query(<<<'SQL'
            SELECT account_id FROM public.tenant_binding
             WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
               AND plane_kind='tenant_data' AND resource_ref='account:' || account_id::text
            SQL)->fetchColumn();
        self::assertSame(self::env('FLEXCRM_DB_ACCOUNT_BINDING_REF'), 'account:'.$account);
        $company = UuidV7::generate();
        $actor = UuidV7::generate();
        $label = 'c_'.str_replace('-', '', $company);
        $db->beginTransaction();
        try {
            $db->prepare(<<<'SQL'
                SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.actor_id', ?, true),
                       set_config('flexcrm.company_mode', 'system', true), set_config('flexcrm.visible_company_ids', '{}', true)
                SQL)->execute([$account, $actor]);
            $db->prepare("INSERT INTO org.org_users (id, full_name, email, is_company_owner) VALUES (?, 'Owner', 'a@example.test', true)")
                ->execute([$actor]);
            $db->prepare("INSERT INTO org.org_companies (id, name, label, path, kind, is_holding_root) VALUES (?, 'North', ?, ?, 'holding_root', true)")
                ->execute([$company, $label, $label]);
            $db->prepare('INSERT INTO org.org_company_members (company_id, user_id) VALUES (?, ?)')->execute([$company, $actor]);
            (new TenantAccessInitialSeeder())->seed($db, $account, $company, $actor, ['department_head', 'employee']);
            $db->commit();
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }

        $db->beginTransaction();
        $db->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_mode', 'system', true)")
            ->execute([$account]);
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($catalog['epoch_tag'], $db->query('SELECT catalog_hash FROM access.acc_account_epochs')->fetchColumn());
        self::assertSame(1, $db->query('SELECT policy_epoch FROM access.acc_account_epochs')->fetchColumn());
        self::assertSame(5, $db->query('SELECT count(*) FROM access.acc_roles WHERE is_system AND company_id IS NULL')->fetchColumn());
        self::assertSame(3, $db->query('SELECT count(*) FROM access.acc_user_role_assignments')->fetchColumn());
        self::assertSame(1, $db->query(<<<'SQL'
            SELECT count(*) FROM access.acc_roles r JOIN access.acc_role_permissions p ON p.role_id=r.id
             WHERE r.code='employee' AND p.permission_key='tasks.task.view' AND p.data_scope='own' AND p.field_policy_json='{}'
            SQL)->fetchColumn());
        self::assertArrayHasKey('sites.site.publish', $catalog['permissions']);
        self::assertSame(0, $db->query(<<<'SQL'
            SELECT count(*) FROM access.acc_roles r JOIN access.acc_role_permissions p ON p.role_id=r.id
             WHERE p.permission_key = 'sites.site.publish'
                OR (r.code <> 'company_owner' AND p.permission_key IN
                    ('org.account.manage_ownership', 'tasks.project.manage', 'projects.member.manage'))
            SQL)->fetchColumn());
        self::assertSame(2, $db->query(<<<'SQL'
            SELECT count(*) FROM access.acc_roles r JOIN access.acc_role_permissions p ON p.role_id=r.id
             WHERE r.code = 'company_owner' AND p.permission_key IN ('messenger.channel.create', 'messenger.message.post_internal')
               AND p.effect = 'allow' AND p.data_scope = 'company'
            SQL)->fetchColumn());
        $counts = [];
        foreach ($db->query(<<<'SQL'
            SELECT r.code, r.slug, r.archetype, r.account_id, p.account_id AS permission_account, p.permission_key,
                   p.data_scope, p.field_policy_json, p.fls_overrides, p.effect
              FROM access.acc_roles r JOIN access.acc_role_permissions p ON r.id = p.role_id
             WHERE p.permission_key LIKE 'org.department.%' OR p.permission_key='org.member.view'
             ORDER BY r.code, p.permission_key
            SQL)->fetchAll(PDO::FETCH_OBJ) as $row) {
            self::assertSame($account, $row->account_id);
            self::assertSame($account, $row->permission_account);
            self::assertSame($row->code, $row->slug);
            self::assertSame('allow', $row->effect);
            $preset = $catalog['presets'][match ($row->code) {
                'company_owner' => 'system.account_owner',
                'company_admin' => 'system.company_admin',
                'department_head' => 'system.department_head',
            }];
            self::assertSame($preset['role_code'], $row->archetype);
            $grant = $preset['grants'][$row->permission_key];
            self::assertSame($row->code === 'department_head' ? 'department_tree' : 'company', $row->data_scope);
            self::assertSame($grant['data_scope'], $row->data_scope);
            self::assertEquals($grant['field_policy'], json_decode($row->field_policy_json, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($row->field_policy_json, $row->fls_overrides);
            self::assertSame('hidden', $grant['field_policy']['default_mode']);
            self::assertArrayNotHasKey('email', $grant['field_policy']['fields']);
            $counts[$row->code] = ($counts[$row->code] ?? 0) + 1;
        }
        self::assertSame(['company_admin' => 5, 'company_owner' => 5, 'department_head' => 2], $counts);
        $projectGrants = $catalog['presets']['system.account_owner']['grants'];
        $expectedOwners = ['tasks.project.manage' => 'Tasks', 'projects.member.manage' => 'Projects'];
        $found = [];
        foreach ($db->query(<<<'SQL'
            SELECT r.code, p.permission_key, p.data_scope, p.field_policy_json, p.fls_overrides, p.effect
              FROM access.acc_roles r JOIN access.acc_role_permissions p ON r.id=p.role_id
             WHERE p.permission_key IN ('tasks.project.manage','projects.member.manage')
            SQL)->fetchAll(PDO::FETCH_OBJ) as $row) {
            if ($row->code !== 'company_owner') {
                self::assertSame('{}', $row->field_policy_json);
                self::assertSame('{}', $row->fls_overrides);
                continue;
            }
            $key = $row->permission_key;
            $found[] = $key;
            $policy = $projectGrants[$key]['field_policy'];
            self::assertSame($expectedOwners[$key], $catalog['permissions'][$key]['owner_module']);
            self::assertSame('company', $row->data_scope);
            self::assertSame('allow', $row->effect);
            self::assertSame('hidden', $policy['default_mode']);
            self::assertEquals($policy, json_decode($row->field_policy_json, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($row->field_policy_json, $row->fls_overrides);
            self::assertSame('read_write', $policy['fields']['memberRefs.userId']['mode']);
            self::assertSame('read_write', $policy['fields']['memberRefs.role']['mode']);
            self::assertSame('read_only', $policy['fields']['version']['mode']);
            self::assertSame('read_only', $policy['fields']['acl_epoch']['mode']);
            if ($key === 'tasks.project.manage') {
                self::assertSame('read_write', $policy['fields']['switches.drive']['mode']);
                self::assertSame('read_only', $policy['fields']['drive_id']['mode']);
                self::assertSame('read_only', $policy['fields']['operation_id']['mode']);
            } else {
                self::assertArrayNotHasKey('switches', $policy['fields']);
                self::assertArrayNotHasKey('name', $policy['fields']);
            }
        }
        self::assertEqualsCanonicalizing(array_keys($expectedOwners), $found);

        $found = [];
        foreach ($db->query(<<<'SQL'
            SELECT r.code, p.permission_key, p.data_scope, p.field_policy_json, p.fls_overrides, p.effect
              FROM access.acc_roles r JOIN access.acc_role_permissions p ON p.role_id=r.id
             WHERE p.permission_key IN ('files.objects.read','files.objects.write')
            SQL)->fetchAll(PDO::FETCH_OBJ) as $row) {
            if ($row->code !== 'company_owner') {
                self::assertSame('{}', $row->field_policy_json);
                self::assertSame('{}', $row->fls_overrides);
                continue;
            }
            $key = $row->permission_key;
            $found[] = $key;
            $policy = $catalog['presets']['system.account_owner']['grants'][$key]['field_policy'];
            self::assertSame('DocumentVault', $catalog['permissions'][$key]['owner_module']);
            self::assertSame('company', $row->data_scope);
            self::assertSame('allow', $row->effect);
            self::assertSame('hidden', $policy['default_mode']);
            self::assertEquals($policy, json_decode($row->field_policy_json, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($row->field_policy_json, $row->fls_overrides);
            self::assertEqualsCanonicalizing($catalog['permissions'][$key]['fls_fields'], array_keys($policy['fields']));
            $writable = array_keys(array_filter($policy['fields'], static fn (array $rule): bool => $rule['mode'] === 'read_write'));
            self::assertEqualsCanonicalizing($key === 'files.objects.write' ? [
                'name', 'parent_id', 'trashed_at', 'restore.on_conflict', 'revisions.file', 'file.revision_id', 'revisions.keep_forever',
                'grants.subject.type', 'grants.subject.id', 'grants.role', 'grants.scope', 'grants.expires_at',
                'grants.id', 'shares.role', 'shares.audience', 'shares.scope', 'shares.expires_at', 'shares.id',
                'document.type', 'document.content', 'document.pin.revision_id', 'document.comment.body',
                'document.comment.anchor', 'document.comment.resolved', 'document.docx.file', 'sheet.commands',
            ] : [], $writable);
            foreach (['sections.access.role', 'sections.activity.items.verb', 'revisions.scan_status',
                'move.confirmation', 'grants.created_by', 'shares.token_generation', 'head.revisionId', 'head.checkpointVersion',
                'pin.revisionId', 'document.revisions.content_hash', 'document.comment.anchor.state',
                'sheet.marker.sha256', 'sheet.pv.subject', 'sheet.ranges'] as $field) {
                self::assertSame('read_only', $policy['fields'][$field]['mode']);
            }
            foreach (['shares.token', 'shares.url', 'shares.password'] as $secret) {
                self::assertArrayNotHasKey($secret, $policy['fields']);
            }
            self::assertEqualsCanonicalizing(['read_only'], array_values(array_unique(array_column($policy['patterns'], 'mode'))));
            self::assertEqualsCanonicalizing(['properties.*', 'presentation.viewer.props.*', 'presentation.capabilities.*', 'abilities.*'], array_column($policy['patterns'], 'glob'));
            foreach (['id', 'profile', 'status', 'file.sha256', 'document.revision_id', 'properties', 'abilities'] as $field) {
                self::assertSame('read_only', $policy['fields'][$field]['mode']);
            }
            self::assertArrayNotHasKey('content', $policy['fields']);
        }
        self::assertEqualsCanonicalizing(['files.objects.read', 'files.objects.write'], $found);
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, $name);
        self::assertNotSame('', $value, $name);

        return $value;
    }
}
