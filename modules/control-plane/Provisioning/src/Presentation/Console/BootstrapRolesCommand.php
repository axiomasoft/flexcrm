<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use Illuminate\Console\Command;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

/**
 * Artisan command for idempotently provisioning the 28 PG 19 cluster roles and
 * executing the privileged DBA schema-default/definer-ownership bootstrap pass.
 */
final class BootstrapRolesCommand extends Command
{
    protected $signature = 'cp:roles:bootstrap
        {--database= : Optional target database to install DBA schema default privileges and definer ownership}
        {--plane=tenant : Database plane when --database is set (tenant|control)}
        {--passwords-json= : Path to JSON file mapping the 22 LOGIN role names to SCRAM passwords}
        {--json : Emit JSON result}';

    protected $description = 'Provision the 28 fixed PostgreSQL 19 cluster roles and privileged DBA grants';

    public function handle(ClusterRoleBootstrapper $bootstrapper = new ClusterRoleBootstrapper()): int
    {
        $passwordsPath = $this->option('passwords-json');
        $passwords = [];
        if (is_string($passwordsPath) && $passwordsPath !== '') {
            $raw = file_get_contents($passwordsPath);
            if (!is_string($raw)) {
                throw new RuntimeException("Cannot read passwords JSON file: {$passwordsPath}");
            }
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new RuntimeException('Passwords JSON must decode to a role => password map.');
            }
            $passwords = $decoded;
        } else {
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $role) {
                $val = getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
                if (is_string($val) && $val !== '') {
                    $passwords[$role] = $val;
                }
            }
        }

        $plane = (string) $this->option('plane');
        if (!in_array($plane, ['control', 'tenant'], true)) {
            throw new RuntimeException('The bootstrap plane must be control or tenant.');
        }

        $targetDb = $this->option('database');
        $dbName = is_string($targetDb) && $targetDb !== '' ? $targetDb : self::requireEnv('DB_DATABASE');
        $dbaPdo = self::connectDirectDba($dbName);

        $report = $bootstrapper->bootstrapClusterRoles($dbaPdo, $passwords);
        if (is_string($targetDb) && $targetDb !== '') {
            $schemas = $plane === 'control'
                ? ClusterRoleBootstrapper::CONTROL_SCHEMA_OWNERS
                : ClusterRoleBootstrapper::TENANT_SCHEMA_OWNERS;
            $partitioned = $plane === 'control' ? ['integration'] : ClusterRoleBootstrapper::PARTITIONED_TENANT_SCHEMAS;
            $bootstrapper->bootstrapDatabaseSchemaPrivileges($dbaPdo, $schemas, $partitioned);
            $bootstrapper->bootstrapDefinerFunctions($dbaPdo);
            $report['database_bootstrapped'] = $targetDb;
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Bootstrapped %d PG 19 cluster roles.', $report['roles_provisioned']));
        }

        return self::SUCCESS;
    }

    private static function connectDirectDba(string $database): PDO
    {
        $host = self::requireEnv('DB_HOST');
        $port = self::requireEnv('DB_PORT');
        $user = self::requireEnv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';
        if ($port !== '5432') {
            throw new RuntimeException('DBA role bootstrap must run over direct PostgreSQL port 5432.');
        }

        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$database};sslmode={$sslmode};connect_timeout=5",
            $user,
            is_string($password) ? $password : '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
                Pgsql::ATTR_DISABLE_PREPARES => true,
            ],
        );
    }

    private static function requireEnv(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException("Required explicit database environment variable missing: {$name}");
        }

        return $value;
    }
}
