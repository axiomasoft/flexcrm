<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Migrations;

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use FlexChassis\Outbox\Schema\OutboxRoleMap;
use FlexChassis\Outbox\Schema\OutboxSchemaConfig;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Manifest-driven PostgreSQL 19 tenant migration executor (`ADR-N34`, `S07`, `S08`, `V3`).
 *
 * Enforces:
 * - Target database allowlist regex (`acc_*`, `template_flexcrm_vN`, `flexcrm_test_*`)
 *   with unconditional ban on `flexcrm_control` and system databases.
 * - Pre-execution validation via `ManifestValidator` (DAG order, ownership, checksums, bijection).
 * - Per-file SHA-256 verification against both `tenant-migrations.json` and `meta.schema_migrations`.
 * - Strict `FlexTenantMigration` contract verification (`$connection === null`, `cell()`, `ddlPhase()`).
 * - Execution under `<contour>_migrator` with atomic journal recording via `meta.record_migration_applied_v1()`.
 */
final readonly class LaravelTenantMigrationExecutor
{
    public const string ALLOWED_DATABASE_REGEX = '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';

    public const string STAGING_DATABASE_REGEX = '/\A(template_flexcrm_v[1-9][0-9]*|flexcrm_test_[0-9a-f]{8}_tpl_v[1-9][0-9]*)_build\z/';

    public const string FORBIDDEN_DATABASE_REGEX = '/\A(?:flexcrm_control|flexcrm_test_[0-9a-f]{8}_cp|postgres|template0|template1)\z/';

    public function __construct(
        private ManifestValidator $validator = new ManifestValidator(),
    ) {}

    /**
     * Fails closed when `$database` is a control-plane, system, or unrecognized database name.
     */
    public static function assertDatabaseAllowed(string $database): void
    {
        if (preg_match(self::FORBIDDEN_DATABASE_REGEX, $database) === 1
            || (preg_match(self::ALLOWED_DATABASE_REGEX, $database) !== 1 && preg_match(self::STAGING_DATABASE_REGEX, $database) !== 1)) {
            throw new LogicException(sprintf(
                'Refusing tenant migration execution on forbidden or non-tenant database "%s".',
                $database,
            ));
        }
    }

    /**
     * Executes all pending tenant migrations from `tenant-migrations.json` in topological `seq` order.
     *
     * @param  callable(string, string): PDO  $roleConnector  `(string $database, string $migratorRole): PDO`
     * @param  array<string, mixed>  $manifest
     * @param  array{cell: string, first: int, last: int}|null  $templateBatch
     * @return array{
     *     database: string,
     *     applied_count: int,
     *     skipped_count: int,
     *     applied_ids: list<string>,
     *     duration_ms: int
     * }
     */
    public function executePending(
        callable $roleConnector,
        string $database,
        array $manifest,
        string $workspaceRoot,
        ?string $onlyPhase = null,
        bool $checkDiskBijection = true,
        ?array $templateBatch = null,
    ): array {
        self::assertDatabaseAllowed($database);
        $validated = $this->validator->validate($manifest, $workspaceRoot, $checkDiskBijection);

        $startedAt = hrtime(true);
        $entries = $validated['migrations'];
        $reader = 'crm_core_migrator';
        if ($templateBatch !== null) {
            $contour = ClusterRoleCatalog::TENANT_ROLE_PREFIXES[$templateBatch['cell']] ?? null;
            if ($contour === null || preg_match(self::STAGING_DATABASE_REGEX, $database) !== 1) {
                throw new LogicException('A template batch requires a tenant cell and a versioned staging database.');
            }
            $entries = array_values(array_filter($entries, static fn (array $entry): bool =>
                $entry['seq'] >= $templateBatch['first'] && $entry['seq'] <= $templateBatch['last']));
            if ($entries === [] || $entries[0]['seq'] !== $templateBatch['first'] || end($entries)['seq'] !== $templateBatch['last']) {
                throw new LogicException('The requested migration range is not registered.');
            }
            foreach ($entries as $entry) {
                if ($this->validator->contourForCell($validated, $entry['cell']) !== $contour) {
                    throw new LogicException('The requested migration belongs to a different cell.');
                }
            }
            $reader = $validated['role_contours'][$contour]['migrator'];
        }
        $applied = $this->loadAppliedMigrations($roleConnector, $database, $reader, $validated);

        $appliedIds = [];
        $skippedCount = 0;
        $modulesByPath = null;

        foreach ($entries as $entry) {
            if ($onlyPhase !== null && $entry['phase'] !== $onlyPhase) {
                continue;
            }

            $id = (string) $entry['migration_id'];
            if (isset($applied[$id])) {
                $skippedCount++;
                continue;
            }

            foreach ($entry['depends_on'] as $depId) {
                if (!isset($applied[$depId])) {
                    throw new LogicException(sprintf(
                        'Cannot execute migration "%s": dependency "%s" has not been applied.',
                        $id,
                        (string) $depId,
                    ));
                }
            }

            $fullPath = rtrim($workspaceRoot, '/').'/'.ltrim((string) $entry['path'], '/');
            $actualChecksum = hash_file('sha256', $fullPath);
            if (!is_string($actualChecksum) || !hash_equals((string) $entry['checksum_sha256'], $actualChecksum)) {
                throw new RuntimeException(sprintf(
                    'Disk checksum mismatch before executing "%s": expected %s, got %s.',
                    $id,
                    (string) $entry['checksum_sha256'],
                    (string) $actualChecksum,
                ));
            }

            $contour = $this->validator->contourForCell($validated, (string) $entry['cell']);
            $roles = $validated['role_contours'][$contour];
            $migratorRole = $roles['migrator'];
            $vertical = null;
            if ($entry['cell'] === 'vertical') {
                $modulesByPath ??= array_column(json_decode(
                    (string) file_get_contents($workspaceRoot.'/architecture/manifests/modules.json'),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                )['modules'], null, 'path');
                $vertical = $modulesByPath[dirname(ManifestValidator::originalPath($entry['path']), 3)] ?? null;
            }
            $pdo = $roleConnector($database, $migratorRole);
            $this->assertSessionIdentity($pdo, $database, $migratorRole);

            $stepStarted = hrtime(true);
            $this->executeSingleMigration($pdo, $database, $roles, $entry, $fullPath, $workspaceRoot, $vertical);
            $elapsedMs = max(0, intdiv(hrtime(true) - $stepStarted, 1_000_000));

            if (!$entry['transactional']) {
                $this->recordApplied($pdo, $entry, $elapsedMs);
            }

            $applied[$id] = (string) $entry['checksum_sha256'];
            $appliedIds[] = $id;
        }

        return [
            'database' => $database,
            'applied_count' => count($appliedIds),
            'skipped_count' => $skippedCount,
            'applied_ids' => $appliedIds,
            'duration_ms' => max(0, intdiv(hrtime(true) - $startedAt, 1_000_000)),
        ];
    }

    /**
     * Validates a loaded migration instance against its manifest contract before execution.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>|null  $vertical  Registered module owning the migration path.
     * @param  array<string, mixed>|null  $roles  Validated role contour for the journal cell.
     */
    public static function assertMigrationInstanceMatchesManifest(
        object $instance,
        array $entry,
        ?array $vertical = null,
        ?array $roles = null,
    ): void {
        if (!$instance instanceof FlexTenantMigration) {
            throw new LogicException(sprintf(
                'Tenant migration "%s" must extend %s.',
                (string) ($entry['migration_id'] ?? 'unknown'),
                FlexTenantMigration::class,
            ));
        }

        if ($instance->getConnection() !== null) {
            throw new LogicException(sprintf(
                'Tenant migration "%s" must keep $connection === null; got "%s".',
                (string) $entry['migration_id'],
                (string) $instance->getConnection(),
            ));
        }

        $allowedCells = [$entry['cell']];
        if ($entry['cell'] === 'vertical' || ($entry['phase'] ?? null) === 'vertical_packs'
            || str_starts_with($entry['path'] ?? '', 'modules/verticals/')) {
            $slug = $entry['vertical_slug'] ?? null;
            $schema = 'vert_'.$slug;
            if ($entry['cell'] !== 'vertical' || ($entry['phase'] ?? null) !== 'vertical_packs'
                || !is_string($slug) || $slug === ''
                || ($vertical['kind'] ?? null) !== 'vertical'
                || ($vertical['path'] ?? null) !== dirname(ManifestValidator::originalPath($entry['path']), 3)
                || !in_array($vertical['cell'], $roles['cells'] ?? [], true)
                || !in_array($schema, $vertical['owns_schemas'], true)
                || $entry['target_schemas'] !== [$schema]
                || $instance->targetSchemaName() !== $schema
                || $instance->ownerRoleName() !== ($roles['owner'] ?? null)) {
                throw new LogicException(sprintf('Vertical migration "%s" must match its registered module, schema and role contour.', $entry['migration_id']));
            }

            // Native migrations can declare the host application cell. The journal always records "vertical".
            $allowedCells[] = $vertical['cell'];
        }

        if ($instance->cell() !== null && !in_array($instance->cell(), $allowedCells, true)) {
            throw new LogicException(sprintf(
                'Tenant migration "%s" declares cell "%s", manifest declares "%s".',
                (string) $entry['migration_id'],
                $instance->cell(),
                (string) $entry['cell'],
            ));
        }

        if ($instance->ddlPhase() !== $entry['ddl_phase']) {
            throw new LogicException(sprintf(
                'Tenant migration "%s" declares ddl_phase "%s", manifest declares "%s".',
                (string) $entry['migration_id'],
                $instance->ddlPhase(),
                (string) $entry['ddl_phase'],
            ));
        }

        if ((bool) $instance->withinTransaction !== (bool) $entry['transactional']) {
            throw new LogicException(sprintf(
                'Tenant migration "%s" transactional flag mismatch (class=%s, manifest=%s).',
                (string) $entry['migration_id'],
                $instance->withinTransaction ? 'true' : 'false',
                $entry['transactional'] ? 'true' : 'false',
            ));
        }
    }

    /**
     * @param  callable(string, string): PDO  $roleConnector
     * @param  array<string, mixed> $manifest Validated with all historical source files.
     * @return array<string, string>  map of migration_id => checksum_sha256
     */
    private function loadAppliedMigrations(callable $roleConnector, string $database, string $reader, array $manifest): array
    {
        $pdo = $roleConnector($database, $reader);
        $this->assertSessionIdentity($pdo, $database, $reader);

        $legacyPublicMigrations = $pdo->query("SELECT pg_catalog.to_regclass('public.migrations') IS NOT NULL")
            ->fetchColumn();
        if (in_array($legacyPublicMigrations, [true, 't', 1, '1'], true)) {
            throw new RuntimeException(sprintf(
                'Legacy public.migrations table detected on "%s"; reconcile legacy migrations into meta.schema_migrations and drop public.migrations before executing tenant migrations (V3).',
                $database,
            ));
        }

        $exists = $pdo->query("SELECT pg_catalog.to_regprocedure('meta.list_applied_migrations_v1()') IS NOT NULL")
            ->fetchColumn();
        if (!in_array($exists, [true, 't', 1, '1'], true)) {
            return [];
        }

        $rows = $pdo->query('SELECT seq, migration_id, cell_id, phase, ddl_phase, executed_by_role, checksum_sha256 FROM meta.list_applied_migrations_v1()')
            ->fetchAll(PDO::FETCH_ASSOC);

        $entries = array_column($manifest['migrations'], null, 'migration_id');
        $map = [];
        foreach ($rows as $row) {
            $id = (string) $row['migration_id'];
            $digest = trim((string) $row['checksum_sha256']);
            $entry = $entries[$id] ?? null;
            if ($entry !== null) {
                $contour = $this->validator->contourForCell($manifest, $entry['cell']);
                if ((int) $row['seq'] !== $entry['seq'] || $row['cell_id'] !== $entry['cell']
                    || $row['phase'] !== $entry['phase'] || $row['ddl_phase'] !== $entry['ddl_phase']
                    || $row['executed_by_role'] !== $manifest['role_contours'][$contour]['migrator']) {
                    throw new RuntimeException("Migration journal identity mismatch for {$id}.");
                }
                if (!in_array($digest, ManifestValidator::migrationSources($entry), true)) {
                    throw new RuntimeException("Migration checksum drift detected in meta.schema_migrations for {$id}: recorded={$digest} (SQLSTATE P0002).");
                }
            }
            $map[$id] = $digest;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $roles
     * @param  array<string, mixed>|null  $vertical
     */
    private function executeSingleMigration(
        PDO $pdo,
        string $database,
        array $roles,
        array $entry,
        string $fullPath,
        string $workspaceRoot,
        ?array $vertical,
    ): void {
        $lockMs = (int) $entry['max_lock_timeout_ms'];
        $stmtMs = (int) $entry['max_statement_timeout_ms'];
        $transactional = (bool) $entry['transactional'];

        $manager = DB::getFacadeRoot();
        $previousDefault = $manager->getDefaultConnection();
        $previousConfig = config('database.connections.tenant_direct');

        try {
            config(['database.connections.tenant_direct' => [
                'driver' => 'pgsql',
                'database' => $database,
                'username' => $roles['migrator'],
                'name' => 'tenant_direct',
                'prefix' => '',
            ]]);
            $manager->purge('tenant_direct');
            $manager->setDefaultConnection('tenant_direct');
            $connection = $manager->connection('tenant_direct');
            $connection->setPdo($pdo)->setReadPdo($pdo);
            $connection->setReconnector(static function (): never {
                throw new RuntimeException('Migration connection must not reconnect under implicit credentials.');
            });

            $loaded = require $fullPath;
            if (!is_object($loaded)) {
                throw new LogicException("Migration file {$fullPath} did not return a migration object.");
            }

            if ($loaded instanceof IntegrationSchemaInstaller) {
                $eventSchema = json_decode(
                    (string) file_get_contents($workspaceRoot.'/contracts/_shared/outbox-event.schema.json'),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
                $config = new OutboxSchemaConfig(allowedOriginScopeTypes: $eventSchema['properties']['origin_scope_type']['enum']);
                $this->runOutboxInstaller($connection, $pdo, $loaded, $config, $entry, $lockMs, $stmtMs);

                return;
            }

            self::assertMigrationInstanceMatchesManifest($loaded, $entry, $vertical, $roles);
            $loaded->withTimeouts($lockMs, $stmtMs);
            $publishedTemplate = preg_match(self::STAGING_DATABASE_REGEX, $database, $match) === 1 ? $match[1] : null;

            if ($transactional) {
                $stepStarted = hrtime(true);
                $connection->transaction(function () use ($connection, $pdo, $loaded, $entry, $lockMs, $stmtMs, $stepStarted, $publishedTemplate): void {
                    $connection->statement("SET LOCAL lock_timeout = '{$lockMs}ms'");
                    $connection->statement("SET LOCAL statement_timeout = '{$stmtMs}ms'");
                    $loaded->up($publishedTemplate);
                    $connection->statement('RESET ROLE');
                    $elapsedMs = max(0, intdiv(hrtime(true) - $stepStarted, 1_000_000));
                    $this->recordApplied($pdo, $entry, $elapsedMs);
                });

                return;
            }

            $connection->statement("SET lock_timeout = '{$lockMs}ms'");
            $connection->statement("SET statement_timeout = '{$stmtMs}ms'");
            try {
                $loaded->up($publishedTemplate);
            } finally {
                try {
                    $connection->statement('RESET statement_timeout');
                    $connection->statement('RESET lock_timeout');
                } catch (Throwable) {
                    // Preserve original migration failure.
                }
            }
        } finally {
            $manager->purge('tenant_direct');
            config(['database.connections.tenant_direct' => $previousConfig]);
            $manager->setDefaultConnection($previousDefault);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function runOutboxInstaller(
        ConnectionInterface $connection,
        PDO $pdo,
        IntegrationSchemaInstaller $installer,
        OutboxSchemaConfig $config,
        array $entry,
        int $lockMs,
        int $stmtMs,
    ): void {
        $stepStarted = hrtime(true);
        $connection->transaction(function () use ($connection, $pdo, $installer, $config, $entry, $lockMs, $stmtMs, $stepStarted): void {
            $connection->statement('SET LOCAL ROLE "feed_owner"');
            $connection->statement("SET LOCAL lock_timeout = '{$lockMs}ms'");
            $connection->statement("SET LOCAL statement_timeout = '{$stmtMs}ms'");
            $installer->installWithConfig(
                db: $connection,
                config: $config,
                roleMap: new OutboxRoleMap(
                    roleToCellMap: [
                        'crm_core_runtime' => 'crm',
                        'crm_core_worker' => 'crm',
                        'office_files_runtime' => 'files',
                        'office_files_worker' => 'files',
                        'messenger_runtime' => 'messenger',
                        'messenger_worker' => 'messenger',
                        'feed_runtime' => 'feed',
                        'feed_worker' => 'feed',
                        'ai_gateway_runtime' => 'ai',
                        'ai_gateway_worker' => 'ai',
                    ],
                    publisherRoles: [
                        'crm_core_runtime', 'crm_core_worker',
                        'office_files_runtime', 'office_files_worker',
                        'messenger_runtime', 'messenger_worker',
                        'feed_runtime', 'feed_worker',
                        'ai_gateway_runtime', 'ai_gateway_worker',
                    ],
                    workerRoles: [
                        'crm_core_worker', 'office_files_worker',
                        'messenger_worker', 'feed_worker', 'ai_gateway_worker',
                    ],
                    operatorRoles: ['feed_maintenance'],
                    readinessRoles: ['feed_runtime', 'feed_worker', 'feed_maintenance'],
                    utilityReadRoles: ['flexcrm_archiver', 'flexcrm_replicator'],
                    ownerRole: 'feed_owner',
                ),
            );
            $connection->statement('RESET ROLE');
            $elapsedMs = max(0, intdiv(hrtime(true) - $stepStarted, 1_000_000));
            $this->recordApplied($pdo, $entry, $elapsedMs);
        });
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function recordApplied(PDO $pdo, array $entry, int $elapsedMs): void
    {
        $stmt = $pdo->prepare(
            'SELECT meta.record_migration_applied_v1(?, ?, ?, ?, ?, ?, ?)',
        );
        $stmt->execute([
            (int) $entry['seq'],
            (string) $entry['migration_id'],
            (string) $entry['cell'],
            (string) $entry['phase'],
            (string) $entry['ddl_phase'],
            (string) $entry['checksum_sha256'],
            $elapsedMs,
        ]);
    }

    private function assertSessionIdentity(PDO $pdo, string $database, string $expectedMigratorRole): void
    {
        $row = $pdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS db,
                   session_user AS login_role,
                   pg_catalog.current_setting('server_version_num')::integer / 10000 AS pg_major
            SQL)->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)
            || ($row['db'] ?? null) !== $database
            || ($row['login_role'] ?? null) !== $expectedMigratorRole
            || (int) ($row['pg_major'] ?? 0) !== 19) {
            throw new RuntimeException(sprintf(
                'Expected PG 19 session as %s on %s; got role=%s db=%s major=%s.',
                $expectedMigratorRole,
                $database,
                (string) ($row['login_role'] ?? 'unknown'),
                (string) ($row['db'] ?? 'unknown'),
                (string) ($row['pg_major'] ?? '0'),
            ));
        }
    }
}
