<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexCrm\Modules\Provisioning\Application\FleetMigrationRunner;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\DirectTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresFleetMigrationRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Concurrency;
use PDO;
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
        ?FleetMigrationRunner $runner = null,
        SchemaDigestCalculator $digest = new SchemaDigestCalculator(),
    ): int {
        $runner ??= self::defaultRunner();
        $releaseTag = (string) ($this->option('release-tag') ?? '');
        if ($releaseTag === '') {
            throw new RuntimeException('--release-tag is required.');
        }

        $deploymentOption = $this->option('deployment');
        $deploymentPath = is_string($deploymentOption) && $deploymentOption !== ''
            ? self::resolveDeploymentPath($deploymentOption)
            : null;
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
                $controlPdo, $accountId, $releaseTag, $directConnector, $migrator, $digestCalculator, migratorRole: $migratorRole,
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

    /**
     * @internal Invoked by Laravel's process concurrency driver.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    public static function executeWorker(?string $deploymentPath, string $releaseTag, string $claim, array $target): array
    {
        $verifiedPath = $deploymentPath !== null ? self::resolveDeploymentPath($deploymentPath) : null;
        [$role, $connector, $migrator] = self::releaseHooks(self::loadDeployment($verifiedPath), $releaseTag);

        return self::defaultRunner()->runClaimedTarget(
            self::connectControl(), $releaseTag, $claim, $target, $connector, $migrator,
            (new SchemaDigestCalculator())->calculateHex(...), $role,
        );
    }

    private static function defaultRunner(): FleetMigrationRunner
    {
        $repository = new PostgresFleetMigrationRepository();

        return new FleetMigrationRunner($repository, new DirectTenantMigrationExecutor($repository));
    }

    private static function resolveDeploymentPath(string $rawPath): string
    {
        $workspace = realpath(dirname(__DIR__, 6));
        $trustedRoots = $workspace !== false ? [$workspace] : [];
        $configuredDir = config('provisioning.fleet_deployment_dir');
        if (is_string($configuredDir) && $configuredDir !== '') {
            $resolvedDir = realpath($configuredDir);
            if ($resolvedDir !== false && is_dir($resolvedDir)) {
                $trustedRoots[] = $resolvedDir;
            }
        }
        $candidate = str_starts_with($rawPath, '/') || $workspace === false ? $rawPath : $workspace.'/'.$rawPath;
        $resolved = realpath($candidate);
        if ($resolved === false || !is_file($resolved) || !str_ends_with($resolved, '.php')
            || preg_match('~/(?:vendor|\.private-vendor|\.private)/~', $resolved) === 1) {
            throw new RuntimeException('Fleet deployment configuration must be a trusted PHP file.');
        }
        foreach ($trustedRoots as $root) {
            if (str_starts_with($resolved, rtrim($root, '/').'/')) {
                return $resolved;
            }
        }
        throw new RuntimeException('Fleet deployment configuration path is outside trusted directories.');
    }

    /** @return array<string, mixed> */
    private static function loadDeployment(?string $path): array
    {
        $configuration = $path === null ? config('provisioning.fleet') : require $path;
        if (!is_array($configuration)) {
            throw new RuntimeException('Missing provisioning.fleet deployment configuration.');
        }

        return $configuration;
    }

    /**
     * @param  array<string, mixed>  $deployment
     * @return array{string, callable, callable}
     */
    private static function releaseHooks(array $deployment, string $tag): array
    {
        $release = $deployment['releases'][$tag] ?? [];
        $role = $release['migrator_role'] ?? null;
        $owner = is_string($role) ? (ClusterRoleBootstrapper::roleDefinitions()[$role]['member_of'] ?? null) : null;
        $migrator = $release['migrate'] ?? null;
        if ($owner === null || $role === 'cp_migrator' || !is_callable($migrator)) {
            throw new RuntimeException("Release {$tag} must declare a tenant migrator role and migration hook.");
        }

        $password = ConsoleDirectPdoHelper::requireEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        $connector = static function (array $target, ?int $remainingMs = null) use ($deployment, $role, $password): PDO {
            // The route contains an opaque lookup key. Only deployment configuration supplies the server address.
            $endpoint = $deployment['direct_endpoints'][$target['cluster_id']][$target['direct_dsn_ref']] ?? null;
            if (!is_array($endpoint)) {
                throw new RuntimeException('No trusted direct :5432 endpoint matches the account route.');
            }
            $host = $endpoint['host'] ?? null;
            $port = $endpoint['port'] ?? null;
            $sslmode = ConsoleDirectPdoHelper::resolveSslMode(is_string($endpoint['sslmode'] ?? null) ? $endpoint['sslmode'] : 'verify-full');
            $database = $target['database_name'];
            if (!is_string($host) || preg_match('/\A[a-z0-9][a-z0-9.-]*\z/i', $host) !== 1
                || !in_array($port, [5432, '5432'], true)
                || preg_match('/\Aacc_(?:[0-9a-f]{16,32}|[0-9a-f]{16}_sim_[0-9a-f]{8})\z/', $database) !== 1) {
                throw new RuntimeException('No trusted direct :5432 endpoint matches the account route.');
            }

            if ($remainingMs !== null && $remainingMs < 1000) {
                throw new RuntimeException('Insufficient JIT budget for a PostgreSQL connection.');
            }
            $seconds = $remainingMs === null ? 5 : max(1, min(5, intdiv($remainingMs, 1000)));

            return ConsoleDirectPdoHelper::connect($host, '5432', $database, $role, $password, $sslmode, $seconds);
        };

        return [$role, $connector, $migrator];
    }

    private static function connectControl(): PDO
    {
        $host = ConsoleDirectPdoHelper::requireEnv('DB_HOST');
        $port = ConsoleDirectPdoHelper::requireEnv('DB_PORT');
        $database = ConsoleDirectPdoHelper::requireEnv('DB_DATABASE');
        $user = ConsoleDirectPdoHelper::requireEnv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        $sslmode = ConsoleDirectPdoHelper::resolveSslMode();

        $pdo = ConsoleDirectPdoHelper::connect($host, $port, $database, $user, is_string($password) ? $password : '', $sslmode, 5);
        $pdo->query("SELECT pg_catalog.set_config('lock_timeout', '500ms', false), pg_catalog.set_config('statement_timeout', '2s', false)");

        return $pdo;
    }
}
