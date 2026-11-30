<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Quotas;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapGuard;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapLimiter;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\QuotaCounterReconciler;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\RedisGcraRateLimiter;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Redis\Connections\PhpRedisConnection;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class ClassCLocalEntityCapRaceTest extends OrgHttpPostgresTestCase
{
    protected function departmentQuota(): string
    {
        return '5';
    }

    public function test_twenty_parallel_inserts_preserve_the_local_cap_and_report_drift(): void
    {
        $control = $this->controlDatabase();
        $control->statement('CREATE TABLE public.quota_probe (id integer PRIMARY KEY)');
        $denyControlSql = static fn () => throw new RuntimeException('Class C attempted Control Plane SQL.');
        $control->beforeExecuting($denyControlSql);
        $this->app['events']->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event) use ($denyControlSql): void {
            if ($event->connection->getName() === 'central') {
                $event->connection->beforeExecuting($denyControlSql);
            }
        });
        self::assertSame(2, $this->departmentCount());
        try {
            $this->createDepartment(rollBack: true);
            self::fail('The injected rollback must escape the transaction.');
        } catch (RuntimeException $error) {
            self::assertSame('injected rollback', $error->getMessage());
        }
        self::assertSame(2, $this->departmentCount());
        self::assertNull($this->counter()->value('current_count'));

        foreach (array_keys($this->app['db']->getConnections()) as $connection) {
            $this->app['db']->disconnect($connection);
        }
        $workers = [];
        $admitted = 0;
        try {
            for ($i = 0; $i < 20; $i++) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                self::assertIsArray($pair);
                [$parent, $child] = $pair;
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    foreach ($workers as $socket) {
                        fclose($socket);
                    }
                    $this->runWorker($child);
                }
                fclose($child);
                self::assertGreaterThan(0, $pid);
                stream_set_timeout($parent, 20);
                $workers[$pid] = $parent;
            }
            foreach ($workers as $socket) {
                self::assertSame(1, fwrite($socket, '1'));
            }
            foreach ($workers as $pid => $socket) {
                $outcome = stream_get_contents($socket);
                fclose($socket);
                pcntl_waitpid($pid, $status);
                unset($workers[$pid]);
                self::assertContains($outcome, ['201', '402 quota_exceeded', '409 command_in_progress']);
                $admitted += (int) ($outcome === '201');
            }
        } finally {
            foreach ($workers as $pid => $socket) {
                fclose($socket);
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }

        self::assertGreaterThan(0, $admitted);
        self::assertLessThanOrEqual(3, $admitted);
        self::assertSame(2 + $admitted, $this->departmentCount());
        self::assertSame((string) (2 + $admitted), (string) $this->counter()->value('current_count'));
        for ($i = $admitted; $i < 3; $i++) {
            $this->createDepartment();
        }
        try {
            $this->createDepartment();
            self::fail('A sixth department passed the cap.');
        } catch (WireError $error) {
            self::assertSame([402, 'quota_exceeded'], [$error->status, $error->errorCode]);
        }

        self::assertSame(5, $this->departmentCount());
        self::assertSame('5', (string) $this->counter()->value('current_count'));
        // Inspect the isolated control database through its original test connection.
        $control->reconnect();
        self::assertSame(0, (int) $control->getPdo()->query('SELECT count(*) FROM public.quota_probe')->fetchColumn());
        $this->assertDrift();
        self::assertInstanceOf(LocalEntityCapLimiter::class, $this->app->make(LocalEntityCapPort::class));
        $this->controlPlane(static fn (): never => self::fail('Class C HTTP enforcement should not call Control Plane mutations.'));
        $overCap = $this->request('POST', '/api/v1/org/departments', ['name' => 'Sixth Department'], ['Idempotency-Key' => 'sixth-dept']);
        self::assertSame('quota_exceeded', self::json($overCap, 402)['error_code']);
    }

    public function test_rate_denial_is_tenant_scoped_and_includes_retry_after(): void
    {
        $redis = $this->createMock(PhpRedisConnection::class);
        $redis->expects(self::once())->method('eval')->with(
            self::stringContains("redis.call('TIME')"), 1, 't:'.self::ACCOUNT.':rate:gcra:v1:'.hash('sha256', 'uploads'), 1_000_000, 3,
        )->willReturn(2);
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        try {
            (new RedisGcraRateLimiter($redis, $db))->consume(self::ACCOUNT, 'uploads', 1_000_000, 3);
            self::fail('The Redis denial was accepted.');
        } catch (WireError $error) {
            self::assertSame(['rate_limit_exceeded', 429, 2], [$error->errorCode, $error->status, $error->retryAfter]);
        }
    }

    /** @param resource $socket */
    private function runWorker($socket): never
    {
        try {
            if (fread($socket, 1) !== '1') {
                throw new RuntimeException('The race barrier closed.');
            }
            $this->createDepartment();
            $outcome = '201';
        } catch (WireError $error) {
            $outcome = $error->status.' '.$error->errorCode;
        } catch (Throwable $error) {
            $outcome = $error->getMessage();
        }
        fwrite($socket, $outcome);
        fclose($socket);
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }

    private function createDepartment(bool $rollBack = false): void
    {
        $this->tenant(function () use ($rollBack): void {
            /** @var PgOrgTransactionManager $transactions */
            $transactions = $this->app->make(OrgTransactionPort::class);
            $connections = $this->app->make(PgConnectionResolver::class);
            $tariffs = $this->createStub(TariffGatePort::class);
            $tariffs->method('limitFor')->willReturn('5');
            $quota = LocalEntityCapGuard::prepare($transactions, $tariffs, self::ACCOUNT,
                'org.department.create', 'org.departments.max');
            $transactions->run(function () use ($connections, $quota, $rollBack): void {
                $quota->assertAndIncrement(Uuid::fromString(self::COMPANY), 'org.departments.max');
                $id = UuidV7::generate();
                $label = OrgIdentifier::departmentLabel($id);
                $connections->connection()->table('org.org_departments')->insert([
                    'id' => $id, 'company_id' => self::COMPANY, 'label' => $label, 'path' => $label, 'name' => 'Race '.$id,
                ]);
                if ($rollBack) {
                    throw new RuntimeException('injected rollback');
                }
            });
        });
    }

    private function departmentCount(): int
    {
        return $this->admin->table('org.org_departments')->where('company_id', self::COMPANY)->whereNull('deleted_at')->count();
    }

    private function counter(): \Illuminate\Database\Query\Builder
    {
        return $this->admin->table('access.acc_quota_counters')->where('company_id', self::COMPANY)
            ->where('metric_key', 'org.departments.active');
    }

    private function assertDrift(): void
    {
        $this->counter()->update(['current_count' => 4]);
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $this->app['config']->set('database.connections.quota_worker', array_replace($this->admin->getConfig(), [
            'username' => 'crm_core_worker', 'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'),
        ]));
        $worker = $this->app['db']->connection('quota_worker');
        $scope = $this->tenant(fn () => $this->app->make(OrgTransactionPort::class)->run(
            fn () => $this->app->make(OrgTransactionPort::class)->scope(),
        ));
        $guard = new TenantSqlGuard();
        $connections = new PgConnectionResolver($worker, $guard);
        $transactions = new PgOrgTransactionManager($connections,
            static fn (callable $work): mixed => TenantSqlTransaction::run($worker, $scope,
                static fn (Connection $db): mixed => $guard->within($db, $scope, $work)), $guard);
        $reconciler = new QuotaCounterReconciler($transactions);

        self::assertSame('1', $reconciler->reconcileDepartments(self::ACCOUNT, Uuid::fromString(self::COMPANY)));
        $observed = $this->counter()->first();
        self::assertSame('1', (string) $observed->last_drift_delta);
        self::assertNotNull($observed->reconciled_at);
        self::assertSame('4', (string) $observed->current_count);
    }
}
