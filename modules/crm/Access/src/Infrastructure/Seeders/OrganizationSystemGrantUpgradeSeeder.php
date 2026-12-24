<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Seeders;

use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use Illuminate\Cache\CacheManager;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Seeder;
use PDO;
use PDOException;
use RuntimeException;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;

/**
 * Run from apps/crm in the trusted maintenance environment with the expected
 * FLEXCRM_DB_ACCOUNT_BINDING_REF, FLEXCRM_DB_ACCOUNT_INCARNATION,
 * FLEXCRM_DB_ACCOUNT_RECOVERY_GENERATION and a live signed route after
 * the fleet migration has installed public.hold_tenant_binding_v1().
 * A single invocation applies only outstanding grant stages for the verified
 * source catalog and advances the account policy epoch once.
 * Active SPA sessions on changed roles must POST /api/v1/auth/switch-role with
 * their current company, role and a fresh idempotency key before retrying.
 * php artisan db:seed --database=tenant_direct --class='FlexCrm\Modules\Access\Infrastructure\Seeders\OrganizationSystemGrantUpgradeSeeder'
 */
final class OrganizationSystemGrantUpgradeSeeder extends Seeder
{
    // acc_account_epochs.catalog_hash stores the first 16 hex characters of the compiled digest.
    private const string SOURCE = '56f3dc362fbf395bb70462148ecfc0fa0e8cf0431ee5cd976fbb0edfaaf4ba1d';
    private const string DEPARTMENT = 'd0168c77ec16855da23139a4a51b56cc09cd2a2ee5a917b1ace5020752c71d30';
    private const string ROLE_VIEW = '2fbec8cfd25b378d9f9d1827232d3bdd41b90787fa81ed0954855fff2b185012';
    private const string TARGET = '86b034049644c3e8ef0007574d16821c7cfcb5fc9c592c3965471c19fae2d2a4';
    // These accepted release catalogs leave Organization permission definitions and preset grants unchanged.
    private const string PROJECT_WORKSPACE = '48a0a3fa7de80047ab7ce6cb19a0be58cafb2e97cc468892c12336db7c4fccb0';
    private const string CHANNEL_ACTIONS = '951a824c56000a0236324a486af1217c3dfab445d7d060c2bc0e7a9ab0491461';
    private const string TASK_ORIGINS = 'c883641fd155ead7a233e85c0cfce4a9c845801e3071dc76ad41e8156452f095';
    private const string TASK_RESULTS = '4fc403b0d53c981127a6b42dde09b6dd94ed09a489aa0cdd154771b4247114a5';
    private const string DRIVE_CATALOG = 'c3920f41d42dc684f3a676943fe119574e340bb6ad030b0745476366a1d654af';
    private const string DRIVE_INSPECTOR = 'ab098e0a575d2369aaddc07b566f664bc4352d09731347d7530f4ff7443287c3';
    private const string DOCUMENT_WORKSPACE = 'faf96ebf2e733aad72f34a3004e38cbcbead9afe21459bcfa8086773a0520d85';
    private const string REVISION_ATTACHMENTS = 'c91884292802faa536b4563428b34f841bd343b12e278d81d5b1cd504c5311bc';
    private const string CALENDAR_WINDOW = 'ce8a6dde48f7b3abfc78b0db32681f881c44cb2cf0a949b4fa95a9ce748e426d';
    private const string ALL_MODULES = 'f9356d8242a354c251b52d0c2d0b2918feb56b3dabb48a11765211f0b3777186';
    private const string PERSONAL_REMINDERS = '0092628bcb15cad5d56d5752083a58660f4895909801a7df264337a2d6544559';

    private const array ROLES = [
        'system.account_owner' => MemberAuthority::OWNER_ROLE,
        'system.company_admin' => MemberAuthority::ADMIN_ROLE,
        'system.department_head' => 'department_head',
    ];

