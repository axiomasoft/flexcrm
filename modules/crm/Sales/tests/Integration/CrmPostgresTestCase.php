<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

abstract class CrmPostgresTestCase extends TestCase
{
    protected string $account;
    protected string $companyA;
    protected string $companyB;
    protected string $actor;

    protected function setUp(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('DB_HOST');
        $target = self::env('DB_DATABASE');
        $guard->assertEnvironmentAndHost($host);
        self::assertSame('account', $guard->kind($target, $guard->runId()));
        (new TestResourceGuard($guard, new PostgresCatalog($host, self::admin(...))))
            ->assertOwnedDestructiveTarget($target);
        [$this->account, $this->companyA, $this->companyB, $this->actor] = array_map(
            static fn (): string => UuidV7::generate(), range(1, 4),
        );
    }

    protected static function runtime(): PDO
    {
        $pdo = self::connect('crm_core_runtime', self::env('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'));
        PostgresIdentity::verify($pdo, self::env('DB_DATABASE'), 'crm_core_runtime', restricted: true);

        return $pdo;
    }

    protected static function admin(): PDO
    {
        return self::connect(self::env('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
    }

    protected function scope(PDO $pdo, ?string $company, string $mode = 'scoped'): void
    {
        self::sql($pdo, <<<'SQL'
            SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.company_mode', ?, true),
                set_config('flexcrm.actor_id', ?, true), set_config('flexcrm.active_role_id', ?, true)
            SQL, [$this->account, $company ?? '', $company === null ? '{}' : '{'.$company.'}', $mode, $this->actor, $this->actor]);
    }

    protected static function sql(PDO $pdo, string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    protected function expectSqlState(PDO $pdo, string $state, callable $work): void
    {
        $pdo->exec('SAVEPOINT crm_negative_test');
        try {
            $work();
            self::fail('Expected SQLSTATE '.$state);
        } catch (PDOException $error) {
            self::assertSame($state, $error->errorInfo[0]);
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT crm_negative_test');
            $pdo->exec('RELEASE SAVEPOINT crm_negative_test');
        }
    }

    private static function connect(string $role, string $password): PDO
    {
        return new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', self::env('DB_HOST'), (int) self::env('DB_PORT'),
            self::env('DB_DATABASE')), $role, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An owned PostgreSQL fixture must provide '.$key);
        }

        return $value;
    }
}
