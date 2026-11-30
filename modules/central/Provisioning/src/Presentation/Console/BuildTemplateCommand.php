<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\GoldenTemplateBuilder;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\LaravelTenantMigrationExecutor;
use Illuminate\Console\Command;
use PDO;
use RuntimeException;

/**
 * Artisan command building a fresh immutable Golden Template database (`template_flexcrm_vN`).
 */
final class BuildTemplateCommand extends Command
{
    protected $signature = 'cp:template:build
        {--template-version=1 : Target integer template version}
        {--template-db= : Explicit target template database name}
        {--recovery-generation= : Optional 32-hex template recovery generation}
        {--migrations= : JSON manifest of ordered cell Laravel migration paths}
        {--json : Emit JSON result}';

    protected $description = 'Build, verify, lock, and register a new immutable PG 19 Golden Template database';

    public function handle(GoldenTemplateBuilder $builder = new GoldenTemplateBuilder()): int
    {
        $version = (int) $this->option('template-version');
        $host = ConsoleDirectPdoHelper::requireEnv('DB_HOST');
        $port = ConsoleDirectPdoHelper::requireEnv('DB_PORT');
        $controlDb = ConsoleDirectPdoHelper::requireEnv('DB_DATABASE');
        $dbaUser = ConsoleDirectPdoHelper::requireEnv('DB_USERNAME');
        $dbaPassword = getenv('DB_PASSWORD');
        $sslmode = ConsoleDirectPdoHelper::resolveSslMode();

        if ($port !== '5432') {
            throw new RuntimeException('Golden template build requires direct PostgreSQL port 5432.');
        }

        $connect = static function (string $database, ?string $role = null) use ($host, $port, $dbaUser, $dbaPassword, $sslmode): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null
                ? (is_string($dbaPassword) ? $dbaPassword : '')
                : (string) (getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($role)) ?: '');
            if ($pass === '' && $role !== null) {
                throw new RuntimeException("Missing explicit password for role {$role}.");
            }

            return ConsoleDirectPdoHelper::connect($host, $port, $database, $user, $pass, $sslmode);
        };

        [$migrations, $expectedTables] = $this->orderedMigrations();
        $verifier = new CatalogVerifier();
        $dbaPdo = $connect($controlDb, null);
        $options = [
            'template_db_name' => $this->option('template-db') ?: null,
            'recovery_generation' => $this->option('recovery-generation') ?: null,
            'catalog_verifier' => static fn (PDO $pdo, string $target, bool $staging): array =>
                $verifier->verify($pdo, $target, $staging, expectedTables: $expectedTables),
            'auto_load_migrations' => (bool) config('packman.schema.auto_load_migrations', false),
        ];

        $result = $builder->build($dbaPdo, $dbaPdo, $connect, $version, $migrations, $options);

        if ($this->option('json')) {
            $output = [
                'template_id' => $result['template_id'],
                'version' => $result['version'],
                'db_name' => $result['db_name'],
                'schema_hash' => $result['schema_hash'],
                'schema_digest' => $result['schema_digest'],
                'verification' => $result['verification'],
            ];
            $this->line(json_encode($output, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Built template %s (digest %s).', $result['db_name'], $result['schema_digest']));
        }

        return self::SUCCESS;
    }

    /** @return array{list<array<string, mixed>>, list<array<string, string>>} */
    private function orderedMigrations(): array
    {
        $workspace = dirname(__DIR__, 6);
        $path = $this->option('migrations');
        $manifest = config('provisioning.template');
        if (is_string($path) && $path !== '') {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Cannot read the template migration manifest.');
            }
            $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        }
        $groups = $manifest['migrations'] ?? null;
        $tables = $manifest['expected_tables'] ?? null;
        if (!is_array($groups) || !array_is_list($groups) || $groups === []
            || !is_array($tables) || !array_is_list($tables) || $tables === []) {
            throw new RuntimeException('Template build requires ordered migrations and expected_tables in the deployment manifest.');
        }

        $steps = [];
        $seenPaths = [];
        foreach ($groups as $group) {
            $cell = $group['cell'] ?? null;
            $paths = $group['paths'] ?? null;
            if (!is_string($cell) || !isset(ClusterRoleCatalog::TENANT_ROLE_PREFIXES[$cell])
                || !is_array($paths) || !array_is_list($paths) || $paths === []) {
                throw new RuntimeException('Each migration group requires a tenant cell and ordered Laravel migration paths.');
            }

            $files = [];
            foreach ($paths as $entry) {
                $candidate = is_string($entry)
                    ? (str_starts_with($entry, '/') ? $entry : $workspace.'/'.$entry)
                    : null;
                $file = $candidate !== null ? realpath($candidate) : false;
                if ($file === false || !str_starts_with($file, $workspace.'/') || !is_file($file)
                    || !str_ends_with($file, '.php') || preg_match('~/(?:vendor|\.private-vendor|\.private)/~', $file) === 1
                    || isset($seenPaths[$file])) {
                    throw new RuntimeException('Migration paths must identify distinct first-party PHP files under the workspace.');
                }
                $seenPaths[$file] = true;
                $files[] = $file;
            }
            $steps[] = [
                'cell' => $cell,
                'paths' => $files,
                'runner' => static fn (PDO $pdo, string $database) => LaravelTenantMigrationExecutor::run($pdo, $database, $cell, $files),
            ];
        }

        foreach ($tables as $table) {
            if (!is_array($table)
                || preg_match('/\A[a-z_][a-z0-9_]*\z/', $table['schema_name'] ?? '') !== 1
                || preg_match('/\A[a-z_][a-z0-9_]*\z/', $table['table_name'] ?? '') !== 1
                || in_array($table['schema_name'], ['public', 'ext', 'information_schema'], true)
                || str_starts_with($table['schema_name'], 'pg_')) {
                throw new RuntimeException('Invalid expected tenant table in the template migration manifest.');
            }
        }

        return [$steps, $tables];
    }
}
