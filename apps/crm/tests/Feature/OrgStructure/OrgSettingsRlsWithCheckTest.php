<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Problem\DomainProblem;
use Closure;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Organization\Application\OrgSettingsCascadeService;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Infrastructure\Cache\TenantRedisSettingsCache;
use FlexCrm\Modules\Organization\Infrastructure\Security\SodiumSettingsCipher;
use FlexCrm\Modules\Organization\Infrastructure\Settings\ConfigSettingManifestDefaults;
use FlexCrm\Modules\Organization\Infrastructure\UuidV7Generator;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PDO;
use PDOException;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $roots = [
        'FlexCrm\Modules\Organization\\' => dirname(__DIR__, 5).'/modules/crm/Organization/src/',
        'FlexCrm\\Modules\\Provisioning\\' => dirname(__DIR__, 5).'/modules/central/Provisioning/src/',
        'FlexCrm\\DbVerify\\' => dirname(__DIR__, 5).'/tools/db-verify/src/',
    ];
    foreach ($roots as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $file = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
});

final class OrgSettingsRlsWithCheckTest extends TestCase
{
    #[Group('unit')]
    public function test_cascade_precedence_aead_encryption_aad_binding_and_local_cache_without_cp_queries(): void
    {
        $accountId = '0194f3a0-0001-7000-8000-000000000010';
        $companyId = '0194f3a0-0001-7000-8000-000000000011';
        $userId = '0194f3a0-0001-7000-8000-000000000012';
        $otherUserId = '0194f3a0-0001-7000-8000-000000000013';
        $ctx = new OrgActorContext($accountId, $companyId, 'holding_all', $userId);
        $tx = new class($accountId, $companyId, $userId) implements OrgTransaction {
            public bool $outerTransaction = false;

            /** @var list<callable> */
            public array $afterCommit = [];

            public function __construct(private string $accountId, private string $companyId, public string $actorId) {}

            public function run(callable $fn): mixed
            {
                $result = $fn();
                if (!$this->outerTransaction) {
                    foreach ($this->afterCommit as $callback) {
                        $callback();
                    }
                    $this->afterCommit = [];
                }

                return $result;
            }

            public function isActive(): bool
            {
                return $this->outerTransaction;
            }

            public function afterCommit(callable $fn): void
            {
                $this->afterCommit[] = $fn;
            }

            public function scope(): ScopeContext
            {
                return new ScopeContext(
                    'flexcrm', $this->accountId, 'test', $this->companyId, ScopeMode::HoldingAll, [$this->companyId],
                    $this->actorId, null, SchemaSearchPath::from(['org', 'ext', 'pg_temp']), scopeGucNoun: 'company',
                );
            }

            public function acquireAdvisoryXactLock(string $lockKey): bool
            {
                return true;
            }
        };

        $repo = new class implements OrgSettingsRepository {
            /** @var array<string, array{value: mixed, is_sensitive: bool}> */
            public array $rows = [];

            public int $queries = 0;

            public function upsert(string $id, string $scopeLevel, ?string $companyId, ?string $userId, string $settingKey, mixed $storedValue, bool $isSensitive, ?string $updatedBy): void
            {
                $k = $scopeLevel.':'.($companyId ?? '').':'.($userId ?? '').':'.$settingKey;
                $this->rows[$k] = ['value' => $storedValue, 'is_sensitive' => $isSensitive];
            }

            public function findCascadeEntries(string $settingKey, ?string $companyId, ?string $userId): array
            {
                $this->queries++;

                return [
                    'user' => $companyId !== null && $userId !== null ? ($this->rows['user:'.$companyId.':'.$userId.':'.$settingKey] ?? null) : null,
                    'company' => $companyId !== null ? ($this->rows['company:'.$companyId.'::'.$settingKey] ?? null) : null,
                    'account' => $this->rows['account:::'.$settingKey] ?? null,
                ];
            }
        };

        $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $cipher = new SodiumSettingsCipher(['k1' => $key], 'k1');
        $inMemoryCache = new class implements CacheRepository {
            /** @var array<string, mixed> */
            public array $items = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->items[$key] ?? $default;
            }

            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
            {
                $this->items[$key] = $value;
                return true;
            }

            public function delete(string $key): bool
            {
                unset($this->items[$key]);
                return true;
            }

            public function clear(): bool
            {
                $this->items = [];
                return true;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return [];
            }

            public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
            {
                return true;
            }

            public function deleteMultiple(iterable $keys): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return array_key_exists($key, $this->items);
            }

