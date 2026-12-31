<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use Illuminate\Console\Command;
use PDO;
use RuntimeException;

/**
 * Artisan command for idempotently provisioning the 33 PG 19 cluster roles and
 * executing the privileged DBA schema-default/definer-ownership bootstrap pass.
 */
final class BootstrapRolesCommand extends Command
{
    protected $signature = 'cp:roles:bootstrap
        {--database= : Optional target database to install DBA schema default privileges and definer ownership}
        {--plane=tenant : Database plane when --database is set (tenant|control)}
        {--passwords-json= : Path to JSON file mapping the 26 LOGIN role names to SCRAM passwords}
        {--json : Emit JSON result}';

    protected $description = 'Provision the 33 fixed PostgreSQL 19 cluster roles and privileged DBA grants';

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
        $dbName = is_string($targetDb) && $targetDb !== '' ? $targetDb : ConsoleDirectPdoHelper::requireEnv('DB_DATABASE');
        $dbaPdo = self::connectDirectDba($dbName);

        $report = $bootstrapper->bootstrapClusterRoles($dbaPdo, $passwords);
        if (is_string($targetDb) && $targetDb !== '') {
            $schemas = $plane === 'control'
                ? ClusterRoleBootstrapper::CONTROL_SCHEMA_OWNERS
                : ClusterRoleBootstrapper::TENANT_SCHEMA_OWNERS;
            $partitioned = $plane === 'control' ? ['cp_integration'] : ClusterRoleBootstrapper::PARTITIONED_TENANT_SCHEMAS;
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
        $host = ConsoleDirectPdoHelper::requireEnv('DB_HOST');
        $port = ConsoleDirectPdoHelper::requireEnv('DB_PORT');
        $user = ConsoleDirectPdoHelper::requireEnv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        $sslmode = ConsoleDirectPdoHelper::resolveSslMode();
        $allowEphemeralTestPort = getenv('APP_ENV') === 'testing'
            && in_array($host, ['127.0.0.1', 'localhost'], true)
            && ctype_digit($port)
            && $port !== '6432';
        if ($port !== '5432' && !$allowEphemeralTestPort) {
            throw new RuntimeException('DBA role bootstrap must run over direct PostgreSQL port 5432.');
        }

        return ConsoleDirectPdoHelper::connect($host, $port, $database, $user, is_string($password) ? $password : '', $sslmode);
    }
}