    // TenantPermissionCatalogSynchronizer effectiveSyncHash(preset, ['plan:base']).
    // The original workspace and shipped SystemRoleCatalogSeeder lineage survive additive upgrades.
    private const array SOURCE_LINEAGE = [
        'system.account_owner' => [
            'b6cf141d08bf48f928fec7507af8d15a54c7dae004a6c6473013a059502c4a07',
            '878fa64cb98e71b05117ab70fec0ca4faf8577ed466ed242df9a1023d30ebd86',
        ],
        'system.company_admin' => [
            'd44d08e97f639233ad245e2d349cf62eb983b7fe19b9e64cbe49b18cce453c09',
            '4370eda3863c1ca2d1941317bc8c9cf8ac13220ca4611e152eb317f270447d0c',
        ],
        'system.department_head' => [
            '16377bf1a722953db34cfd44eb8b270d547652eaf963627b21027f0a2f482c3f',
            'd3ed96e3cb97d9a1984893931ffca4208685f827772cf9ac4ab76efc96e9e640',
        ],
    ];

    // The Department and role.view releases share these exact full-workspace presets.
    private const array ROLE_VIEW_LINEAGE = [
        'system.account_owner' => '30f38520cb52a71f3ea1f4af485768069922fc7760cb8ffe55636a993200f19b',
        'system.company_admin' => 'bad3fd53f1c46e0b6d0f842d5af428eeac3d6e022aca517eddfc91e1db26fd07',
    ];

    private const array MEMBER_KEYS = ['org.member.invite', 'org.member.edit'];

