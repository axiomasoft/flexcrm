<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Application\FleetMigrationRunner;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Concurrency;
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
        {--migrator-role= : Optional assertion of the release cell migrator role}
        {--deployment= : Trusted PHP fleet configuration file}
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

        $deploymentPath = $this->option('deployment');
        if ($deploymentPath !== null) {
            $deploymentPath = realpath($deploymentPath);
            if ($deploymentPath === false || !is_file($deploymentPath)) {
                throw new RuntimeException('Cannot read the fleet deployment configuration.');
            }
        }
        $deployment = self::loadDeployment($deploymentPath);
        [$migratorRole, $directConnector, $migrator] = self::releaseHooks($deployment, $releaseTag);
        $requestedRole = $this->option('migrator-role');
        if ($requestedRole !== null && $requestedRole !== $migratorRole) {
            throw new RuntimeException('The migrator role does not match the deployment release.');
        }

        $controlPdo = self::connectControl();
        $digestCalculator = $digest->calculateHex(...);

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
                migratorRole: $migratorRole,
            );
        } else {
            $provider = $deployment['health'] ?? null;
            if (!is_callable($provider)) {
                throw new RuntimeException('A fleet health provider is required for wave execution.');
            }
            $health = static function (string $wave, array $stats) use ($provider, $releaseTag): array {
                $sample = $provider($releaseTag, $wave, $stats);
                foreach (['error_rate', 'lock_timeout_rate', 'p99_increase_pct', 'standby_lag_seconds', 'iops_pct'] as $metric) {
                    $value = $sample[$metric] ?? null;
                    if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                        throw new RuntimeException("Missing or invalid fleet health metric {$metric}.");
                    }
                }

                return $sample;
            };
            $dispatch = static function (array $batch, string $claim) use (
                $releaseTag, $deploymentPath, $runner, $controlPdo, $directConnector, $migrator, $digestCalculator, $migratorRole,
            ): array {
                if (count($batch) === 1) {
                    return [$runner->runClaimedTarget(
                        $controlPdo, $releaseTag, $claim, $batch[0], $directConnector, $migrator, $digestCalculator, $migratorRole,
                    )];
                }
                $tasks = [];
                foreach ($batch as $target) {
                    $tasks[] = static fn (): array => RunFleetMigrationCommand::executeWorker($deploymentPath, $releaseTag, $claim, $target);
                }

                return Concurrency::driver('process')->run($tasks, timeout: 270);
            };
            $result = $runner->advance(
                $controlPdo, $releaseTag, $directConnector, $migrator, $digestCalculator, $health, ['dispatch' => $dispatch],
            );
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Fleet migration %s -> status %s', $releaseTag, $result['status']));
        }

        return ($result['http_status'] ?? 200) === 503 ? self::FAILURE : self::SUCCESS;
    }

    /** @internal Invoked by Laravel's process concurrency driver. */
    public static function executeWorker(?string $deploymentPath, string $releaseTag, string $claim, array $target): array
    {
        [$role, $connector, $migrator] = self::releaseHooks(self::loadDeployment($deploymentPath), $releaseTag);

        return (new FleetMigrationRunner())->runClaimedTarget(
            self::connectControl(), $releaseTag, $claim, $target, $connector, $migrator,
            (new SchemaDigestCalculator())->calculateHex(...), $role,
        );
    }

    private static function loadDeployment(?string $path): array
    {
        $configuration = $path === null ? config('provisioning.fleet') : require $path;
        if (!is_array($configuration)) {
            throw new RuntimeException('Missing provisioning.fleet deployment configuration.');
        }

        return $configuration;
    }

    private static function releaseHooks(array $deployment, string $tag): array
    {
        $release = $deployment['releases'][$tag] ?? [];
        $role = $release['migrator_role'] ?? null;
        $owner = is_string($role) ? (ClusterRoleBootstrapper::roleDefinitions()[$role]['member_of'] ?? null) : null;
        $migrator = $release['migrate'] ?? null;
        if ($owner === null || $role === 'cp_migrator' || !is_callable($migrator)) {
            throw new RuntimeException("Release {$tag} must declare a tenant migrator role and migration hook.");
        }

        $password = self::requireEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        $connector = static function (array $target, ?int $remainingMs = null) use ($deployment, $role, $password): PDO {
            // The route contains an opaque lookup key. Only deployment configuration supplies the server address.
            $endpoint = $deployment['direct_endpoints'][$target['cluster_id']][$target['direct_dsn_ref']] ?? null;
            if (!is_array($endpoint)) {
                throw new RuntimeException('No trusted direct :5432 endpoint matches the account route.');
            }
            $host = $endpoint['host'] ?? null;
            $port = $endpoint['port'] ?? null;
            $sslmode = $endpoint['sslmode'] ?? 'verify-full';
            $database = $target['database_name'];
            if (!is_string($host) || preg_match('/\A[a-z0-9][a-z0-9.-]*\z/i', $host) !== 1
                || !in_array($port, [5432, '5432'], true)
                || !in_array($sslmode, ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'], true)
                || preg_match('/\Aacc_(?:[0-9a-f]{16,32}|[0-9a-f]{16}_sim_[0-9a-f]{8})\z/', $database) !== 1) {
                throw new RuntimeException('No trusted direct :5432 endpoint matches the account route.');
            }

            $seconds = $remainingMs === null ? 5 : min(5, intdiv($remainingMs, 1000));
            if ($seconds < 2) {
                throw new RuntimeException('Insufficient JIT budget for a PostgreSQL connection.');
            }

            return self::connect($host, '5432', $database, $role, $password, $sslmode, $seconds);
        };

        return [$role, $connector, $migrator];
    }

    private static function connectControl(): PDO
    {
        $host = self::requireEnv('DB_HOST');
        $port = self::requireEnv('DB_PORT');
        $database = self::requireEnv('DB_DATABASE');
        $user = self::requireEnv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        $sslmode = getenv('DB_SSLMODE') ?: 'prefer';

        $pdo = self::connect($host, $port, $database, $user, is_string($password) ? $password : '', $sslmode, 5);
        $pdo->query("SELECT pg_catalog.set_config('lock_timeout', '500ms', false), pg_catalog.set_config('statement_timeout', '2s', false)");

        return $pdo;
    }

    private static function connect(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $sslmode,
        int $seconds,
    ): PDO {
        return new PDO(
            "pgsql:host={$host};port={$port};dbname={$database};sslmode={$sslmode};connect_timeout={$seconds}",
            $user,
            $password,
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
