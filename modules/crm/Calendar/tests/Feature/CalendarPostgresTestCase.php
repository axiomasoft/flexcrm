<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Feature;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class CalendarPostgresTestCase extends TestCase
{
    protected string $account;
    protected string $company;
    protected string $actor;
    private string $dsn;
    private string $database;

    protected function setUp(): void
    {
        $host = self::env('DB_HOST');
        $this->database = self::env('DB_DATABASE');
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $guard->assertEnvironmentAndHost($host);
        self::assertSame('account', $guard->kind($this->database, $guard->runId()));
        $this->dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, (int) self::env('DB_PORT'), $this->database);
        $admin = new PDO($this->dsn, self::env('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        (new TestResourceGuard($guard, new PostgresCatalog($host, static fn (): PDO => $admin)))
            ->assertOwnedDestructiveTarget($this->database);
        $this->account = UuidV7::generate();
        $this->company = UuidV7::generate();
        $this->actor = UuidV7::generate();
    }

    protected function runtime(): PDO
    {
        $db = new PDO($this->dsn, 'crm_core_runtime', self::env('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        PostgresIdentity::verify($db, $this->database, 'crm_core_runtime', restricted: true);

        return $db;
    }

    protected function scope(PDO $db): void
    {
        $db->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '8s'");
        $statement = $db->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
            set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.actor_id', ?, true)");
        $statement->execute([$this->account, $this->company, '{'.$this->company.'}', $this->actor]);
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Calendar tests require an owned PostgreSQL fixture with '.$name.'.');
        }

        return $value;
    }
}
