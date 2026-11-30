<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Enforces the 4-factor conjunctive ownership predicate plus explicit confirmation
 * before allowing destructive migration down() execution.
 */
final class MigrationDownGuard
{
    private const string SIM_DB_PATTERN = '/^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$/';

    private static ?MigrationDownGuardConfig $defaultConfig = null;

    public static function configureDefault(?MigrationDownGuardConfig $config): void
    {
        self::$defaultConfig = $config;
    }

    /**
     * @param  (callable(string): ?string)|null  $envResolver
     * @param  (callable(string, mixed=): mixed)|null  $configResolver
     *
     * @throws UnsafeMigrationDownException
     */
    public static function assertAllowed(
        string $connection,
        ?MigrationDownGuardConfig $config = null,
        ?ConnectionInterface $dbConnection = null,
        ?callable $envResolver = null,
        ?callable $configResolver = null,
    ): void {
        $cfg = $config ?? self::$defaultConfig ?? self::resolveDefaultConfig($configResolver);
        $envGet = $envResolver ?? self::defaultEnvResolver();
        $cfgGet = $configResolver ?? self::defaultConfigResolver();

        $appEnv = (string) ($cfgGet('app.env') ?? $envGet('APP_ENV') ?? '');
        $host = (string) ($cfgGet("database.connections.{$connection}.host") ?? '');
        $db = (string) ($cfgGet("database.connections.{$connection}.database") ?? '');

        if ($db === '' && $dbConnection !== null) {
            $db = $dbConnection->getDatabaseName();
        }

        $rawAllowHosts = $envGet($cfg->allowedHostsEnvVar);
        $allowHosts = $rawAllowHosts !== null && trim($rawAllowHosts) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $rawAllowHosts))))
            : $cfg->defaultAllowedHosts;

        $runId = trim((string) ($envGet($cfg->runIdEnvVar) ?? ''));
        $confirmDb = (string) ($envGet($cfg->confirmDbEnvVar) ?? '');

        // Factor 1: strictly APP_ENV === 'testing'
        $okEnv = ($appEnv === 'testing');

        // Factor 2: canonical disposable sim or run-scoped test DB naming
        $okDb = $db !== '' && (
            preg_match(self::SIM_DB_PATTERN, $db) === 1
            || ($runId !== '' && str_starts_with($db, $cfg->prefix.'_test_'.$runId.'_'))
            || self::matchesExtraPattern($db, $cfg->extraDbNamePatterns)
        );

        // Factor 3: live ownership comment on the migration's current write database
        $resolvedDb = $dbConnection ?? self::resolveLaravelConnection($connection);
        $okComment = $runId !== '' && $resolvedDb !== null && self::verifyDbOwnershipComment(
            $resolvedDb,
            $cfg->prefix,
            $runId,
            $db,
        );

        // Factor 4: target DB host explicitly present in allowed test host list
        $okHost = $host !== '' && in_array($host, $allowHosts, true);

        // Explicit per-entrypoint confirmation matching exact target DB name
        $okConfirm = $db !== '' && $confirmDb !== '' && hash_equals($db, $confirmDb);

        if (! ($okEnv && $okDb && $okComment && $okHost && $okConfirm)) {
            throw new UnsafeMigrationDownException(sprintf(
                '4-factor MigrationDownGuard refused down() on [%s@%s/%s].',
                $appEnv,
                $host,
                $db,
            ), 99);
        }
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matchesExtraPattern(string $db, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $db) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function verifyDbOwnershipComment(
        ConnectionInterface $dbConnection,
        string $prefix,
        string $runId,
        string $expectedDb,
    ): bool {
        try {
            $row = $dbConnection->selectOne(
                <<<'SQL'
                    SELECT datname AS database_name,
                           pg_catalog.shobj_description(oid, 'pg_database') AS comment
                      FROM pg_catalog.pg_database
                     WHERE datname = pg_catalog.current_database()
                    SQL,
                [],
                false,
            );
        } catch (Throwable) {
            return false;
        }

        $result = (array) $row;
        $comment = $result['comment'] ?? null;

        if (($result['database_name'] ?? null) !== $expectedDb || ! is_string($comment)) {
            return false;
        }

        [$marker, $ownership] = array_pad(explode(':', $comment, 2), 2, '');
        $commentRunId = match ($marker) {
            $prefix.'-test-run' => explode(':', $ownership, 2)[0],
            $prefix.'_test_run' => explode(';', $ownership, 2)[0],
            default => '',
        };

        return hash_equals($runId, $commentRunId);
    }

    /**
     * @param  (callable(string, mixed=): mixed)|null  $configResolver
     */
    private static function resolveDefaultConfig(?callable $configResolver): MigrationDownGuardConfig
    {
        $cfgGet = $configResolver ?? self::defaultConfigResolver();
        $prefix = $cfgGet('app.guard_prefix');
        $runIdEnv = $cfgGet('app.guard_run_id_env');
        $hostsEnv = $cfgGet('app.guard_allowed_hosts_env');
        $confirmEnv = $cfgGet('app.guard_confirm_db_env');

        return new MigrationDownGuardConfig(
            prefix: is_string($prefix) && $prefix !== '' ? $prefix : 'app',
            runIdEnvVar: is_string($runIdEnv) && $runIdEnv !== '' ? $runIdEnv : 'TEST_RUN_ID',
            allowedHostsEnvVar: is_string($hostsEnv) && $hostsEnv !== '' ? $hostsEnv : 'TEST_ALLOWED_DB_HOSTS',
            confirmDbEnvVar: is_string($confirmEnv) && $confirmEnv !== '' ? $confirmEnv : 'CONFIRM_DESTRUCTIVE_DB',
        );
    }

    private static function resolveLaravelConnection(string $connection): ?ConnectionInterface
    {
        $dbFacade = 'Illuminate\\Support\\Facades\\DB';
        if (! class_exists($dbFacade)) {
            return null;
        }

        try {
            $resolved = $dbFacade::connection($connection);

            return $resolved instanceof ConnectionInterface ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return callable(string): ?string
     */
    private static function defaultEnvResolver(): callable
    {
        return static function (string $key): ?string {
            if (array_key_exists($key, $_ENV) && is_scalar($_ENV[$key])) {
                return (string) $_ENV[$key];
            }

            $value = getenv($key);

            return $value === false ? null : $value;
        };
    }

    /**
     * @return callable(string, mixed=): mixed
     */
    private static function defaultConfigResolver(): callable
    {
        return static function (string $key, mixed $default = null): mixed {
            if (function_exists('config')) {
                try {
                    return config($key, $default);
                } catch (Throwable) {
                    return $default;
                }
            }

            return $default;
        };
    }
}