    private const array DEPARTMENT_KEYS = [
        'org.department.view', 'org.member.view', 'org.department.create', 'org.department.edit', 'org.department.delete',
    ];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly CacheManager $cache,
        private readonly TenantBindingAdapter $binding,
    ) {}

    public function run(): void
    {
        $db = $this->database->connection('tenant_direct');
        if ($db->getName() !== 'tenant_direct' || $db->getConfig('username') !== 'crm_core_maintenance'
            || $db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new RuntimeException('Department upgrade requires a direct maintenance transaction.');
        }

        $catalog = $this->catalog();
        $pdo = $db->getPdo();
        [$binding, $expiresAt] = $this->verifyRoute($db, $pdo);
        $db->transaction(function () use ($db, $pdo, $binding, $expiresAt, $catalog): void {
            if ($db->getRawPdo() !== $pdo || !$pdo->inTransaction()) {
                throw new RuntimeException('Department maintenance connection changed.');
            }
            $this->holdBinding($pdo);
            $accountId = $this->verifyAccount($pdo, $binding, $expiresAt);
            SystemRoleCatalogSeeder::guardSeedContext($db);
            $db->selectOne("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId], false);
            $epoch = $db->selectOne(<<<'SQL'
                SELECT catalog_hash, policy_epoch FROM access.acc_account_epochs
                 WHERE account_id = ?::uuid FOR UPDATE NOWAIT
                SQL, [$accountId], false);
            if ($epoch?->catalog_hash === $catalog->epochTag) {
                $this->verifyAccount($pdo, $binding, $expiresAt);

                return;
            }
            $keys = $this->upgradeKeys($epoch?->catalog_hash, $catalog->catalogSha256);
            if ($keys !== []) {
                $this->upgradeRoles($db, $accountId, $catalog, $pdo, $binding, $expiresAt, $keys);
            }

            $this->verifyAccount($pdo, $binding, $expiresAt);
            $policyEpoch = (new PgEpochFenceRepository($db))->bumpPolicyEpoch($accountId, $catalog->catalogSha256);
            if ($policyEpoch !== (int) $epoch->policy_epoch + 1) {
                throw new RuntimeException('Department policy epoch did not advance.');
            }
            $this->verifyAccount($pdo, $binding, $expiresAt);
        });
    }

    /** @return list<string> */
    private function upgradeKeys(?string $source, string $target): array
    {
        // Never restore deleted Department grants once that stage has shipped.
        // The expanded module catalog has identical system presets.
        if ($target === self::ALL_MODULES) {
            if ($source === substr(self::PERSONAL_REMINDERS, 0, 16)) {
                return [];
            }
            $target = self::PERSONAL_REMINDERS;
        }

        return match ([$source, $target]) {
            [substr(self::SOURCE, 0, 16), self::DEPARTMENT],
            [substr(self::SOURCE, 0, 16), self::ROLE_VIEW] => self::DEPARTMENT_KEYS,
            [substr(self::DEPARTMENT, 0, 16), self::ROLE_VIEW] => [], // Alias only.
            [substr(self::SOURCE, 0, 16), self::TARGET],
            [substr(self::SOURCE, 0, 16), self::TASK_RESULTS],
            [substr(self::SOURCE, 0, 16), self::DRIVE_CATALOG],
            [substr(self::SOURCE, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::SOURCE, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::SOURCE, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::SOURCE, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::SOURCE, 0, 16), self::PERSONAL_REMINDERS] => [...self::DEPARTMENT_KEYS, ...self::MEMBER_KEYS],
            [substr(self::DEPARTMENT, 0, 16), self::TARGET],
            [substr(self::ROLE_VIEW, 0, 16), self::TARGET],
            [substr(self::DEPARTMENT, 0, 16), self::TASK_RESULTS],
            [substr(self::ROLE_VIEW, 0, 16), self::TASK_RESULTS],
            [substr(self::DEPARTMENT, 0, 16), self::DRIVE_CATALOG],
            [substr(self::ROLE_VIEW, 0, 16), self::DRIVE_CATALOG],
            [substr(self::DEPARTMENT, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::ROLE_VIEW, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::DEPARTMENT, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::ROLE_VIEW, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::DEPARTMENT, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::ROLE_VIEW, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::DEPARTMENT, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::ROLE_VIEW, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::DEPARTMENT, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::ROLE_VIEW, 0, 16), self::PERSONAL_REMINDERS] => self::MEMBER_KEYS,
            [substr(self::TARGET, 0, 16), self::TASK_RESULTS],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::TASK_RESULTS],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::TASK_RESULTS],
            [substr(self::TASK_ORIGINS, 0, 16), self::TASK_RESULTS],
            [substr(self::TARGET, 0, 16), self::DRIVE_CATALOG],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::DRIVE_CATALOG],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::DRIVE_CATALOG],
            [substr(self::TASK_ORIGINS, 0, 16), self::DRIVE_CATALOG],
            [substr(self::TASK_RESULTS, 0, 16), self::DRIVE_CATALOG],
            [substr(self::TARGET, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::TASK_ORIGINS, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::TASK_RESULTS, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::DRIVE_CATALOG, 0, 16), self::DRIVE_INSPECTOR],
            [substr(self::TARGET, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::TASK_ORIGINS, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::TASK_RESULTS, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::DRIVE_CATALOG, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::DRIVE_INSPECTOR, 0, 16), self::DOCUMENT_WORKSPACE],
            [substr(self::TARGET, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::TASK_ORIGINS, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::TASK_RESULTS, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::DRIVE_CATALOG, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::DRIVE_INSPECTOR, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::DOCUMENT_WORKSPACE, 0, 16), self::REVISION_ATTACHMENTS],
            [substr(self::TARGET, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::TASK_ORIGINS, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::TASK_RESULTS, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::DRIVE_CATALOG, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::DRIVE_INSPECTOR, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::DOCUMENT_WORKSPACE, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::REVISION_ATTACHMENTS, 0, 16), self::CALENDAR_WINDOW],
            [substr(self::TARGET, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::PROJECT_WORKSPACE, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::CHANNEL_ACTIONS, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::TASK_ORIGINS, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::TASK_RESULTS, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::DRIVE_CATALOG, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::DRIVE_INSPECTOR, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::DOCUMENT_WORKSPACE, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::REVISION_ATTACHMENTS, 0, 16), self::PERSONAL_REMINDERS],
            [substr(self::CALENDAR_WINDOW, 0, 16), self::PERSONAL_REMINDERS] => [],
            default => throw new RuntimeException('Unapproved Department upgrade source catalog.'),
        };
    }

    /** @param list<string> $keys */
    private function upgradeRoles(
        Connection $db,
        string $accountId,
        CompiledPermissionCatalog $catalog,
        PDO $pdo,
        VerifiedBinding $binding,
        int $expiresAt,
        array $keys,
    ): void {
        // Protect absent role identities and lineage entries, including customized_keys.
        $db->statement('LOCK TABLE access.acc_roles IN SHARE ROW EXCLUSIVE MODE NOWAIT');
        $db->statement('LOCK TABLE access.acc_role_preset_lineage IN SHARE MODE NOWAIT');
        $this->verifyAccount($pdo, $binding, $expiresAt);
        $provisioned = null;
        foreach (self::ROLES as $presetKey => $code) {
            if ($keys === self::MEMBER_KEYS && $code === 'department_head') {
                continue;
            }
            $isProvisioned = $this->upgradeRole($db, $accountId, $presetKey, $code, $catalog->presets[$presetKey], $keys);
            if ($provisioned !== null && $isProvisioned !== $provisioned) {
                throw new RuntimeException('Mixed Department role origins.');
            }
            $provisioned = $isProvisioned;
        }
    }

    private function catalog(): CompiledPermissionCatalog
    {
        $raw = file_get_contents(dirname(__DIR__, 6).'/architecture/manifests/access-catalog.json');
        $jcs = new JcsCanonicalizer();
        $payload = json_decode($jcs->canonicalize((string) $raw, zeroFloat: true), true, flags: JSON_THROW_ON_ERROR);
        $catalog = CompiledPermissionCatalog::fromArray($payload);
        unset($payload['$schema'], $payload['catalog_sha256'], $payload['epoch_tag']);
        if (!in_array($catalog->catalogSha256, [self::DEPARTMENT, self::ROLE_VIEW, self::TARGET, self::TASK_RESULTS, self::DRIVE_CATALOG, self::DRIVE_INSPECTOR, self::DOCUMENT_WORKSPACE, self::REVISION_ATTACHMENTS, self::CALENDAR_WINDOW, self::PERSONAL_REMINDERS, self::ALL_MODULES], true)
            || $catalog->epochTag !== substr($catalog->catalogSha256, 0, 16)
            || hash('sha256', $jcs->canonicalizeValue($payload, zeroFloat: true)) !== $catalog->catalogSha256) {
            throw new RuntimeException('Unverified Department upgrade target catalog.');
        }

        return $catalog;
    }

    /** @return array{VerifiedBinding, int} */
    private function verifyRoute(Connection $db, PDO $pdo): array
    {
        $ref = (string) getenv('FLEXCRM_DB_ACCOUNT_BINDING_REF');
        $accountId = substr($ref, strlen('account:'));
        if ($ref !== 'account:'.$accountId || !UuidV7::isValid($accountId)) {
            throw new RuntimeException('Expected tenant account is missing.');
        }
        $record = $this->cache->store('central')->get('tenant-route:v1:'.$accountId);
        if (($record['state'] ?? null) !== 'active' || ($record['resource_ref'] ?? null) !== $ref
            || ($record['incarnation'] ?? null) !== getenv('FLEXCRM_DB_ACCOUNT_INCARNATION')
            || ($record['recovery_generation'] ?? null) !== getenv('FLEXCRM_DB_ACCOUNT_RECOVERY_GENERATION')
            || !is_string($record['route_revision'] ?? null) || !is_array($record['signed_route'] ?? null)
            || !is_int($record['signed_route']['expires_at'] ?? null)) {
            throw new RuntimeException('Active tenant route does not match the maintenance target.');
        }

        $route = array_intersect_key($db->getConfig(), array_flip([
            'driver', 'host', 'port', 'database', 'username', 'password', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert', 'options',
        ]));
        $input = new BindingVerificationInput(
            new BindingExpectation($ref, $record['incarnation'], $record['route_revision']),
            $this->binding->fromRoute($route, [
                'signed_route' => $record['signed_route'], 'recovery_generation' => $record['recovery_generation'],
            ]),
        );

        return [$this->binding->verifyConnection($input, $pdo), $record['signed_route']['expires_at']];
    }

    /** First SQL after BEGIN. Only invoke the pinned, transaction-scoped function installed by Provisioning. */
    private function holdBinding(PDO $pdo): void
    {
        try {
            $held = $pdo->query(<<<'SQL'
                SELECT public.hold_tenant_binding_v1()
                  FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_language l ON l.oid = p.prolang
                 WHERE p.oid = pg_catalog.to_regprocedure('public.hold_tenant_binding_v1()')
                   AND p.prokind = 'f' AND p.pronargs = 0 AND p.proallargtypes IS NULL
                   AND p.prorettype = 'void'::regtype AND NOT p.proretset AND l.lanname = 'plpgsql'
                   AND p.proowner = 'cp_owner'::regrole AND p.prosecdef AND p.provolatile = 'v' AND p.proparallel = 'u'
                   AND NOT p.proisstrict AND NOT p.proleakproof AND p.prosupport = 0 AND p.procost = 100
                   AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']
                   AND p.proacl = ARRAY['cp_owner=X/cp_owner'::aclitem, 'crm_core_maintenance=X/cp_owner'::aclitem]
                   AND pg_catalog.sha256(pg_catalog.convert_to(p.prosrc, 'UTF8')) =
                       pg_catalog.decode('09df70a27d5268bb752a82aa5c332e53f2c10d6813a85fe8c6078e6b6af07f42', 'hex')
                   AND NOT EXISTS (SELECT FROM pg_catalog.pg_proc other
                                    WHERE other.pronamespace = p.pronamespace AND other.oid <> p.oid)
                SQL)->fetch(PDO::FETCH_NUM);
        } catch (PDOException $error) {
            throw new RuntimeException($error->getCode() === '55P03'
                ? 'Tenant binding is busy.'
                : 'Required tenant binding lock function is unavailable.', previous: $error);
        }
        if ($held === false) {
            throw new RuntimeException('Unexpected tenant binding lock function.');
        }
    }

    private function verifyAccount(PDO $pdo, VerifiedBinding $binding, int $expiresAt): string
    {
        $statement = $pdo->prepare(<<<'SQL'
            SELECT account_id FROM public.tenant_binding
             WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres' AND plane_kind='tenant_data'
               AND resource_ref = ? AND resource_ref = 'account:' || account_id::text
               AND incarnation = ? AND recovery_generation = ?
               AND ?::bigint > EXTRACT(EPOCH FROM pg_catalog.clock_timestamp())
               AND session_user = 'crm_core_maintenance' AND current_user = session_user
               AND COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), ''), account_id::text) = account_id::text
            SQL);
        $statement->execute([$binding->expected->resourceRef, $binding->expected->incarnation, $binding->recoveryGeneration, $expiresAt]);
        $accountId = $statement->fetchColumn();

        return is_string($accountId) ? $accountId : throw new RuntimeException('Maintenance tenant binding changed or expired.');
    }

    /** @param list<string> $keys */
    private function upgradeRole(
        Connection $db,
        string $accountId,
        string $presetKey,
        string $code,
        array $preset,
        array $keys,
    ): bool {
        $archetype = $preset['role_code'];
        $roles = $db->select(<<<'SQL'
            SELECT id, code, slug, account_id, archetype, scope_ceiling
              FROM access.acc_roles
             WHERE is_system AND company_id IS NULL AND deleted_at IS NULL AND NOT is_archived
               AND (account_id = ?::uuid OR account_id IS NULL) AND azguard_panel = 'crm'
               AND cloned_from_role_id IS NULL AND required_app_slot IS NULL
               AND (code IN (?, ?) OR archetype = ?)
             ORDER BY id FOR UPDATE NOWAIT
            SQL, [$accountId, $code, $archetype, $archetype], false);
        if (count($roles) !== 1) {
            throw new RuntimeException('Missing or ambiguous Department system role.');
        }
        $role = $roles[0];
        if ($role->account_id !== $accountId) {
            // Binding a previously invisible role could activate unrelated assignments or ACLs.
            throw new RuntimeException('Unbound Department role requires a separate identity audit.');
        }
        $lineages = $db->select(<<<'SQL'
            SELECT account_id, role_id, preset_key, customized_keys, last_synced_hash
              FROM access.acc_role_preset_lineage
             WHERE role_id = ?::uuid OR (account_id = ?::uuid AND preset_key = ?)
            SQL, [$role->id, $accountId, $presetKey], false);
        $lineage = $lineages[0] ?? null;
        $allowedHashes = self::SOURCE_LINEAGE[$presetKey];
        if ($keys === self::MEMBER_KEYS) {
            $allowedHashes[] = self::ROLE_VIEW_LINEAGE[$presetKey];
        }
        if (count($lineages) > 1 || ($lineage !== null && ($lineage->account_id !== $accountId
            || $lineage->role_id !== $role->id || $lineage->preset_key !== $presetKey
            || !in_array($lineage->last_synced_hash, $allowedHashes, true)))) {
            throw new RuntimeException('Conflicting Department preset lineage.');
        }
        $customized = json_decode($lineage->customized_keys ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $provisioned = $role->code === $code && $role->archetype === $archetype;
        $synchronized = $role->code === $archetype && $lineage !== null
            && ($role->archetype === null || $role->archetype === $archetype);
        if ((!$provisioned && !$synchronized) || $role->slug !== $role->code || $role->scope_ceiling !== $preset['scope_ceiling']
            || !array_is_list($customized) || array_filter($customized, 'is_string') !== $customized) {
            throw new RuntimeException('Unverified Department role identity.');
        }

        $existing = $db->select(<<<'SQL'
            SELECT permission_key, account_id FROM access.acc_role_permissions
             WHERE role_id = ?::uuid ORDER BY permission_key FOR UPDATE NOWAIT
            SQL, [$role->id], false);
        if (array_any($existing, static fn (object $row): bool => $row->account_id !== null && $row->account_id !== $accountId)) {
            throw new RuntimeException('Foreign grant on a Department role.');
        }

        // Include hidden legacy rows (including NULL-account deny) in the exclusion set.
        $excluded = array_fill_keys([...$customized, ...array_column($existing, 'permission_key')], true);
        foreach ($keys as $key) {
            if (isset($excluded[$key]) || !isset($preset['grants'][$key])) {
                continue;
            }

            [, $entity, $action] = explode('.', $key);
            $grant = $preset['grants'][$key];
            $policy = json_encode($grant['field_policy'], JSON_THROW_ON_ERROR);
            $db->insert(<<<'SQL'
                INSERT INTO access.acc_role_permissions
                    (account_id, role_id, module_key, entity_key, action, permission_key, effect, data_scope, field_policy_json, fls_overrides)
                VALUES (?::uuid, ?::uuid, 'org', ?, ?, ?, 'allow', ?, ?::jsonb, ?::jsonb)
                SQL, [$accountId, $role->id, $entity, $action, $key, $grant['data_scope'], $policy, $policy]);
        }

        return $provisioned;
    }
}
