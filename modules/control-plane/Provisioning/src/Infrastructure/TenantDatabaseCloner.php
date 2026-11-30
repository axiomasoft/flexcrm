<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use Closure;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Application\ProvisioningSteps;
use FlexCrm\Modules\Provisioning\Application\SagaLeaseStore;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use PDO;
use Pdo\Pgsql;
use RuntimeException;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Throwable;

require_once dirname(__DIR__).'/Application/SagaStepExecutor.php';

final readonly class TenantDatabaseCloner
{
    private const string CONNECT_ROLES = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, '
        .'office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator, '
        .'comms_social_runtime, comms_social_worker, comms_social_maintenance, comms_social_migrator, '
        .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, ai_gateway_migrator, flexcrm_archiver, flexcrm_replicator';

    public function __construct(private Repository $config, private PostCloneVerifier $verifier) {}

    public static function registerWorker(Application $app): void
    {
        require_once __DIR__.'/PostCloneVerifier.php';
        $app->singleton(PostgresProvisioningCatalog::class);
        $app->alias(PostgresProvisioningCatalog::class, ProvisionAccountStore::class);
        $app->alias(PostgresProvisioningCatalog::class, SagaLeaseStore::class);
        $app->bind(ProvisioningSteps::class, PostgresProvisioningSteps::class);
        $app->bindIf(EntitlementSeedingPort::class, TarifflerEntitlementSeedingAdapter::class);
        $app->when(TarifflerEntitlementSeedingAdapter::class)->needs('$spaceId')
            ->giveConfig('tariffler.space_id');
        if ($app->make('config')->get('database.connections.central.username') !== 'cp_worker') {
            return;
        }
        $schedule = static function (Schedule $schedule) use ($app): void {
            $schedule->call(static fn () => $app->make(SagaWatchdogService::class)->tick())
                ->name('cp:provisioning:watchdog')->everyMinute();
        };
        $app->afterResolving(Schedule::class, $schedule);
        if ($app->resolved(Schedule::class)) {
            $schedule($app->make(Schedule::class));
        }
    }

    public function management(string $cluster): PDO
    {
        return $this->connect($cluster, $this->setting($cluster, 'management.database'), 'management');
    }

    public function tenant(object $resource, string $profile): PDO
    {
        $database = self::accountDatabase($resource->database_name);
        return $this->connect($resource->cluster_id, $database, $profile);
    }

    public function systemIdentifier(PDO $management): string
    {
        $identifier = $management->query('SELECT system_identifier::text FROM pg_catalog.pg_control_system()')->fetchColumn();
        if (!is_string($identifier) || preg_match('/\A[0-9]{1,20}\z/', $identifier) !== 1) {
            throw new RuntimeException('Cannot establish the direct PostgreSQL cluster identity.');
        }

        return $identifier;
    }

    /** @return array{pid: int, started: string} */
    public function backend(PDO $pdo): array
    {
        $backend = $pdo->query(<<<'SQL'
            SELECT pid, backend_start::text AS started
              FROM pg_catalog.pg_stat_activity WHERE pid = pg_catalog.pg_backend_pid()
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($backend) || !is_string($backend['started'])) {
            throw new RuntimeException('Cannot establish the direct PostgreSQL backend identity.');
        }
        return ['pid' => (int) $backend['pid'], 'started' => $backend['started']];
    }

    public function backendIsActive(PDO $management, array $backend): bool
    {
        $probe = $management->prepare(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_catalog.pg_stat_activity
                WHERE pid = ? AND (backend_start IS NULL OR backend_start = ?::timestamptz)
            )
            SQL);
        $probe->execute([$backend['pid'], $backend['started']]);

        return $probe->fetchColumn() === true;
    }

    /** @param Closure(array): void $recordIntent @param Closure(string): void $recordOid @param Closure(): void $assertLease */
    public function clone(
        PDO $management, object $resource, object $template, Closure $recordIntent, Closure $recordOid, Closure $assertLease,
    ): void {
        self::outsideTransaction($management);
        $database = self::accountDatabase($resource->database_name);
        if (!preg_match('/\Atemplate_flexcrm_v[1-9][0-9]*\z/', $template->db_name)
            || $template->db_name !== 'template_flexcrm_v'.$resource->template_version
            || preg_match('/\A[0-9a-f]{64}\z/', $template->schema_hash ?? '') !== 1
            || $this->database($management, $database) !== null) {
            throw new RuntimeException('Clone target or template is ineligible.');
        }

        $count = $management->query("SELECT count(*) FROM pg_catalog.pg_database WHERE datname ~ '^acc_[0-9a-f]{16,32}$'")->fetchColumn();
        if ((int) $count >= 500) {
            throw new RuntimeException('Physical tenant database hard cap reached.');
        }
        $source = $this->connect($resource->cluster_id, $template->db_name, 'management');
        $catalog = $this->database($management, $template->db_name);
        if ($catalog === null || $catalog['datistemplate'] !== true || $catalog['datallowconn'] !== true) {
            throw new RuntimeException('Template is not published and connectable.');
        }
        $marker = $this->verifier->template($source, $template->db_name, (int) $resource->template_version, $template->schema_hash);
        $source = null;
        $recordIntent($marker);
        $assertLease();

        $management->exec("CREATE DATABASE {$database} TEMPLATE {$template->db_name} STRATEGY WAL_LOG ALLOW_CONNECTIONS false");
        $physical = $this->database($management, $database) ?? throw new RuntimeException('Clone OID is unavailable.');
        $recordOid($physical['oid']);
        $assertLease();
        $management->exec("REVOKE ALL ON DATABASE {$database} FROM PUBLIC");
        $management->exec("ALTER DATABASE {$database} ALLOW_CONNECTIONS true");

        $this->stamp($resource, $marker, $template->schema_hash);
        $assertLease();
        $management->exec("GRANT CONNECT ON DATABASE {$database} TO ".self::CONNECT_ROLES);
    }

    /**
     * The saga records the drop intent and owns the lease before entering this operation.
     * @param Closure(): void $assertDropFence Rechecks account activation and ownership.
     */
    public function dropUnactivated(
        PDO $management, object $account, object $resource, ?string $originalOid, array $templateMarker, Closure $assertDropFence,
    ): void {
        self::outsideTransaction($management);
        ProvisioningSaga::assertUnactivated($account);
        $assertDropFence();
        $name = self::accountDatabase($resource->database_name);
        $physical = $this->database($management, $name);
        if ($physical === null) {
            return;
        }
        if ($originalOid === null || $originalOid !== $physical['oid'] || $physical['datistemplate'] !== false
            || $physical['owner'] !== $management->query('SELECT current_user')->fetchColumn()) {
            throw new RuntimeException('Original provisioning database OID or owner cannot be established.');
        }

        $this->assertNoDependants($management, $name, $originalOid);
        if ($physical['datallowconn'] === false) {
            // Only the original owner may connect until the marker is checked.
            $assertDropFence();
            $management->exec("REVOKE ALL ON DATABASE {$name} FROM PUBLIC");
            $management->exec("REVOKE CONNECT ON DATABASE {$name} FROM ".self::CONNECT_ROLES);
            $management->exec("ALTER DATABASE {$name} ALLOW_CONNECTIONS true");
        }
        $tenant = $this->tenant($resource, 'management');
        $tenant->exec('SET ROLE cp_owner');
        $marker = PostCloneVerifier::readMarker($tenant);
        $tenant = null;
        if ($marker !== PostCloneVerifier::expected($resource) && $marker !== $templateMarker) {
            throw new RuntimeException('Original provisioning marker could not be established.');
        }

        $assertDropFence();
        $management->exec("ALTER DATABASE {$name} ALLOW_CONNECTIONS false");
        $this->assertNoDependants($management, $name, $originalOid);
        $assertDropFence();
        $management->exec("DROP DATABASE IF EXISTS {$name} WITH (FORCE)");
    }

    public function routeRef(string $cluster, string $kind): string
    {
        return $this->setting($cluster, $kind.'_dsn_ref');
    }

    /** @return array{oid: string, datistemplate: bool, datallowconn: bool, owner: string}|null */
    private function database(PDO $pdo, string $name): ?array
    {
        $statement = $pdo->prepare(<<<'SQL'
            SELECT oid::text AS oid, datistemplate, datallowconn, pg_catalog.pg_get_userbyid(datdba) AS owner
              FROM pg_catalog.pg_database WHERE datname = ?
            SQL);
        $statement->execute([$name]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function assertNoDependants(PDO $pdo, string $name, string $oid): void
    {
        $live = $this->database($pdo, $name);
        if ($live === null || $live['oid'] !== $oid || $live['datistemplate'] !== false
            || $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn() === $name) {
            throw new RuntimeException('Compensation target changed before DROP.');
        }
        $statement = $pdo->prepare(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_prepared_xacts WHERE database = ?)
                OR EXISTS (SELECT 1 FROM pg_catalog.pg_replication_slots WHERE database = ?)
                OR EXISTS (SELECT 1 FROM pg_catalog.pg_subscription WHERE subdbid = ?::oid)
            SQL);
        $statement->execute([$name, $name, $oid]);
        if ($statement->fetchColumn() !== false) {
            throw new RuntimeException('Database has prepared transactions, slots or subscriptions.');
        }
    }

    private function stamp(object $resource, array $templateMarker, string $expectedHash): void
    {
        $tenant = $this->tenant($resource, 'management');
        $this->verifier->assertSchemaHash($tenant, $expectedHash);
        $tenant->beginTransaction();
        try {
            $tenant->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $tenant->exec('SET LOCAL ROLE cp_owner');
            if (PostCloneVerifier::readMarker($tenant, lock: true) !== $templateMarker) {
                throw new RuntimeException('Clone does not carry the original template marker.');
            }
            $update = $tenant->prepare(<<<'SQL'
                UPDATE public.tenant_binding SET protocol = 'tenant.binding/1', resource_ref = ?,
                    incarnation = ?, recovery_generation = ? WHERE singleton AND owner_id = 'tenant-postgres'
                SQL);
            $update->execute([$resource->resource_ref, $resource->incarnation, $resource->recovery_generation]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Could not stamp exactly one tenant binding.');
            }
            $tenant->commit();
        } catch (Throwable $failure) {
            if ($tenant->inTransaction()) {
                $tenant->rollBack();
            }
            throw $failure;
        }
    }

    private function connect(string $cluster, string $database, string $profile): PDO
    {
        $host = $this->setting($cluster, 'direct_host');
        $username = $this->setting($cluster, $profile.'.username');
        $sslmode = $this->config->get('provisioning.clusters.'.$cluster.'.sslmode', 'verify-full');
        if (!preg_match('/\A[a-zA-Z0-9_.:-]+\z/', $host) || !preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $database)
            || !preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $username)
            || !in_array($sslmode, ['verify-full', 'verify-ca'], true)
                && !($sslmode === 'disable' && app()->environment('testing'))) {
            throw new RuntimeException('Invalid direct PostgreSQL route.');
        }
        $password = $this->config->get('provisioning.clusters.'.$cluster.'.'.$profile.'.password');
        if (!is_string($password)) {
            throw new RuntimeException('Explicit PostgreSQL credentials are required.');
        }
        $pdo = new PDO(
            "pgsql:host={$host};port=5432;dbname={$database};sslmode={$sslmode};connect_timeout=5",
            $username, $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false, Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        );
        $pdo->exec("SET search_path = pg_catalog, pg_temp; SET statement_timeout = '45s'; SET lock_timeout = '2s'; "
            ."SET idle_in_transaction_session_timeout = '45s'; SET transaction_timeout = '55s'; SET idle_session_timeout = '70s'");
        $identity = $pdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS db, current_user AS role,
                pg_catalog.current_setting('server_version_num')::integer / 10000 AS major
            SQL)->fetch(PDO::FETCH_ASSOC);
        if ($identity['db'] !== $database || $identity['role'] !== $username || (int) $identity['major'] !== 19) {
            throw new RuntimeException('Direct PostgreSQL database, version or role mismatch.');
        }
        return $pdo;
    }

    private function setting(string $cluster, string $key): string
    {
        $value = $this->config->get('provisioning.clusters.'.$cluster.'.'.$key);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Provisioning cluster configuration is missing.');
        }
        return $value;
    }

    private static function accountDatabase(string $name): string
    {
        if (!preg_match('/\Aacc_[0-9a-f]{32}\z/', $name)) {
            throw new RuntimeException('Invalid provisioning database name.');
        }
        return $name;
    }

    private static function outsideTransaction(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Provisioning DDL requires autocommit.');
        }
    }
}

