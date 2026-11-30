<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\GoldenTemplateBuilder;
use Illuminate\Console\Command;
use PDO;
use Pdo\Pgsql;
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
        {--retire-previous : Retire previous ready template versions}
        {--json : Emit JSON result}';

    protected $description = 'Build, verify, lock, and register a new immutable PG 19 Golden Template database';

    public function handle(GoldenTemplateBuilder $builder = new GoldenTemplateBuilder()): int
    {
        $version = (int) $this->option('template-version');
        $host = self::requireEnv('DB_HOST');
        $port = self::requireEnv('DB_PORT');
        $controlDb = self::requireEnv('DB_DATABASE');
        $dbaUser = self::requireEnv('DB_USERNAME');
        $dbaPassword = getenv('DB_PASSWORD');
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';

        if ((int) $port === 6432) {
            throw new RuntimeException('Golden template build requires direct PostgreSQL port (not pooler 6432).');
        }

        $connect = static function (string $database, ?string $role = null) use ($host, $port, $dbaUser, $dbaPassword, $sslmode): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null
                ? (is_string($dbaPassword) ? $dbaPassword : '')
                : (string) (getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($role)) ?: '');
            if ($pass === '' && $role !== null) {
                throw new RuntimeException("Missing explicit password for role {$role}.");
            }

            return new PDO(
                "pgsql:host={$host};port={$port};dbname={$database};sslmode={$sslmode};connect_timeout=5",
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                    Pgsql::ATTR_DISABLE_PREPARES => true,
                ],
            );
        };

        $dbaPdo = $connect($controlDb, null);
        $options = [
            'template_db_name' => $this->option('template-db') ?: null,
            'recovery_generation' => $this->option('recovery-generation') ?: null,
            'retire_previous' => (bool) $this->option('retire-previous'),
            'auto_load_migrations' => (bool) config('packman.schema.auto_load_migrations', false),
        ];

        $result = $builder->build($dbaPdo, $dbaPdo, $connect, $version, [], $options);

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

    private static function requireEnv(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException("Required explicit database environment variable missing: {$name}");
        }

        return $value;
    }
}
