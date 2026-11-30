<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Application\FleetMigrationRunner;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use Illuminate\Console\Command;
use PDO;
use Pdo\Pgsql;
use RuntimeException;

/**
 * Artisan command advancing canary fleet migrations (`canary_1 -> canary_10 -> rolling_100`)
 * or executing dormant DB JIT migrations within a 15s SLA.
 */
final class RunFleetMigrationCommand extends Command
{
    protected $signature = 'cp:fleet:tick
        {--release-tag= : Target fleet migration release tag}
        {--account-id= : Optional dormant account UUID for JIT migration}
        {--jit : Run dormant account JIT migration instead of wave advance}
        {--migrator-role=crm_core_migrator : Direct *_migrator role for tenant DDL}
        {--json : Emit JSON result}';

    protected $description = 'Advance canary fleet rolling migrations or run dormant JIT migration over direct :5432';

    public function handle(
        FleetMigrationRunner $runner = new FleetMigrationRunner(),
        SchemaDigestCalculator $digest = new SchemaDigestCalculator(),
    ): int {
        $releaseTag = (string) ($this->option('release-tag') ?? '');
        if ($releaseTag === '') {
            throw new RuntimeException('--release-tag is required.');
        }

        $controlPdo = self::connectControl();
        $migratorRole = (string) $this->option('migrator-role');
        $migratorPassword = getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($migratorRole));
        if (!is_string($migratorPassword) || $migratorPassword === '') {
            throw new RuntimeException("Explicit password required for migrator role {$migratorRole}.");
        }

        $directConnector = static function (array $target) use ($migratorRole, $migratorPassword): PDO {
            $parsed = parse_url((string) $target['direct_dsn_ref']);
            $host = is_array($parsed) && isset($parsed['host']) ? (string) $parsed['host'] : self::requireEnv('DB_HOST');
            $port = is_array($parsed) && isset($parsed['port']) ? (string) $parsed['port'] : self::requireEnv('DB_PORT');
            if ((int) $port === 6432) {
                throw new RuntimeException('Fleet migration direct connector refuses pooled port 6432.');
            }
            $db = (string) $target['database_name'];
            $sslmode = getenv('DB_SSLMODE') ?: 'prefer';

            return new PDO(
                "pgsql:host={$host};port={$port};dbname={$db};sslmode={$sslmode};connect_timeout=5",
                $migratorRole,
                $migratorPassword,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                    Pgsql::ATTR_DISABLE_PREPARES => true,
                ],
            );
        };

        $migrator = static function (PDO $tenantPdo, array $target): void {
            // Live migration steps are bound by deployment release hooks; default tick executes no-op digest verify.
            unset($tenantPdo, $target);
        };
        $digestCalculator = static fn (PDO $tenantPdo): string => $digest->calculateHex($tenantPdo);

        if ($this->option('jit')) {
            $accountId = (string) ($this->option('account-id') ?? '');
            if ($accountId === '') {
                throw new RuntimeException('--account-id is required when --jit is set.');
            }
            $result = $runner->migrateDormantJustInTime(
                $controlPdo,
                $accountId,
                $releaseTag,
                $directConnector,
                $migrator,
                $digestCalculator,
            );
        } else {
            $result = $runner->advance($controlPdo, $releaseTag, $directConnector, $migrator, $digestCalculator);
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Fleet migration %s -> status %s', $releaseTag, $result['status']));
        }

        return ($result['http_status'] ?? 200) === 503 ? self::FAILURE : self::SUCCESS;
    }

    private static function connectControl(): PDO
    {
        $host = self::requireEnv('DB_HOST');
        $port = self::requireEnv('DB_PORT');
        $database = self::requireEnv('DB_DATABASE');
        $user = self::requireEnv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';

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