            public function pull($key, $default = null): mixed
            {
                $val = $this->get((string) $key, $default);
                $this->forget($key);
                return $val;
            }

            public function put($key, $value, $ttl = null): bool
            {
                return $this->set((string) $key, $value);
            }

            public function add($key, $value, $ttl = null): bool
            {
                if ($this->has((string) $key)) {
                    return false;
                }
                return $this->put($key, $value, $ttl);
            }

            public function increment($key, $value = 1): int|bool
            {
                return false;
            }

            public function decrement($key, $value = 1): int|bool
            {
                return false;
            }

            public function forever($key, $value): bool
            {
                return $this->put($key, $value);
            }

            public function remember($key, $ttl, Closure $callback): mixed
            {
                return $callback();
            }

            public function sear($key, Closure $callback): mixed
            {
                return $callback();
            }

            public function rememberForever($key, Closure $callback): mixed
            {
                return $callback();
            }

            public function touch($key, $ttl): bool
            {
                return $this->has((string) $key);
            }

            public function forget($key): bool
            {
                return $this->delete((string) $key);
            }

            public function getStore(): Store
            {
                throw new RuntimeException('Not used.');
            }
        };
        $cache = new TenantRedisSettingsCache($inMemoryCache);
        $defaults = new ConfigSettingManifestDefaults(['locale' => 'ru', 'theme' => 'light']);
        $service = new OrgSettingsCascadeService($tx, $repo, $cipher, $cache, $defaults, new UuidV7Generator());

        // Manifest fallback + cache hit on repeat
        self::assertSame('ru', $service->resolveLocale($accountId, $companyId, $userId));
        self::assertSame('ru', $service->resolveLocale($accountId, $companyId, $userId));
        self::assertSame(1, $repo->queries);

        // Account -> Company -> User precedence
        $service->setSetting($ctx, 'account', 'locale', 'en');
        self::assertSame('en', $service->resolveLocale($accountId, $companyId, $userId));
        $service->setSetting($ctx, 'company', 'locale', 'kk', $companyId);
        self::assertSame('kk', $service->resolveLocale($accountId, $companyId, $userId));
        $service->setSetting($ctx, 'user', 'locale', 'uz', $companyId, $userId);
        $resolved = $service->resolve($accountId, 'locale', $companyId, $userId);
        self::assertNotNull($resolved);
        self::assertSame('uz', $resolved->value);
        self::assertSame('user', $resolved->resolvedFromScope);

        $tx->actorId = $otherUserId;
        $queries = $repo->queries;
        try {
            $service->resolveLocale($accountId, $companyId, $userId);
            self::fail('A different actor cannot read the cached user setting.');
        } catch (DomainProblem) {
            self::assertSame($queries, $repo->queries);
        }
        $tx->actorId = $userId;

        $committedRows = $repo->rows;
        $committedCache = $inMemoryCache->items;
        $tx->outerTransaction = true;
        $service->setSetting($ctx, 'user', 'locale', 'fr', $companyId, $userId);
        self::assertSame('fr', $service->resolveLocale($accountId, $companyId, $userId));
        self::assertSame($committedCache, $inMemoryCache->items);
        self::assertCount(1, $tx->afterCommit);
        $tx->afterCommit = [];
        $tx->outerTransaction = false;
        $repo->rows = $committedRows;
        self::assertSame('uz', $service->resolveLocale($accountId, $companyId, $userId));

        // Sensitive setting AEAD encryption + AAD transplant rejection
        $service->setSetting($ctx, 'user', 'smtp.password', ['token' => 's3cr3t'], $companyId, $userId, isSensitive: true);
        $stored = $repo->rows['user:'.$companyId.':'.$userId.':smtp.password']['value'];
        self::assertIsArray($stored);
        self::assertSame('xchacha20poly1305-ietf-v1', $stored['_aead']);
        self::assertArrayNotHasKey('token', $stored);

        $decrypted = $service->resolve($accountId, 'smtp.password', $companyId, $userId);
        self::assertNotNull($decrypted);
        self::assertTrue($decrypted->isSensitive);
        self::assertSame(['token' => 's3cr3t'], $decrypted->value);
        self::assertStringNotContainsString('s3cr3t', serialize($inMemoryCache->items));

        $this->expectException(DomainProblem::class);
        $cipher->decrypt($stored, $accountId, 'user', $companyId, $otherUserId, 'smtp.password');
    }

    #[Group('unit')]
    public function test_service_provider_is_at_most_80_lines_and_performs_zero_io(): void
    {
        $providerPath = dirname(__DIR__, 5).'/modules/crm/Organization/src/Infrastructure/OrgStructureServiceProvider.php';
        $lines = file($providerPath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertLessThanOrEqual(80, count($lines));
        self::assertSame(0, preg_match('/\b(?:DB|Http|Redis|Storage)::|->(?:getPdo|connect)\s*\(/', implode("\n", $lines)));
    }

    #[Group('pg-integration')]
    public function test_rls_with_check_cross_user_spoof_cross_company_force_rls_and_entitlement_cache_deny(): void
    {
        $this->withOrgDatabase(function (Connection $adminDb, Closure $connectRole): void {
            $accountId = UuidV7::generate();
            $companyA = UuidV7::generate();
            $companyB = UuidV7::generate();
            $userA = UuidV7::generate();
            $userB = UuidV7::generate();
            $roleId = UuidV7::generate();

            $adminDb->transaction(static function () use ($adminDb, $companyA, $companyB, $userA, $userB, $roleId): void {
                $adminDb->unprepared('SET LOCAL ROLE crm_core_maintenance');
                $adminDb->selectOne("SELECT pg_catalog.set_config('flexcrm.company_mode', 'system', true)");
                $adminDb->insert("INSERT INTO org.org_users (id, email, full_name) VALUES (?, 'a@acme.ru', 'User A')", [$userA]);
                $adminDb->insert("INSERT INTO org.org_users (id, email, full_name) VALUES (?, 'b@acme.ru', 'User B')", [$userB]);

                $lA = OrgIdentifier::companyLabel($companyA);
                $lB = OrgIdentifier::companyLabel($companyB);
                $adminDb->insert(
                    "INSERT INTO org.org_companies (id, parent_company_id, label, path, kind, name, is_holding_root, is_primary)
                     VALUES (?, NULL, ?, ?::ext.ltree, 'holding_root', 'Company A', true, true)",
                    [$companyA, $lA, $lA],
                );
                $adminDb->insert(
                    "INSERT INTO org.org_companies (id, parent_company_id, label, path, kind, name, is_holding_root, is_primary)
                     VALUES (?, ?, ?, ?::ext.ltree, 'legal_entity', 'Company B', false, false)",
                    [$companyB, $companyA, $lB, $lA.'.'.$lB],
                );
                $adminDb->insert('INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?, ?, true)', [$companyA, $userA]);
                $adminDb->insert('INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?, ?, true)', [$companyB, $userB]);

                // Seed Company B data under system mode
                $deptB = UuidV7::generate();
                $adminDb->insert(
                    "INSERT INTO org.org_departments (id, company_id, parent_id, label, path, name)
                     VALUES (?, ?, NULL, ?, ?::ext.ltree, 'Dept B')",
                    [$deptB, $companyB, OrgIdentifier::departmentLabel($deptB), OrgIdentifier::departmentLabel($deptB)],
                );
                $adminDb->insert(
                    "INSERT INTO org.org_department_members (company_id, department_id, user_id, role, is_primary)
                     VALUES (?, ?, ?, 'head', true)",
                    [$companyB, $deptB, $userB],
                );
                $adminDb->insert(
                    "INSERT INTO org.org_invitations (company_id, delivery_email, token_hash, intended_role_id, invited_by_user_id, expires_at)
                     VALUES (?, 'secret-b@acme.ru', decode(?, 'hex'), ?, ?, clock_timestamp() + interval '1 day')",
                    [$companyB, bin2hex(random_bytes(32)), $roleId, $userB],
                );
                $adminDb->insert(
                    "INSERT INTO org.org_settings (scope_level, company_id, user_id, setting_key, value_json)
                     VALUES ('company', ?, NULL, 'locale', '\"en\"'::jsonb)",
                    [$companyB],
                );
                $adminDb->insert(
                    "INSERT INTO org.org_settings (scope_level, company_id, user_id, setting_key, value_json)
                     VALUES ('user', ?, ?, 'theme', '\"dark\"'::jsonb)",
                    [$companyA, $userA],
                );
            });

            $runtimePdo = $connectRole('crm_core_runtime');
            $migratorPdo = $connectRole('crm_core_migrator');
            $runSession = static function (PDO $pdo, string $company, string $mode, string $actor, Closure $fn) use ($accountId, $roleId, $runtimePdo): void {
                // Only runtime can invoke the visibility resolver. Exercise owner RLS with that same verified scope.
                $runtimePdo->beginTransaction();
                try {
                    $runtimePdo->prepare("SELECT pg_catalog.set_config('flexcrm.actor_id', ?, true)")->execute([$actor]);
                    $scope = $runtimePdo->prepare('SELECT org.resolve_visible_companies(?, ?, ?)::text');
                    $scope->execute([$actor, $company, $mode]);
                    $visible = $scope->fetchColumn();
                    self::assertSame('{'.$company.'}', $visible);
                } finally {
                    $runtimePdo->rollBack();
                }

                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare(<<<'SQL'
                        SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                               pg_catalog.set_config('flexcrm.company_id', ?, true),
                               pg_catalog.set_config('flexcrm.company_mode', ?, true),
                               pg_catalog.set_config('flexcrm.actor_id', ?, true),
                               pg_catalog.set_config('flexcrm.active_role_id', ?, true),
                               pg_catalog.set_config('flexcrm.active_role_slug', 'manager', true),
                               pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)
                        SQL);
                    $stmt->execute([$accountId, $company, $mode, $actor, $roleId, $visible]);
                    $fn($pdo);
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            };

            // 1. Fail-closed resolve_visible_companies when actor_id GUC is NULL or mismatched
            $runtimePdo->beginTransaction();
            $runtimePdo->exec("SELECT pg_catalog.set_config('flexcrm.actor_id', '', true)");
            $resNull = $runtimePdo->query("SELECT org.resolve_visible_companies('{$userA}'::uuid, '{$companyA}'::uuid, 'scoped')::text")->fetchColumn();
            self::assertSame('{}', $resNull);
            $resMismatch = $runtimePdo->query("SELECT org.resolve_visible_companies('{$userB}'::uuid, '{$companyB}'::uuid, 'scoped')::text")->fetchColumn();
            self::assertSame('{}', $resMismatch);
            $runtimePdo->rollBack();

            // 2. Cross-user spoof negative on org_settings (User A attempting INSERT and UPDATE for User B in Company A)
            $readSettings = static fn (): array => $adminDb->getPdo()->query(<<<'SQL'
                SELECT id, company_id, user_id, setting_key, value_json::text AS value
                  FROM org.settings
                 WHERE scope_level = 'user' AND setting_key IN ('theme', 'spoof')
                 ORDER BY id
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            $seed = $readSettings();
            self::assertCount(1, $seed);
            self::assertSame($companyA, $seed[0]['company_id']);
            self::assertSame($userA, $seed[0]['user_id']);
            self::assertSame('theme', $seed[0]['setting_key']);
            self::assertSame('"dark"', $seed[0]['value']);
            foreach ([$runtimePdo, $migratorPdo] as $idx => $pdo) {
                $isOwner = $idx === 1;
                $runSession($pdo, $companyA, 'scoped', $userA, function (PDO $p) use ($isOwner, $companyA, $userA, $userB): void {
                    if ($isOwner) {
                        $p->exec('SET LOCAL ROLE crm_core_owner');
                    }

                    $access = $p->query(<<<'SQL'
                        SELECT current_user AS login, relowner::regrole::text AS owner,
                               relrowsecurity, relforcerowsecurity, pg_catalog.row_security_active(oid) AS active
                          FROM pg_catalog.pg_class WHERE oid = 'org.settings'::regclass
                        SQL)->fetch(PDO::FETCH_ASSOC);
                    self::assertSame([
                        'login' => $isOwner ? 'crm_core_owner' : 'crm_core_runtime',
                        'owner' => 'crm_core_owner', 'relrowsecurity' => true, 'relforcerowsecurity' => true, 'active' => true,
                    ], $access);

                    // Cross-user INSERT must fail 42501
                    $p->exec('SAVEPOINT sp_ins');
                    try {
                        $ins = $p->prepare("INSERT INTO org.org_settings (scope_level, company_id, user_id, setting_key, value_json) VALUES ('user', ?, ?, 'spoof', '\"x\"'::jsonb)");
                        $ins->execute([$companyA, $userB]);
                        self::fail('Expected 42501 on cross-user org_settings INSERT.');
                    } catch (PDOException $e) {
                        self::assertSame('42501', (string) $e->getCode());
                        $p->exec('ROLLBACK TO SAVEPOINT sp_ins');
                    }

                    $own = $p->prepare(<<<'SQL'
                        SELECT count(*) FROM org.org_settings
                         WHERE scope_level = 'user' AND company_id = ? AND user_id = ?
                           AND setting_key = 'theme' AND value_json = '"dark"'::jsonb
                        SQL);
                    $own->execute([$companyA, $userA]);
                    self::assertSame($isOwner ? 0 : 1, $own->fetchColumn());

                    $update = $p->prepare(<<<'SQL'
                        UPDATE org.org_settings SET user_id = ?
                         WHERE scope_level = 'user' AND company_id = ? AND user_id = ? AND setting_key = 'theme'
                        SQL);
                    if ($isOwner) {
                        // FORCE RLS hides the target row from the owner.
                        self::assertTrue($update->execute([$userB, $companyA, $userA]));
                        self::assertSame(0, $update->rowCount());
                    } else {
                        $p->exec('SAVEPOINT sp_upd');
                        try {
                            $update->execute([$userB, $companyA, $userA]);
                            self::fail('Expected 42501 on cross-user org_settings UPDATE WITH CHECK.');
                        } catch (PDOException $e) {
                            self::assertSame('42501', (string) $e->getCode());
                            $p->exec('ROLLBACK TO SAVEPOINT sp_upd');
                        }
                    }
                });
                self::assertSame($seed, $readSettings());
            }

            // 3. Cross-company negative across org_departments, org_department_members, org_invitations, org_settings
            //    under BOTH crm_core_runtime AND crm_core_owner (proving FORCE RLS)
            foreach ([$runtimePdo, $migratorPdo] as $idx => $pdo) {
                $isOwner = $idx === 1;
                $runSession($pdo, $companyA, 'scoped', $userA, function (PDO $p) use ($isOwner, $companyB, $userB, $roleId): void {
                    if ($isOwner) {
                        $p->exec('SET LOCAL ROLE crm_core_owner');
                    }

                    foreach (['org_departments', 'org_department_members', 'org_invitations', 'org_settings'] as $tbl) {
                        $stmt = $p->prepare("SELECT count(*) FROM org.{$tbl} WHERE company_id = ?");
                        $stmt->execute([$companyB]);
                        self::assertSame(0, (int) $stmt->fetchColumn(), "CompanyA session leaked rows from CompanyB in org.{$tbl}");
                    }

                    // Cross-company INSERT fails 42501
                    $p->exec('SAVEPOINT sp_cross');
                    try {
                        $deptId = UuidV7::generate();
                        $lbl = OrgIdentifier::departmentLabel($deptId);
                        $ins = $p->prepare("INSERT INTO org.org_departments (id, company_id, label, path, name) VALUES (?, ?, ?, ?::ext.ltree, 'Intruder')");
                        $ins->execute([$deptId, $companyB, $lbl, $lbl]);
                        self::fail('Expected 42501 on cross-company INSERT.');
                    } catch (PDOException $e) {
                        self::assertSame('42501', (string) $e->getCode());
                        $p->exec('ROLLBACK TO SAVEPOINT sp_cross');
                    }

                    // Cross-company invitation INSERT fails 42501
                    $p->exec('SAVEPOINT sp_inv');
                    try {
                        $inv = $p->prepare("INSERT INTO org.org_invitations (company_id, delivery_email, token_hash, intended_role_id, invited_by_user_id, expires_at) VALUES (?, 'x@y.z', decode(?, 'hex'), ?, ?, clock_timestamp() + interval '1 day')");
                        $inv->execute([$companyB, bin2hex(random_bytes(32)), $roleId, $userB]);
                        self::fail('Expected 42501 on cross-company org_invitations INSERT.');
                    } catch (PDOException $e) {
                        self::assertSame('42501', (string) $e->getCode());
                        $p->exec('ROLLBACK TO SAVEPOINT sp_inv');
                    }
                });
            }

            // 4. crm_core_runtime write deny on org_entitlement_cache fails SQLSTATE 42501
            $runtimePdo->beginTransaction();
            try {
                $runtimePdo->prepare(
                    "INSERT INTO org.org_entitlement_cache (id, account_id, policy_epoch, base_plan_version, org_mode, payload_json, payload_jcs, key_id, ed25519_sig, issued_at, expires_at, stale_until)
                     VALUES (1, ?, 1, 'v1', 'single', '{}'::jsonb, '{}', 'k1', ?, now(), now() + interval '1 hour', now() + interval '2 hours')",
                )->execute([$accountId, str_repeat('a', 128)]);
                self::fail('Expected 42501 when crm_core_runtime writes org_entitlement_cache.');
            } catch (PDOException $e) {
                self::assertSame('42501', (string) $e->getCode());
            } finally {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
            }
        });
    }

    /** @param Closure(Connection, Closure): void $test */
    private function withOrgDatabase(Closure $test): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $runId = $guard->runId();
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $maintDb = self::env('TEST_PGMAINTENANCE_DB');
        $dbaUser = self::env('TEST_PGUSERNAME');
        $dbaPass = getenv('TEST_PGPASSWORD') ?: '';
        $guard->assertEnvironmentAndHost($host);

        $catalog = (new PostgresAdmin($host, $port, $maintDb, $dbaUser, $dbaPass))->catalog();
        $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $dbName = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$runId;

        $connectRole = static function (?string $role = null) use ($host, $port, $dbName, $dbaUser, $dbaPass): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null ? $dbaPass : self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
            $pdo = new PDO(
                "pgsql:host={$host};port={$port};dbname={$dbName};connect_timeout=5",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_PERSISTENT => false, Pgsql::ATTR_DISABLE_PREPARES => true],
            );
            PostgresIdentity::verify($pdo, $dbName, $user);

            return $pdo;
        };

        $provisioner->create($dbName, 'flexcrm_test_'.$runId.'_tpl_v1');
        $app = null;
        try {
            $dbaPdo = $connectRole(null);
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $loginRole) {
                $passwords[$loginRole] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($loginRole));
            }
            (new ClusterRoleBootstrapper())->bootstrapClusterRoles($dbaPdo, $passwords);
            $dbaPdo->exec("GRANT CONNECT ON DATABASE \"{$dbName}\" TO crm_core_migrator, crm_core_runtime, crm_core_worker, crm_core_maintenance");
            $dbaPdo->exec("GRANT org_tree_reader TO \"{$dbaUser}\" WITH ADMIN OPTION");

            $cell = dirname(__DIR__, 3);
            $app = require $cell.'/bootstrap/app.php';
            try {
                $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            } finally {
                restore_error_handler();
                restore_exception_handler();
            }
            $config = $app->make('config');
            $baseConn = [
                'driver' => 'pgsql', 'url' => null, 'host' => $host, 'port' => $port, 'database' => $dbName,
                'charset' => 'utf8', 'prefix' => '', 'prefix_indexes' => true, 'sslmode' => 'prefer',
                'search_path' => 'org,access,integration,ext,pg_temp',
                'options' => [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false],
            ];
            $config->set('database.connections.tenant_bootstrap_admin', array_replace($baseConn, ['username' => $dbaUser, 'password' => $dbaPass]));
            $config->set('database.connections.tenant_direct', array_replace($baseConn, ['username' => 'crm_core_migrator', 'password' => $passwords['crm_core_migrator']]));
            $config->set('database.connections.pgsql', array_replace($baseConn, ['username' => $dbaUser, 'password' => $dbaPass]));

            self::assertSame(1, (int) $dbaPdo->query(
                "SELECT count(*) FROM meta.schema_migrations WHERE migration_id = 'crm:2026_01_01_000002_create_tenant_org_and_rls_helpers'",
            )->fetchColumn());

            $test($app->make('db')->connection('pgsql'), $connectRole);
        } finally {
            if ($app instanceof Application) {
                foreach (['pgsql', 'tenant_direct', 'tenant_bootstrap_admin'] as $c) {
                    $app->make('db')->purge($c);
                }
            }
            $provisioner->drop($dbName, $dbName);
        }
    }

    private static function env(string $name): string
    {
        $val = getenv($name);
        if (!is_string($val) || $val === '') {
            throw new RuntimeException("Required test environment variable missing: {$name}");
        }

        return $val;
    }
}
