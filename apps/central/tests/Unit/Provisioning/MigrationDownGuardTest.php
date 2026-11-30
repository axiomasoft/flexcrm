<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\UnsafeMigrationDownException;
use Illuminate\Database\ConnectionInterface;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MigrationDownGuardTest extends TestCase
{
    private const string DATABASE = 'flexcrm_test_1122aabb_cp';
    private const string COMMENT = 'flexcrm-test-run:1122aabb:kind=cp:pid=42';
    private const string HOST = '127.0.0.1';

    public function test_all_migration_connections_use_one_pinned_postgres_endpoint(): void
    {
        $environment = $_ENV;
        $server = $_SERVER;
        $_ENV['DB_USERNAME'] = $_SERVER['DB_USERNAME'] = 'cp_migrator';
        $_ENV['DB_URL'] = $_SERVER['DB_URL'] = 'postgresql://cp_migrator@catalog.test:5440/flexcrm_control?search_path=public';
        try {
            $connections = (require dirname(__DIR__, 3).'/config/database.php')['connections'];
            foreach (['pgsql', 'control_plane', 'tenant_pg_catalog'] as $name) {
                $connection = $connections[$name];
                self::assertSame('catalog.test', $connection['host']);
                self::assertSame('flexcrm_control', $connection['database']);
                self::assertSame('cp_migrator', $connection['username']);
                self::assertTrue($connection['options'][Pgsql::ATTR_DISABLE_PREPARES]);
                self::assertFalse($connection['options'][PDO::ATTR_PERSISTENT]);
                self::assertFalse($connection['options'][PDO::ATTR_EMULATE_PREPARES]);
                self::assertStringNotContainsString('public', $connection['search_path']);
            }
            self::assertSame('provisioning,pg_temp', $connections['tenant_pg_catalog']['search_path']);
        } finally {
            $_ENV = $environment;
            $_SERVER = $server;
        }
    }

    #[DataProvider('allowedTargets')]
    public function test_accepts_only_owned_targets(string $environment, string $database): void
    {
        $this->check($environment, self::HOST, $database, $database, $database, self::COMMENT, true);
    }

    public static function allowedTargets(): iterable
    {
        yield 'local' => ['local', self::DATABASE];
        yield 'testing' => ['testing', self::DATABASE];
        yield 'staging' => ['staging', self::DATABASE];
        yield 'disposable build template' => ['testing', 'template_flexcrm_build_1122aabb'];
    }

    #[DataProvider('refusedTargets')]
    public function test_each_factor_can_refuse_the_target(
        string $environment,
        string $host,
        string $database,
        ?string $confirm,
        ?string $connectedDatabase,
        ?string $comment,
        bool $probe = false,
    ): void {
        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        $this->check($environment, $host, $database, $confirm, $connectedDatabase, $comment, $probe);
    }

    public static function refusedTargets(): iterable
    {
        yield 'production' => ['production', self::HOST, self::DATABASE, self::DATABASE, self::DATABASE, self::COMMENT];
        yield 'host outside allowlist' => ['testing', 'prod.internal', self::DATABASE, self::DATABASE, self::DATABASE, self::COMMENT];
        yield 'live database name' => ['testing', self::HOST, 'flexcrm_control', 'flexcrm_control', 'flexcrm_control', self::COMMENT];
        yield 'malformed test name' => ['testing', self::HOST, 'flexcrm_test_1122aab_cp', 'flexcrm_test_1122aab_cp', 'flexcrm_test_1122aab_cp', self::COMMENT];
        yield 'missing ownership comment' => ['testing', self::HOST, self::DATABASE, self::DATABASE, self::DATABASE, null, true];
        yield 'unowned comment' => ['testing', self::HOST, self::DATABASE, self::DATABASE, self::DATABASE, 'foreign-test-run:1122aabb', true];
        yield 'empty ownership marker' => ['testing', self::HOST, self::DATABASE, self::DATABASE, self::DATABASE, 'flexcrm-test-run:', true];
        yield 'wrong confirmation' => ['testing', self::HOST, self::DATABASE, 'another_db', self::DATABASE, self::COMMENT];
        yield 'missing confirmation' => ['testing', self::HOST, self::DATABASE, null, self::DATABASE, self::COMMENT];
        yield 'live connection points elsewhere' => ['testing', self::HOST, self::DATABASE, self::DATABASE, 'flexcrm_control', self::COMMENT, true];
        yield 'ownership query failed' => ['testing', self::HOST, self::DATABASE, self::DATABASE, null, null, true];
    }

    private function check(
        string $environment,
        string $host,
        string $database,
        ?string $confirm,
        ?string $connectedDatabase,
        ?string $comment,
        bool $probe,
    ): void {
        $config = require dirname(__DIR__, 3).'/config/database.php';
        $values = [
            'app.env' => $environment,
            'database.connections.control_plane.host' => $host,
            'database.connections.control_plane.database' => $database,
            'database.connections.control_plane.migration_down_guard' => $config['connections']['control_plane']['migration_down_guard'],
            'flexcrm.guards.destructive_host_allowlist' => [self::HOST],
        ];
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getDatabaseName')->willReturn($database);
        $query = $connection->expects($probe ? $this->once() : $this->never())->method('selectOne');
        if ($probe) {
            $query->with($this->callback(static fn (string $sql): bool =>
                str_contains($sql, 'pg_catalog.current_database()') && str_contains($sql, 'pg_catalog.shobj_description')
            ), [], false);
            if ($connectedDatabase === null) {
                $query->willThrowException(new RuntimeException('Database unavailable.'));
            } else {
                $query->willReturn((object) ['database_name' => $connectedDatabase, 'comment' => $comment]);
            }
        }

        MigrationDownGuard::assertAllowed(
            'control_plane',
            dbConnection: $connection,
            envResolver: static fn (string $name): ?string => $name === 'FLEXCRM_CONFIRM_DESTRUCTIVE_DB' ? $confirm : null,
            configResolver: static fn (string $key, mixed $default = null): mixed => $values[$key] ?? $default,
        );
    }
}
