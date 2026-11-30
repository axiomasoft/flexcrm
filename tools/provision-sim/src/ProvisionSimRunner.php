<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Executes live 12-state ProvisionAccountCommand sagas for P2.8 simulation presets,
 * promotes cloned DBs to acc_<16hex>_sim_<run_id>, writes COMMENT ON DATABASE + TestRunJournal,
 * and seeds L2/L3 organizational trees and shared H1-H4 actors.
 */
final class ProvisionSimRunner
{
    /** @var list<array{account_id: string, db_name: string}> */
    private array $tracked = [];

    private bool $completed = false;
    private bool $cleanupRegistered = false;
    private ?TestGuardConfig $guardConfig = null;
    private ?PostgresAdmin $admin = null;
    private ?TestRunJournal $journal = null;
    private ?Connection $cpDb = null;
    private string $runId = '';
    private string $host = '127.0.0.1';
    private string $port = '5432';

    public function __construct(
        private readonly string $rootPath,
        private readonly PresetRegistry $registry,
    ) {}

    /** @return array<string, mixed> */
    public function run(string $presetName, ?string $explicitProfile = null): array
    {
        if (!class_exists(ProvisioningWireCodec::class)) {
            require_once $this->rootPath.'/modules/control-plane/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php';
        }
        $profile = $this->registry->profile($explicitProfile);
        $preset = $this->registry->get($presetName, $profile);
        $this->guardConfig = TestGuardConfig::forPrefix('flexcrm');
        $this->runId = $this->guardConfig->runId();
        $this->completed = false;
        $this->tracked = [];

        $dbUser = DirectPdoRlsProbe::requireEnv('DB_USERNAME');
        if ($dbUser === 'postgres') {
            throw new RuntimeException('DB_USERNAME must never default to "postgres".');
        }
        $this->host = DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1');
        $this->port = DirectPdoRlsProbe::envOr('DB_PORT', '5432');
        $this->guardConfig->assertEnvironmentAndHost($this->host);

        $app = require $this->rootPath.'/apps/control-plane/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        TenantDatabaseCloner::registerWorker($app);
        $this->cpDb = $app->make('db')->connection('control_plane');
        $this->hydrateClusterConfig($app->make('config'));

        $maintUser = getenv('TEST_PGUSERNAME') ?: $dbUser;
        if ($maintUser === 'postgres') {
            throw new RuntimeException('TEST_PGUSERNAME must not default to "postgres".');
        }
        $maintPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');
        $maintDb = DirectPdoRlsProbe::requireEnv('TEST_PGMAINTENANCE_DB', 'DB_DATABASE');
        $this->admin = new PostgresAdmin($this->host, $this->port, $maintDb, $maintUser, $maintPass);
        $this->journal = new TestRunJournal($this->guardConfig);
        $this->registerCleanupHandlers();

        $handler = $app->make(ProvisionAccountHandler::class);
        $watchdog = $app->make(SagaWatchdogService::class);
        $provisioned = $accountsByKey = [];

        try {
            foreach ($preset['accounts'] as $spec) {
                $record = $this->provisionOneAccount($preset, $spec, $handler, $watchdog);
                $provisioned[] = $record;
                $accountsByKey[(string) $spec['account_key']] = $record;
            }
            $sharedActors = $this->seedSharedActors($preset['shared_actors'], $accountsByKey);
            $this->completed = true;

            return ['ok' => true, 'preset' => $presetName, 'profile' => $profile, 'funding_mode' => $preset['funding_mode'], 'run_id' => $this->runId, 'accounts' => $provisioned, 'shared_actors' => $sharedActors];
        } catch (Throwable $e) {
            $this->rollbackTracked();
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function provisionOneAccount(array $preset, array $spec, ProvisionAccountHandler $handler, SagaWatchdogService $watchdog): array
    {
        $operationId = UuidV7::generate();
        $suffix = substr(bin2hex(random_bytes(3)), 0, 6);
        $signupKey = sprintf('sim:%s:%s:%s:%s', $preset['name'], $spec['account_key'], $this->runId, $suffix);
        $payload = $this->registry->buildCommandPayload($preset, $spec, $operationId, $signupKey, $this->runId.'-'.$suffix, true);

        $command = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($payload, JSON_THROW_ON_ERROR)));
        $receipt = $handler->admit($command, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');

        for ($tick = 0; $tick < 32 && $receipt->status !== 'active'; ++$tick) {
            $watchdog->tick(16, $receipt->accountId);
            $receipt = $handler->status($receipt->accountId);
            if ($receipt->status === 'failed') {
                throw new RuntimeException(sprintf('Provisioning saga failed for "%s": %s', $receipt->accountId, $receipt->errorCode ?? 'unknown'));
            }
        }
        if ($receipt->status !== 'active' || $receipt->databaseName === null) {
            throw new RuntimeException(sprintf('Provisioning saga stalled for "%s" (status=%s).', $receipt->accountId, $receipt->status));
        }

        $simDb = sprintf('acc_%s_sim_%s', substr(str_replace('-', '', $receipt->accountId), 0, 16), $this->runId);
        if (preg_match($this->guardConfig->databasePattern('account'), $simDb) !== 1) {
            throw new RuntimeException(sprintf('Generated database name "%s" violates TestGuardConfig.', $simDb));
        }
        $this->promoteDatabaseToSim($receipt->accountId, $receipt->databaseName, $simDb);
        $this->tracked[] = ['account_id' => $receipt->accountId, 'db_name' => $simDb];
        $topology = $this->seedAccountTopology($receipt->accountId, $simDb, $spec);

        return ['account_key' => $spec['account_key'], 'account_id' => $receipt->accountId, 'db_name' => $simDb, 'cloned_route_db_name' => $receipt->databaseName, 'incarnation' => $receipt->incarnation, 'operation_id' => $operationId, 'signup_key' => $signupKey] + $topology;
    }

    private function promoteDatabaseToSim(string $accountId, string $clonedDb, string $simDb): void
    {
        $pdo = $this->admin->catalog()->connection();
        $pdo->prepare('SELECT pg_catalog.pg_terminate_backend(pid) FROM pg_catalog.pg_stat_activity WHERE datname = ? AND pid <> pg_catalog.pg_backend_pid()')->execute([$clonedDb]);
        $qFrom = '"'.str_replace('"', '""', $clonedDb).'"';
        $qTo = '"'.str_replace('"', '""', $simDb).'"';
        $pdo->exec("ALTER DATABASE {$qFrom} RENAME TO {$qTo}");
        $pdo->exec("COMMENT ON DATABASE {$qTo} IS ".$pdo->quote($this->guardConfig->ownershipTag($this->runId, 'account', getmypid() ?: 1)));

        $oidStmt = $pdo->prepare('SELECT oid FROM pg_catalog.pg_database WHERE datname = ?');
        $oidStmt->execute([$simDb]);
        $oid = (int) $oidStmt->fetchColumn();
        if ($oid <= 0) {
            throw new RuntimeException(sprintf('Unable to resolve pg_database OID for "%s".', $simDb));
        }
        $this->journal->append($this->runId, $simDb, $oid, getmypid() ?: 1, $this->host);

        $cpDb = $this->cpDb;
        $cpDb->transaction(static function () use ($cpDb, $accountId, $simDb): void {
            $cpDb->table('provisioning.tenant_pg_resources')->where('account_id', $accountId)->update(['database_name' => $simDb]);
            $cpDb->table('provisioning.cp_provisioning_sagas')->where('account_id', $accountId)->update(['database_name' => $simDb]);
            $cpDb->table('provisioning.tenant_pg_route_catalog')->where('account_id', $accountId)->update(['database_name' => $simDb]);
        });
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{owner_identity_id: string, company_ids: array<string, string>, department_ids: array<string, string>, member_ids: array<string, string>}
     */
    private function seedAccountTopology(string $accountId, string $simDb, array $spec): array
    {
        $ownerId = (string) ($this->cpDb->table('provisioning.cp_accounts')->where('id', $accountId)->value('owner_identity_id') ?? '');
        if ($ownerId === '') {
            throw new RuntimeException(sprintf('Missing owner_identity_id for "%s".', $accountId));
        }
        $companyMap = $deptMap = [];
        $memberMap = ['owner' => $ownerId];
        $resolvedMembers = [];
        foreach ($spec['members'] as $member) {
            $id = $this->ensureIdentity((string) $member['email'], (string) $member['full_name'], null);
            $this->ensureMembership($id, $accountId);
            $resolvedMembers[] = $member + ['identity_id' => $id];
            $memberMap[(string) $member['key']] = $id;
        }

        $pdo = $this->openTenantOwnerPdo($simDb);
        $this->inTenantTx($pdo, $accountId, $ownerId, function () use ($pdo, $spec, $ownerId, $resolvedMembers, &$companyMap, &$deptMap): void {
            $companies = $pdo->query('SELECT id, name FROM org.org_companies WHERE deleted_at IS NULL ORDER BY is_primary DESC, created_at ASC')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($spec['initial_companies'] as $idx => $comp) {
                $companyId = null;
                foreach ($companies as $row) {
                    if (($row['name'] ?? null) === $comp['name']) {
                        $companyId = (string) $row['id'];
                        break;
                    }
                }
                $companyId ??= isset($companies[$idx]['id']) ? (string) $companies[$idx]['id'] : throw new RuntimeException('Seeded company missing.');
                $companyMap[(string) $comp['code']] = $companyId;
                $pdo->prepare("INSERT INTO org.org_settings (id, scope_level, company_id, setting_key, value_json, is_sensitive, updated_by, updated_at) VALUES (?::uuid, 'company', ?::uuid, 'sim.company_code', ?::jsonb, false, ?::uuid, clock_timestamp()) ON CONFLICT DO NOTHING")
                    ->execute([UuidV7::generate(), $companyId, json_encode(['code' => $comp['code']], JSON_THROW_ON_ERROR), $ownerId]);
            }
            $deptMap = $this->seedDepartments($pdo, $spec['departments'], $companyMap, $ownerId);
            foreach ($resolvedMembers as $member) {
                $this->insertTenantMember($pdo, $member, $companyMap, $deptMap);
            }
            $pdo->exec('ANALYZE org.org_companies; ANALYZE org.org_departments; ANALYZE org.org_company_members; ANALYZE org.org_department_members; ANALYZE org.org_settings;');
        });

        return ['owner_identity_id' => $ownerId, 'company_ids' => $companyMap, 'department_ids' => $deptMap, 'member_ids' => $memberMap];
    }

    /** @param list<array<string, mixed>> $departments @param array<string, string> $companyMap @return array<string, string> */
    private function seedDepartments(PDO $pdo, array $departments, array $companyMap, string $ownerId): array
    {
        $roots = $deptMap = $paths = [];
        foreach ($pdo->query("SELECT id, company_id, path::text AS path FROM org.org_departments WHERE code = 'root' AND deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roots[(string) $row['company_id']] = ['id' => (string) $row['id'], 'path' => (string) $row['path']];
        }
        foreach ($departments as $dept) {
            $companyId = $companyMap[(string) $dept['company_code']];
            $parent = $dept['parent_code'];
            if ($parent === null && isset($roots[$companyId])) {
                $id = $roots[$companyId]['id'];
                $paths[(string) $dept['code']] = $roots[$companyId]['path'];
                $deptMap[(string) $dept['code']] = $id;
                $pdo->prepare('UPDATE org.org_departments SET name = ?, code = ?, sort_order = ? WHERE id = ?::uuid')->execute([$dept['name'], $dept['code'], (int) $dept['sort_order'], $id]);
                unset($roots[$companyId]);
                continue;
            }
            $id = UuidV7::generate();
            $label = 'd_'.str_replace('-', '', $id);
            $parentId = $parent !== null ? $deptMap[(string) $parent] : null;
            $path = $parent !== null ? $paths[(string) $parent].'.'.$label : $label;
            $pdo->prepare('INSERT INTO org.org_departments (id, company_id, parent_id, label, path, name, code, head_user_id, sort_order) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::ext.ltree, ?, ?, ?::uuid, ?)')
                ->execute([$id, $companyId, $parentId, $label, $path, $dept['name'], $dept['code'], $ownerId, (int) $dept['sort_order']]);
            $deptMap[(string) $dept['code']] = $id;
            $paths[(string) $dept['code']] = $path;
        }

        return $deptMap;
    }

    /** @param list<array<string, mixed>> $sharedActors @param array<string, array<string, mixed>> $accountsByKey @return array<string, array<string, mixed>> */
    private function seedSharedActors(array $sharedActors, array $accountsByKey): array
    {
        $seeded = [];
        foreach ($sharedActors as $actor) {
            $identityId = $this->ensureIdentity((string) $actor['email'], (string) $actor['full_name'], $actor['phone'] ?? null);
            $memberships = [];
            foreach ($actor['memberships'] as $accountKey => $spec) {
                if (!isset($accountsByKey[$accountKey])) {
                    continue;
                }
                $acc = $accountsByKey[$accountKey];
                $companyId = $acc['company_ids'][(string) $spec['company_code']];
                $deptId = $acc['department_ids'][(string) $spec['department_code']];
                $this->ensureMembership($identityId, (string) $acc['account_id'], $companyId);
                $pdo = $this->openTenantOwnerPdo((string) $acc['db_name']);
                $this->inTenantTx($pdo, (string) $acc['account_id'], $identityId, function () use ($pdo, $actor, $identityId, $spec, $acc, $companyId): void {
                    $this->insertTenantMember($pdo, ['identity_id' => $identityId, 'email' => $actor['email'], 'full_name' => $actor['full_name']] + $spec, $acc['company_ids'], $acc['department_ids']);
                    $pdo->prepare("INSERT INTO org.org_settings (id, scope_level, company_id, user_id, setting_key, value_json, is_sensitive, updated_by, updated_at) VALUES (?::uuid, 'user', ?::uuid, ?::uuid, 'sim.account_role', ?::jsonb, false, ?::uuid, clock_timestamp()) ON CONFLICT DO NOTHING")
                        ->execute([UuidV7::generate(), $companyId, $identityId, json_encode(['role_code' => $spec['company_role']], JSON_THROW_ON_ERROR), $identityId]);
                });
                $memberships[$accountKey] = ['account_id' => $acc['account_id'], 'db_name' => $acc['db_name'], 'company_id' => $companyId, 'department_id' => $deptId, 'company_role' => $spec['company_role']];
            }
            $seeded[(string) $actor['key']] = ['identity_id' => $identityId, 'email' => $actor['email'], 'memberships' => $memberships];
        }

        return $seeded;
    }

    /** @param array<string, mixed> $member @param array<string, string> $companyMap @param array<string, string> $deptMap */
    private function insertTenantMember(PDO $pdo, array $member, array $companyMap, array $deptMap): void
    {
        $userId = (string) $member['identity_id'];
        $companyId = $companyMap[(string) $member['company_code']];
        $pdo->prepare("INSERT INTO org.org_users (id, email, full_name, locale, timezone, is_company_owner) VALUES (?::uuid, ?, ?, 'ru-RU', 'Europe/Moscow', false) ON CONFLICT (id) DO NOTHING")
            ->execute([$userId, $member['email'], $member['full_name']]);
        foreach (array_values(array_unique(array_merge([$member['company_code']], $member['extra_companies'] ?? []))) as $idx => $code) {
            if (isset($companyMap[$code])) {
                $pdo->prepare('INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?::uuid, ?::uuid, ?::boolean) ON CONFLICT DO NOTHING')
                    ->execute([$companyMap[$code], $userId, $idx === 0 ? 'true' : 'false']);
            }
        }
        $pdo->prepare('INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, true) ON CONFLICT DO NOTHING')
            ->execute([UuidV7::generate(), $companyId, $deptMap[(string) $member['department_code']], $userId, $member['dept_role']]);
    }

    private function inTenantTx(PDO $pdo, string $accountId, string $actorId, callable $fn): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', '', true), pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'system', true), pg_catalog.set_config('flexcrm.visible_company_ids', '{}', true)")->execute([$accountId, $actorId]);
            $fn();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function ensureIdentity(string $email, string $fullName, ?string $phone): string
    {
        $cpDb = $this->cpDb;

        return $cpDb->transaction(static function () use ($cpDb, $email, $fullName, $phone): string {
            $id = $cpDb->table('identity.cp_identities')->whereRaw('email_normalized = pg_catalog.lower(pg_catalog.btrim(?))', [$email])->whereNull('deleted_at')->value('id');
            if (is_string($id) && $id !== '') {
                return $id;
            }
            $id = UuidV7::generate();
            $cpDb->table('identity.cp_identities')->insert(['id' => $id, 'primary_email' => trim($email), 'phone' => $phone, 'full_name' => trim($fullName), 'status' => 'active']);

            return $id;
        });
    }

    private function ensureMembership(string $identityId, string $accountId, ?string $lastCompanyId = null): void
    {
        $this->cpDb->table('identity.cp_identity_accounts')->upsert([['identity_id' => $identityId, 'account_id' => $accountId, 'membership_status' => 'active', 'account_revocation_epoch' => 1, 'last_company_id' => $lastCompanyId, 'joined_at' => now()]], ['identity_id', 'account_id'], ['membership_status', 'last_company_id']);
    }

    private function hydrateClusterConfig(Repository $config): void
    {
        $maintUser = DirectPdoRlsProbe::requireEnv('TEST_PGUSERNAME', 'DB_USERNAME');
        $maintDb = DirectPdoRlsProbe::requireEnv('TEST_PGMAINTENANCE_DB', 'DB_DATABASE');
        $maintPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');
        foreach ($this->cpDb->table('provisioning.tenant_pg_clusters')->where('status', 'active')->pluck('id') as $clusterId) {
            $key = 'provisioning.clusters.'.(string) $clusterId;
            if (!is_array($config->get($key))) {
                $config->set($key, [
                    'direct_host' => $this->host, 'sslmode' => DirectPdoRlsProbe::envOr('DB_SSLMODE', 'disable'),
                    'direct_dsn_ref' => DirectPdoRlsProbe::envOr('TENANT_PG_DIRECT_DSN_REF', 'sim:direct'), 'pooler_dsn_ref' => DirectPdoRlsProbe::envOr('TENANT_PG_POOLER_DSN_REF', 'sim:pooler'),
                    'management' => ['username' => $maintUser, 'password' => $maintPass, 'database' => $maintDb],
                    'maintenance' => ['username' => 'crm_core_maintenance', 'password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_maintenance', $maintPass)],
                    'runtime' => ['username' => 'crm_core_runtime', 'password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_runtime', $maintPass)],
                ]);
            }
        }
    }

    private function openTenantOwnerPdo(string $database): PDO
    {
        $username = DirectPdoRlsProbe::envOr('CRM_CORE_OWNER_USERNAME', 'crm_core_owner');
        $defaultPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');

        return DirectPdoRlsProbe::openPdo($this->host, $this->port, $database, $username, DirectPdoRlsProbe::resolveRolePassword($username, $defaultPass), DirectPdoRlsProbe::envOr('DB_SSLMODE', 'disable'));
    }

    private function registerCleanupHandlers(): void
    {
        if ($this->cleanupRegistered) {
            return;
        }
        $this->cleanupRegistered = true;
        register_shutdown_function(function (): void {
            if (!$this->completed) {
                $this->rollbackTracked();
            }
        });
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = function (int $signal): void {
                $this->rollbackTracked();
                exit(128 + $signal);
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
    }

    private function rollbackTracked(): void
    {
        if ($this->admin === null || $this->guardConfig === null || $this->tracked === []) {
            return;
        }
        $provisioner = new GuardedPostgresProvisioner($this->guardConfig, $this->admin->catalog(), host: $this->host);
        while ($entry = array_pop($this->tracked)) {
            try {
                $provisioner->drop($entry['db_name'], $entry['db_name']);
                $this->cpDb?->table('provisioning.cp_accounts')->where('id', $entry['account_id'])->update(['status' => 'deleted', 'deleted_at' => $this->cpDb->raw('pg_catalog.clock_timestamp()')]);
            } catch (Throwable) {
            }
        }
    }
}