final readonly class PostgresProvisioningSteps implements ProvisioningSteps
{
    private const string CLUSTERS = 'provisioning.tenant_pg_clusters';
    private const string TEMPLATES = 'provisioning.tenant_pg_templates';
    private const string CONTROL = 'provisioning.tenant_pg_control';

    public function __construct(
        private PostgresProvisioningCatalog $accounts,
        private EntitlementSeedingPort $entitlements,
        private TenantDatabaseCloner $databases,
        private TenantInitialSeeder $seeder,
        private PostCloneVerifier $verifier,
        private RecoveryAnchor $anchor,
        private Repository $config,
    ) {}

    public function renew(ProvisioningSaga $saga): void
    {
        $this->heartbeat($this->accounts->catalog(), $saga);
    }

    public function startCloning(ProvisioningSaga $saga): bool
    {
        return $this->accounts->advance($this->accounts->catalog(), $saga, SagaState::DbCloning, ['attempt_count' => 1]);
    }

    public function reserve(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $db = $this->accounts->catalog();
        // The durable RECEIVED row is the intent. Both reserve and release use its original operation ID.
        try {
            $this->entitlements->reserve($command, $saga->accountId);
        } catch (ProvisioningProblem $failure) {
            if ($failure->retryable || $failure->status >= 500) {
                throw $failure;
            }

            return $this->accounts->advance($db, $saga, SagaState::Compensating, ['last_error_code' => $failure->errorCode]);
        }

        return $this->accounts->advance($db, $saga, SagaState::QuotaReserved);
    }

    public function selectCluster(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $db = $this->accounts->catalog();
        $generation = $this->generation($db);
        $hint = $command->account->region_cell_hint ?? null;
        $preferred = $hint === null ? null : $this->config->get('provisioning.regions.'.$hint);

        return $db->transaction(function () use ($db, $saga, $command, $generation, $preferred): bool {
            $this->accounts->lockSaga($db, $saga);
            $this->assertGeneration($db, $generation, lock: true);
            $eligible = $db->table(self::CLUSTERS.' as c')->join(self::TEMPLATES.' as t', 't.version', '=', 'c.template_version')
                ->where('c.status', 'active')->where('t.status', 'ready')->where('c.database_count', '<', 420)
                ->whereColumn('c.database_count', '<', 'c.capacity');
            $candidates = clone $eligible;
            if (is_string($preferred)) {
                $candidates->orderByRaw('CASE WHEN c.id::text = ? THEN 0 ELSE 1 END', [$preferred]);
            }
            $cluster = $candidates->orderBy('c.database_count')->orderBy('c.id')
                ->lock('FOR UPDATE OF c SKIP LOCKED')->first(['c.id', 'c.template_version', 't.id as template_id']);
            if ($cluster === null) {
                if ($eligible->exists()) {
                    throw new RuntimeException('Eligible cluster capacity is currently locked.');
                }

                return $this->accounts->advance($db, $saga, SagaState::Compensating, ['last_error_code' => 'cluster_capacity_exhausted']);
            }
            $name = 'acc_'.str_replace('-', '', $saga->accountId);
            $resource = [
                'id' => UuidV7::generate(), 'resource_ref' => 'account:'.$saga->accountId, 'cluster_id' => $cluster->id,
                'template_version' => (int) $cluster->template_version, 'database_name' => $name,
                'signup_key' => hash('sha256', $command->signupKey), 'signup_request_digest' => substr($command->inputHash, -64),
                'signup_cluster_id' => $cluster->id, 'signup_template_id' => $cluster->template_id,
                'incarnation' => UuidV7::generate(), 'route_revision' => UuidV7::generate(),
                'recovery_generation' => $generation, 'status' => 'provisioning', 'capacity_released' => false,
            ];
            $db->table(PostgresProvisioningCatalog::RESOURCES)->insert($resource);
            $db->table(self::CLUSTERS)->where('id', $cluster->id)->increment('database_count');

            return $this->accounts->advance($db, $saga, SagaState::ClusterSelected, [
                'cluster_id' => $cluster->id, 'template_version' => $cluster->template_version, 'database_name' => $name,
            ]);
        });
    }

    public function buildStep(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $db = $this->accounts->catalog();
        $resource = $this->resource($db, $saga);
        if ($resource === null || $resource->status !== 'provisioning' || $resource->capacity_released) {
            throw new RuntimeException('Saga placement is unavailable.');
        }
        $this->generation($db, $resource->recovery_generation);
        $payload = $saga->payload;
        $management = $this->databases->management($resource->cluster_id);
        $payload['cluster_system_id'] = $this->assertPhysicalCluster($management, $saga);
        $this->assertPriorBackendStopped($management, $saga);

        try {
            $pdo = match ($saga->state) {
                SagaState::DbCloning => $management,
                SagaState::PostCloneHardened => $this->databases->tenant($resource, 'maintenance'),
                SagaState::Seeded => $this->databases->tenant($resource, 'runtime'),
                default => throw new RuntimeException('Unexpected tenant build step.'),
            };
            $payload['backend'] = $this->databases->backend($pdo);
            $this->savePayload($db, $saga, $payload);
            $this->heartbeat($db, $saga);

            $next = match ($saga->state) {
                SagaState::DbCloning => $this->clone($db, $saga, $pdo, $resource, $payload),
                SagaState::PostCloneHardened => $this->seed($db, $saga, $pdo, $resource, $command, $payload),
                SagaState::Seeded => $this->verify($pdo, $resource),
                default => throw new RuntimeException('Unexpected tenant build step.'),
            };
        } catch (Throwable $failure) {
            // Keep the last persisted physical evidence, including an OID recorded immediately after CREATE.
            return $this->failBuild($db, $saga, $failure);
        }
        unset($payload['backend']);

        return $this->accounts->advance($db, $saga, $next, ['payload_json' => self::json($payload)]);
    }

    private function clone(Connection $db, ProvisioningSaga $saga, PDO $pdo, object $resource, array &$payload): SagaState
    {
        if (isset($payload['template_marker'])) {
            throw new RuntimeException('Interrupted clone must reconcile through clean-room compensation.');
        }
        $template = $db->table(self::TEMPLATES)->useWritePdo()->where('id', $resource->signup_template_id)
            ->where('version', $resource->template_version)->where('status', 'ready')->first();
        if ($template === null) {
            throw new RuntimeException('Qualified template is unavailable.');
        }
        $this->databases->clone(
            $pdo, $resource, $template,
            function (array $marker) use ($db, $saga, &$payload): void {
                $payload['template_marker'] = $marker;
                $this->savePayload($db, $saga, $payload);
            },
            function (string $oid) use ($db, $saga, &$payload): void {
                $payload['database_oid'] = $oid;
                $this->savePayload($db, $saga, $payload);
            },
            fn () => $this->heartbeat($db, $saga),
        );

        return SagaState::PostCloneHardened;
    }

    private function seed(
        Connection $db, ProvisioningSaga $saga, PDO $pdo, object $resource, ProvisionAccountCommand $command, array &$payload,
    ): SagaState {
        if (isset($payload['seed_started'])) {
            throw new RuntimeException('Interrupted seed requires a fresh clone.');
        }
        $snapshot = $this->entitlements->snapshot($command, $saga->accountId);
        $payload['seed_started'] = true;
        $this->savePayload($db, $saga, $payload);
        $this->heartbeat($db, $saga);
        $payload['primary_company_id'] = $this->seeder->seed($pdo, $resource, $command, $payload['owner'], $snapshot);

        return SagaState::Seeded;
    }

    private function verify(PDO $runtime, object $resource): SagaState
    {
        $this->verifier->verify($runtime, $resource);

        return SagaState::Verified;
    }

    private function failBuild(Connection $db, ProvisioningSaga $saga, Throwable $failure): bool
    {
        return $this->accounts->advance($db, $saga, $saga->cleanupState(), [
            'last_error_code' => $failure instanceof ProvisioningProblem ? $failure->errorCode : match ($saga->state) {
                SagaState::DbCloning => 'database_clone_failed',
                SagaState::PostCloneHardened => 'tenant_seed_failed',
                SagaState::Verified => 'account_activation_failed',
                default => 'tenant_verification_failed',
            },
        ]);
    }

    public function cleanup(ProvisioningSaga $saga, ProvisionAccountCommand $command): bool
    {
        $db = $this->accounts->catalog();
        $resource = $this->resource($db, $saga);
        $account = $this->assertDropFence($db, $saga, $resource);
        $payload = $saga->payload;
        if ($resource !== null) {
            $this->generation($db, $resource->recovery_generation);
            $management = $this->databases->management($resource->cluster_id);
            $payload['cluster_system_id'] = $this->assertPhysicalCluster($management, $saga);
            $this->assertPriorBackendStopped($management, $saga);
            $payload['backend'] = $this->databases->backend($management);
            $this->beginPhysicalDrop($db, $saga, $resource, $payload);
            $this->databases->dropUnactivated(
                $management, $account, $resource, $payload['database_oid'] ?? null, $payload['template_marker'] ?? [],
                function () use ($db, $saga, $resource): void {
                    $this->assertDropFence($db, $saga, $resource, requireDeleting: true);
                },
            );
        }

        if ($saga->state === SagaState::RetryCleanup) {
            if ($resource === null) {
                throw new RuntimeException('Original provisioning claim disappeared during retry cleanup.');
            }
            foreach (['backend', 'database_oid', 'template_marker', 'seed_started', 'primary_company_id'] as $key) {
                unset($payload[$key]);
            }
            $db->transaction(function () use ($db, $saga, $resource, $payload): void {
                $this->accounts->lockSaga($db, $saga);
                $this->accounts->lockedUnactivatedAccount($db, $saga);
                $this->accounts->recordDropCompletion($db, $saga, $resource);
                $updated = $this->resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                    ->where('status', 'deleting')->update(['incarnation' => UuidV7::generate(), 'status' => 'provisioning']);
                if ($updated !== 1) {
                    throw new RuntimeException('Provisioning claim changed after the database drop.');
                }
                $this->accounts->advance($db, $saga, SagaState::DbCloning, [
                    'attempt_count' => $saga->attempt + 1, 'payload_json' => self::json($payload),
                    'next_retry_at' => $db->raw('pg_catalog.now() + pg_catalog.make_interval(secs => '.$saga->backoffSeconds().')'),
                ]);
            });

            return false;
        }

        $this->entitlements->release($command->operationId, $saga->accountId);
        unset($payload['backend']);
        $db->transaction(function () use ($db, $saga, $resource, $payload): void {
            $this->accounts->lockSaga($db, $saga);
            $this->accounts->lockedUnactivatedAccount($db, $saga);
            if ($resource !== null) {
                $this->accounts->recordDropCompletion($db, $saga, $resource);
                $released = $this->resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                    ->where('capacity_released', false)->where('status', 'deleting')
                    ->update(['capacity_released' => true, 'status' => 'deleted', 'deleted_at' => $db->raw('pg_catalog.now()')]);
                if ($released !== 1 || $db->table(self::CLUSTERS)->where('id', $resource->cluster_id)
                    ->where('database_count', '>', 0)->decrement('database_count') !== 1) {
                    throw new RuntimeException('Provisioning capacity release could not be accounted for.');
                }
            }
            $db->table(PostgresProvisioningCatalog::ACCOUNTS)->where('id', $saga->accountId)->update(['status' => 'failed']);
            $this->accounts->advance($db, $saga, SagaState::FailedCompensated, [
                'payload_json' => self::json($payload), 'completed_at' => $db->raw('pg_catalog.now()'),
            ]);
        });

        return false;
    }

    public function activate(ProvisioningSaga $saga): bool
    {
        $db = $this->accounts->catalog();
        $resource = $this->resource($db, $saga) ?? throw new RuntimeException('Provisioning claim disappeared.');
        $this->generation($db, $resource->recovery_generation);
        $this->assertPhysicalCluster($this->databases->management($resource->cluster_id), $saga);

        try {
            return $this->accounts->activate(
                $db, $saga, $resource, $this->databases->routeRef($resource->cluster_id, 'direct'),
                $this->databases->routeRef($resource->cluster_id, 'pooler'),
            );
        } catch (RuntimeException $failure) {
            // An uncertain commit can only transition if the old VERIFIED state and lease still exist.
            if ($saga->state === SagaState::Activated || $db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
                throw $failure;
            }

            return $this->failBuild($db, $saga, $failure);
        }
    }

    private function beginPhysicalDrop(Connection $db, ProvisioningSaga $saga, object $resource, array $payload): void
    {
        $db->transaction(function () use ($db, $saga, $resource, $payload): void {
            $this->accounts->lockSaga($db, $saga);
            $this->accounts->lockedUnactivatedAccount($db, $saga);
            $this->assertGeneration($db, $resource->recovery_generation, lock: true);
            $changed = $this->resourceQuery($db, $saga)->where('incarnation', $resource->incarnation)
                ->whereIn('status', ['provisioning', 'deleting'])->where('capacity_released', false)
                ->update(['status' => 'deleting']);
            if ($changed !== 1) {
                throw new RuntimeException('Cannot fence the provisioning claim against activation.');
            }
            $this->accounts->recordDropIntent($db, $saga, $resource, $payload);
            $this->savePayload($db, $saga, $payload);
        });
    }

    private function assertDropFence(Connection $db, ProvisioningSaga $saga, ?object $resource, bool $requireDeleting = false): object
    {
        $this->heartbeat($db, $saga);
        $account = $db->table(PostgresProvisioningCatalog::ACCOUNTS)->useWritePdo()->where('id', $saga->accountId)->first();
        if ($account === null) {
            throw new RuntimeException('Provisioning account disappeared.');
        }
        ProvisioningSaga::assertUnactivated($account);
        if (!in_array($saga->state, [SagaState::Compensating, SagaState::RetryCleanup], true)) {
            throw new RuntimeException('Saga has no committed drop intent.');
        }
        if ($resource !== null) {
            $live = $this->resource($db, $saga);
            $eligible = $requireDeleting ? ['deleting'] : ['provisioning', 'deleting'];
            if ($live === null || !in_array($live->status, $eligible, true) || $live->capacity_released
                || $live->incarnation !== $resource->incarnation || $live->database_name !== $resource->database_name
                || $live->cluster_id !== $resource->cluster_id || $live->recovery_generation !== $resource->recovery_generation) {
                throw new RuntimeException('Original provisioning claim changed before compensation.');
            }
            $this->assertGeneration($db, $live->recovery_generation);
        }

        return $account;
    }

    private function resource(Connection $db, ProvisioningSaga $saga): ?object
    {
        return $this->resourceQuery($db, $saga)->useWritePdo()->first();
    }

    private function resourceQuery(Connection $db, ProvisioningSaga $saga): Builder
    {
        return $db->table(PostgresProvisioningCatalog::RESOURCES)->where('resource_ref', 'account:'.$saga->accountId);
    }

    private function assertPhysicalCluster(PDO $management, ProvisioningSaga $saga): string
    {
        $identity = $this->databases->systemIdentifier($management);
        $original = $saga->payload['cluster_system_id'] ?? $identity;
        if ($original !== $identity) {
            throw new RuntimeException('The provisioning operation is routed to a different PostgreSQL cluster.');
        }

        return $identity;
    }

    private function assertPriorBackendStopped(PDO $management, ProvisioningSaga $saga): void
    {
        if (isset($saga->payload['backend']) && $this->databases->backendIsActive($management, $saga->payload['backend'])) {
            throw new RuntimeException('A prior direct database backend still owns the physical operation.');
        }
    }

    private function generation(Connection $db, ?string $expected = null): string
    {
        $generation = $this->anchor->generation();
        if (preg_match('/\A[a-f0-9]{32}\z/', $generation) !== 1 || ($expected !== null && $expected !== $generation)) {
            throw new RuntimeException('Independent recovery anchor does not match the provisioning generation.');
        }
        $this->assertGeneration($db, $generation);

        return $generation;
    }

    private function assertGeneration(Connection $db, string $expected, bool $lock = false): void
    {
        $query = $db->table(self::CONTROL)->useWritePdo()->where('id', 1);
        if ($lock) {
            $query->sharedLock();
        }
        if ($query->value('recovery_generation') !== $expected) {
            throw new RuntimeException('Control catalog is fenced by the recovery generation.');
        }
    }

    private function heartbeat(Connection $db, ProvisioningSaga $saga): void
    {
        $this->accounts->update($db, $saga, ['lease_expires_at' => $db->raw("pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => ".ProvisioningSaga::LEASE_SECONDS.")")]);
    }

    private function savePayload(Connection $db, ProvisioningSaga $saga, array $payload): void
    {
        $this->accounts->update($db, $saga, ['payload_json' => self::json($payload)]);
    }

    private static function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
