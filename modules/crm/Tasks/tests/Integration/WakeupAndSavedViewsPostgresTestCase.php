<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

abstract class WakeupAndSavedViewsPostgresTestCase extends TestCase
{
    protected string $company;
    protected string $actor;
    protected string $account;
    protected string $incarnation;
    protected string $roleId;
    protected PostgresConnection $runtime;
    protected PostgresConnection $worker;
    protected PostgresConnection $admin;
    private string $dsn;

    protected function setUp(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('DB_HOST');
        $database = self::env('DB_DATABASE');
        $guard->assertEnvironmentAndHost($host);
        self::assertSame('account', $guard->kind($database, $guard->runId()));
        $this->dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, (int) self::env('DB_PORT'), $database);
        $connect = fn (string $role, string $password): PDO =>
            new PDO($this->dsn, $role, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin = $connect(self::env('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        (new TestResourceGuard($guard, new PostgresCatalog($host, static fn (): PDO => $admin)))
            ->assertOwnedDestructiveTarget($database);
        $this->admin = new PostgresConnection($admin, $database);
        $runtime = $connect('crm_core_runtime', self::env('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'));
        PostgresIdentity::verify($runtime, $database, 'crm_core_runtime', restricted: true);
        $this->runtime = new PostgresConnection($runtime, $database);
        $this->worker = $this->newWorkerConnection();
        $this->company = UuidV7::generate();
        $this->actor = UuidV7::generate();
        $this->account = UuidV7::generate();
        $this->incarnation = UuidV7::generate();
        $this->roleId = UuidV7::generate();
    }

    protected function tearDown(): void
    {
        if (isset($this->runtime, $this->company)) {
            $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
                $db->delete('DELETE FROM tasks.sys_wakeups WHERE company_id = ?', [$this->company]);
                $db->selectOne("SELECT set_config('flexcrm.manage_shared_views', 'on', true)");
                $db->delete('DELETE FROM tasks.sys_saved_views WHERE workspace_id = ?', [$this->company]);
                $db->delete("DELETE FROM tasks.sys_saved_view_scopes WHERE split_part(scope_key, ':', 1) = ?", [$this->company]);
            });
        }
    }

    /** @template T @param callable(PostgresConnection): T $work @return T */
    protected function tenantTx(PostgresConnection $db, callable $work, ?string $company = null, ?string $actor = null): mixed
    {
        $company ??= $this->company;
        $actor ??= $this->actor;

        return $db->transaction(function () use ($db, $work, $company, $actor): mixed {
            $db->selectOne(<<<'SQL'
                SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                    set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.actor_id', ?, true),
                    set_config('flexcrm.active_role_id', ?, true), set_config('flexcrm.manage_shared_views', 'off', true)
                SQL, [$this->account, $company, '{'.$company.'}', $actor, $this->roleId], false);

            return $work($db);
        });
    }

    protected function newWorkerConnection(): PostgresConnection
    {
        $db = new PDO($this->dsn, 'crm_core_worker', self::env('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = self::env('DB_DATABASE');
        PostgresIdentity::verify($db, $database, 'crm_core_worker', restricted: true);

        return new PostgresConnection($db, $database);
    }

    protected function scope(?string $actor = null): ScopeContext
    {
        return new ScopeContext('flexcrm', $this->account, $this->incarnation, $this->company, ScopeMode::Scoped,
            [$this->company], $actor ?? $this->actor, $this->roleId, SchemaSearchPath::from(['tasks', 'integration']),
            activeRoleSlug: 'owner', scopeGucNoun: 'company');
    }

    protected function job(WakeupTypeRegistry $type, string $key): WakeupSchedule
    {
        return new WakeupSchedule($type, $this->company.':'.$key, 'soc.post', $this->actor,
            new DateTimeImmutable('-1 hour'), (object) ['offset_hours' => 24]);
    }

    protected function assertSqlState(string $state, callable $work): void
    {
        try {
            $work();
            self::fail('Expected SQLSTATE '.$state);
        } catch (QueryException $error) {
            self::assertSame($state, $error->errorInfo[0]);
        }
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An owned PostgreSQL fixture must provide '.$name);
        }

        return $value;
    }
}
