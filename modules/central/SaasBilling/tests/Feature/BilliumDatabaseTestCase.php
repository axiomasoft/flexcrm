<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class BilliumDatabaseTestCase extends TestCase
{
    final protected function connect(string $role): PDO
    {
        $config = TestGuardConfig::forPrefix('flexcrm');
        $host = $this->requiredEnv('FLEXCRM_DB_CONTROL_HOST');
        $port = $this->requiredEnv('FLEXCRM_DB_CONTROL_PORT');
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $config->assertEnvironmentAndHost($host);
        self::assertSame('cp', $config->kind($database, $config->runId()));
        self::assertMatchesRegularExpression('/\A[0-9]{1,5}\z/', $port);
        $password = $role === 'cp_migrator'
            ? $this->requiredEnv('FLEXCRM_DB_CONTROL_PASSWORD')
            : $this->requiredEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", $role, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        PostgresIdentity::verify($pdo, $database, $role, restricted: true);
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        (new TestResourceGuard($config, new PostgresCatalog($host, static fn (): PDO => $pdo)))
            ->assertOwnedDestructiveTarget($database);
        $pdo->exec("SET search_path = billing, ext, pg_temp; SET lock_timeout = '2s'; SET statement_timeout = '10s'");

        return $pdo;
    }

    final protected function owner(): PostgresConnection
    {
        $pdo = $this->connect('cp_migrator');
        $pdo->exec('SET ROLE cp_owner');

        return new PostgresConnection($pdo, (string) $pdo->query('SELECT current_database()')->fetchColumn());
    }

    private function requiredEnv(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, "Required PostgreSQL test setting {$name}");
        self::assertNotSame('', $value, "Required PostgreSQL test setting {$name}");

        return $value;
    }
}
