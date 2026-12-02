<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\Schema\OutboxRoleMap;
use FlexChassis\Outbox\Schema\OutboxSchemaConfig;
use FlexChassis\Outbox\Schema\SchemaDdlBuilder;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Assert;
use Redis;

final class OutboxPgAndRedisTestSupport
{
    public static function pgDsn(): string
    {
        $dsn = getenv('PG_DSN');
        Assert::assertIsString($dsn, 'Set PG_DSN to a PostgreSQL 19 administration database for P1.4 integration tests.');
        Assert::assertNotSame('', trim($dsn));
        Assert::assertStringStartsWith('pgsql:', $dsn);

        return $dsn;
    }

    public static function dsnForDatabase(string $database): string
    {
        $dsn = self::pgDsn();
        if (preg_match('/(?:^|;)dbname=[^;]+/', $dsn) === 1) {
            return (string) preg_replace('/dbname=[^;]+/', 'dbname='.$database, $dsn, 1);
        }

        return rtrim($dsn, ';').';dbname='.$database;
    }

    public static function adminPdo(): PDO
    {
        $user = getenv('PG_USER');
        $password = getenv('PG_PASSWORD');

        return new PDO(
            self::pgDsn(),
            $user === false ? null : $user,
            $password === false ? null : $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ],
        );
    }

    public static function postgresConnection(
        string $database,
        ?string $user = null,
        ?string $password = null,
        string $connectionName = 'pgsql_outbox_test',
    ): PostgresConnection {
        $resolvedUser = $user ?? (getenv('PG_USER') === false ? null : (string) getenv('PG_USER'));
        $resolvedPass = $password ?? (getenv('PG_PASSWORD') === false ? null : (string) getenv('PG_PASSWORD'));

        $dsn = self::dsnForDatabase($database);
        $pdo = new PDO($dsn, $resolvedUser, $resolvedPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $conn = new PostgresConnection($pdo, $database, '', [
            'driver' => 'pgsql',
            'name' => $connectionName,
            'database' => $database,
        ]);
        $conn->setTransactionManager(new DatabaseTransactionsManager());

        return $conn;
    }

    public static function createTempDatabase(PDO $admin, string $prefix = 'p14_outbox_'): string
    {
        $dbName = $prefix.bin2hex(random_bytes(5));
        $admin->exec('CREATE DATABASE '.$dbName);

        return $dbName;
    }

    public static function dropTempDatabase(PDO $admin, string $database): void
    {
        $admin->exec('DROP DATABASE IF EXISTS '.$database.' WITH (FORCE)');
    }

    /**
     * Installs integration schema on a fresh disposable DB with session_user mapped so
     * Integration tests running as PG_USER or explicit cell roles pass cell validation cleanly.
     *
     * @param  array<string, string>|null  $roleToCellMap
     * @param  list<string>  $executeRoles
     * @param  list<string>  $workerRoles
     * @param  list<string>  $operatorRoles
     * @param  list<string>  $utilityReadRoles
     */
    public static function installIntegrationSchema(
        PostgresConnection $db,
        ?string $ownerRole = null,
        ?array $roleToCellMap = null,
        array $executeRoles = [],
        array $utilityReadRoles = [],
        ?string $migratorRole = null,
        ?string $maintenanceRole = null,
        ?DateTimeImmutable $anchorUtc = null,
        int $daysBefore = 3,
        int $daysAhead = 7,
        array $workerRoles = [],
        array $operatorRoles = [],
        array $readinessRoles = [],
        ?OutboxSchemaConfig $config = null,
    ): void {
        if ($roleToCellMap === null) {
            $sessionUserRow = $db->selectOne('SELECT session_user AS u');
            $sessionUser = is_object($sessionUserRow) && is_string($sessionUserRow->u ?? null)
                ? $sessionUserRow->u
                : 'postgres';

            $roleToCellMap = [
                $sessionUser => 'crm',
            ];
            if ($executeRoles === []) {
                $executeRoles = [$sessionUser];
            }
            if ($workerRoles === []) {
                $workerRoles = [$sessionUser];
            }
            if ($operatorRoles === []) {
                $operatorRoles = [$sessionUser];
            }
        }

        $resolvedConfig = $config ?? new OutboxSchemaConfig();
        $roleMap = new OutboxRoleMap(
            roleToCellMap: $roleToCellMap,
            publisherRoles: $executeRoles,
            workerRoles: $workerRoles,
            operatorRoles: $operatorRoles,
            readinessRoles: $readinessRoles,
            utilityReadRoles: $utilityReadRoles,
            ownerRole: $ownerRole,
            migratorRole: $migratorRole,
            maintenanceRole: $maintenanceRole,
        );

        $sql = (new SchemaDdlBuilder())->buildInstallSql(
            config: $resolvedConfig,
            roleMap: $roleMap,
            anchorUtc: $anchorUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
            daysBefore: $daysBefore,
            daysAhead: $daysAhead,
        );

        $db->transaction(static function () use ($db, $sql): void {
            $db->unprepared($sql);
        });
    }

    /**
     * @return array{host: string, port: int, password: ?string, database: int}
     */
    public static function redisConfig(): array
    {
        $dsn = getenv('REDIS_DSN');
        if (is_string($dsn) && trim($dsn) !== '') {
            $parts = parse_url(trim($dsn));
            Assert::assertIsArray($parts, 'Invalid REDIS_DSN format.');
            $host = $parts['host'] ?? '';
            Assert::assertNotSame('', $host, 'REDIS_DSN must include host.');
            $port = (int) ($parts['port'] ?? 6379);
            $password = isset($parts['pass']) ? (string) $parts['pass'] : null;

            return ['host' => $host, 'port' => $port, 'password' => $password, 'database' => 0];
        }

        $host = getenv('REDIS_HOST');
        Assert::assertIsString($host, 'Set REDIS_HOST (and optionally REDIS_PORT) or REDIS_DSN for P1.4 integration tests.');
        Assert::assertNotSame('', trim($host));

        $portRaw = getenv('REDIS_PORT');
        $port = ($portRaw !== false && trim($portRaw) !== '') ? (int) $portRaw : 6379;
        $passRaw = getenv('REDIS_PASSWORD');
        $password = ($passRaw !== false && $passRaw !== '') ? $passRaw : null;

        return ['host' => trim($host), 'port' => $port, 'password' => $password, 'database' => 0];
    }

    public static function connectRawRedis(): Redis
    {
        $cfg = self::redisConfig();
        $redis = new Redis();
        $connected = $redis->connect($cfg['host'], $cfg['port'], 2.0);
        Assert::assertTrue($connected, sprintf('Failed connecting to Redis at %s:%d', $cfg['host'], $cfg['port']));
        if ($cfg['password'] !== null) {
            Assert::assertTrue($redis->auth($cfg['password']), 'Redis AUTH failed.');
        }

        return $redis;
    }

    public static function deleteDirtySetKeys(Redis $redis, string $testPrefix, int $shardCount): void
    {
        for ($shard = 0; $shard < $shardCount; $shard++) {
            $redis->del(
                "{$testPrefix}:dirty:{{$shard}}",
                "{$testPrefix}:inflight:{{$shard}}",
                "{$testPrefix}:inflight:owners:{{$shard}}",
                "{$testPrefix}:quarantine:{{$shard}}",
                "{$testPrefix}:quarantine:failures:{{$shard}}",
                "{$testPrefix}:claim:cursor:{{$shard}}",
            );
        }
    }

    public static function redisClient(): PhpRedisDirtySetClient
    {
        return new PhpRedisDirtySetClient(connectedRedis: self::connectRawRedis());
    }
}
