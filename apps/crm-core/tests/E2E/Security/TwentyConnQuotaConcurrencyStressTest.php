<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Security;

use Closure;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\EntitlementsDatabaseFixture;
use FlexCrm\Modules\Entitlements\Application\Quotas\SeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PDO;
use PDOException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tariffler\Core\Data\Ref;
use Throwable;

require_once __DIR__.'/SixStageSecurityMatrixE2eTest.php';
require_once dirname(__DIR__, 5).'/apps/control-plane/tests/Feature/Entitlements/TarifflerSchemaAndS21Test.php';

#[Group('pg-integration')]
#[Group('e2e')]
final class TwentyConnQuotaConcurrencyStressTest extends SecurityHttpTestCase
{
    protected function departmentQuota(): string
    {
        return '5';
    }

    public function test_class_b_seats_and_company_capacity_remain_exact_under_twenty_workers(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $worker] = $fixture->boot();
            $app->make(TariffCatalogSeeder::class)->seed();
            $migrator = $app->make('migrator');
            $migrator->setConnection('control_plane');
            $paths = glob($app->databasePath('migrations/2026_01_01_0000{01,12,13}_*.php'), GLOB_BRACE);
            self::assertIsArray($paths);
            self::assertCount(3, $migrator->run($paths));
            $account = UuidV7::generate();
            $this->seedControlAccount($worker, $account);
            $space = $app['config']->get('tariffler.space_id');
            $seatPool = $this->seedPool($app, $worker, $space, $account, SeatOccupancyHandler::METRIC, 'seats', '5');
            $companyPool = $this->seedPool($app, $worker, $space, $account, 'org.companies.max', 'capacity', '3');
            $app['config']->set('database.connections.central', $app['config']->get('database.connections.pgsql'));
            $app['db']->purge('central');
            $protocol = new WireFixture();
            $app->instance(WireProtocol::class, $protocol->protocol('control-plane'));
            $runtime = $app['db']->connection('central');
            $redis = $app->make('redis')->connection('central');
            $redisInfo = $redis->command('info', ['server']);
            self::assertIsArray($redisInfo);
            self::assertStringStartsWith('7.', $redisInfo['redis_version']);
            PostgresIdentity::verify($runtime->getPdo(), $worker->getDatabaseName(), 'cp_runtime', restricted: true);

            foreach ([
                [SeatOccupancyHandler::METRIC, $seatPool, 3, 5],
                ['org.companies.max', $companyPool, 1, 3],
            ] as [$metric, $pool, $occupied, $ceiling]) {
                for ($i = 0; $i < $occupied; ++$i) {
                    self::assertSame([200, null], $this->acquire($app, $protocol, $account, $metric));
                }
                $baseline = $this->deadlocks($runtime);
                $this->disconnect($app);
                $workers = Concurrency::run(20, function (int $worker, Closure $ready) use ($app, $protocol, $account, $metric): array {
                    $db = $app['db']->connection('central');
                    $db->reconnectIfMissingConnection();
                    $pdo = $db->getPdo();
                    PostgresIdentity::verify($pdo, $db->getDatabaseName(), 'cp_runtime', restricted: true);
                    $ready($pdo);

                    return $this->acquire($app, $protocol, $account, $metric);
                });
                $this->assertCapacity($workers, $ceiling - $occupied, 200);
                self::assertSame((string) $ceiling, (string) $runtime->table('entitlements.trf_pool_balances')
                    ->where('pool_id', $pool)->selectRaw('held + used AS allocated')->value('allocated'));
                self::assertSame($baseline, $this->deadlocks($runtime));
            }
        } finally {
            $fixture->close();
        }
    }

    public function test_class_c_admits_three_with_no_rollback_leak_or_control_plane_sql(): void
    {
        $this->startSecurity();
        $proof = $this->activeProof();
        $this->warmEntitlement();
        $control = $this->controlDatabase();
        $control->statement('CREATE TABLE public.quota_probe (id integer PRIMARY KEY)');
        $physicalDatabase = $control->getDatabaseName();
        $denyControl = static fn () => throw new RuntimeException('Unexpected Class C Control Plane query.');
        $control->beforeExecuting($denyControl);
        $this->app['events']->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event) use ($physicalDatabase, $denyControl): void {
            if ($event->connection->getDatabaseName() === $physicalDatabase || $event->connection->getName() === 'central') {
                $event->connection->beforeExecuting($denyControl);
            }
        });

        $counter = fn () => $this->admin->table('access.acc_quota_counters')->where('company_id', self::COMPANY)
            ->where('metric_key', 'org.departments.active');
        $count = fn (): int => $this->admin->table('org.org_departments')->where('company_id', self::COMPANY)->whereNull('deleted_at')->count();
        $before = $counter()->value('current_count');
        self::assertSame(2, $count());
        try {
            $this->inRole($proof, fn () => $this->createDepartment(rollback: true));
            self::fail('The interrupted department creation committed.');
        } catch (RuntimeException $error) {
            self::assertSame('p37 rollback', $error->getMessage());
        }
        self::assertSame(2, $count());
        self::assertSame($before, $counter()->value('current_count'));

        $baseline = $this->deadlocks($this->admin);
        $this->disconnect($this->app);
        $results = Concurrency::run(20, function (int $worker, Closure $ready) use ($proof): array {
            return $this->inRole($proof, function () use ($ready): array {
                $ready($this->app['db']->connection('tenant')->getPdo());
                $deadline = hrtime(true) + 10_000_000_000;
                do {
                    try {
                        $this->createDepartment();

                        return [201, null];
                    } catch (WireError $error) {
                        if ($error->status !== 409 || $error->errorCode !== 'command_in_progress') {
                            return [$error->status, $error->errorCode];
                        }
                        usleep(random_int(1000, 10_000));
                    }
                } while (hrtime(true) < $deadline);

                throw new RuntimeException('Class C remained contended beyond its deadline.');
            });
        });
        $this->assertCapacity($results, 3, 201);
        self::assertSame(5, $count());
        self::assertSame('5', (string) $counter()->value('current_count'));
        self::assertSame($baseline, $this->deadlocks($this->admin));
        // The assertion itself is outside the Class C hot path.
        $control->reconnectIfMissingConnection();
        self::assertSame(0, (int) $control->getPdo()->query('SELECT count(*) FROM public.quota_probe')->fetchColumn());
    }

    public function test_concurrent_last_owner_revocations_leave_exactly_one_owner(): void
    {
        $this->startSecurity();
        $role = UuidV7::generate();
        $this->admin->table('access.acc_roles')->insert([
            'id' => $role, 'code' => 'company_owner', 'name' => 'Owner', 'is_system' => true,
            'scope_ceiling' => 'holding_all', 'hierarchy_rank' => 10,
        ]);
        $assignments = [$this->assign($role), $this->assign($role, $this->member)];
        $proof = $this->activeProof();
        $baseline = $this->deadlocks($this->admin);
        $this->disconnect($this->app);
        $results = Concurrency::run(2, function (int $index, Closure $ready) use ($proof, $assignments): array {
            return $this->inRole($proof, function () use ($assignments, $index, $ready): array {
                $ready($this->app['db']->connection('tenant')->getPdo());
                $tx = $this->app->make(OrgTransactionPort::class);
                try {
                    $tx->run(function () use ($tx, $assignments, $index): void {
                        $affected = $tx->connection()->table('access.acc_user_role_assignments')->where('id', $assignments[$index])
                            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
                        self::assertSame(1, $affected);
                    });

                    return ['committed', null];
                } catch (PDOException $error) {
                    $state = $error->errorInfo[0] ?? (string) $error->getCode();
                    $reason = $state === 'P0001' && str_contains($error->getMessage(), 'lockout_prevented.last_company_owner')
                        ? 'lockout_prevented.last_company_owner' : $error->getMessage();

                    return [$state, $reason];
                }
            });
        });
        self::assertEqualsCanonicalizing([['committed', null], ['P0001', 'lockout_prevented.last_company_owner']], $results);
        self::assertSame(1, $this->admin->table('access.acc_user_role_assignments')->whereIn('id', $assignments)->whereNull('revoked_at')->count());
        self::assertSame($baseline, $this->deadlocks($this->admin));
    }

    private function createDepartment(bool $rollback = false): void
    {
        $tx = $this->app->make(OrgTransactionPort::class);
        $quota = $this->app->make(LocalEntityCapPort::class)->prepare(self::ACCOUNT, 'org.department.create', 'org.departments.max');
        $id = UuidV7::generate();
        $label = OrgIdentifier::departmentLabel($id);
        $tx->run(function () use ($tx, $quota, $id, $label, $rollback): void {
            $quota->assertAndIncrement(self::COMPANY, 'org.departments.max');
            $tx->connection()->table('org.org_departments')->insert([
                'id' => $id, 'company_id' => self::COMPANY, 'label' => $label, 'path' => $label, 'name' => 'Quota '.$id,
            ]);
            if ($rollback) {
                throw new RuntimeException('p37 rollback');
            }
        });
    }

    private function assertCapacity(array $results, int $remaining, int $success): void
    {
        self::assertCount(20, $results);
        self::assertCount($remaining, array_filter($results, static fn (array $result): bool => $result === [$success, null]));
        self::assertCount(20 - $remaining, array_filter($results, static fn (array $result): bool => $result === [402, 'quota_exceeded']),
            json_encode($results, JSON_THROW_ON_ERROR));
    }

    private function acquire(Application $app, WireFixture $keys, string $account, string $metric): array
    {
        $seat = $metric === SeatOccupancyHandler::METRIC;
        $method = $seat ? 'acquire-seat' : 'acquire-capacity';
        $sender = $keys->protocol();
        $context = WireContext::fromClaims(array_replace(WireFixture::claims(), [
            'account_id' => $account, 'audience_cell' => 'control-plane', 'active_role_slug' => 'company_admin',
            'nonce' => bin2hex(random_bytes(16)),
        ]), $sender->headers, accountLevel: true);
        $operation = new WireOperation('cp.quotas.'.str_replace('-', '_', $method), 'POST',
            '/internal/v1/quotas/'.$method, accountLevel: true);
        $key = UuidV7::generate();
        $body = ['account_id' => $account, 'metric_key' => $metric] + ($seat
            ? ['seat_holder_id' => UuidV7::generate()] : ['resource_id' => UuidV7::generate(), 'delta' => 1]);
        $request = $sender->request($operation, $context, $key, $key, json_encode($body, JSON_THROW_ON_ERROR), 5000, WireFixture::TRACE);
        $http = Request::create($request->path, 'POST', content: $request->body);
        $http->headers->add($request->headers);
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($http);
        $kernel->terminate($http, $response);
        $receipt = $sender->verifyResponse($request, 'control-plane',
            new WireResponse($response->getStatusCode(), $response->headers->all(), $response->getContent()));

        return [$receipt->result->status, $receipt->result->problem->error_code ?? null];
    }

    private function seedControlAccount(Connection $db, string $account): void
    {
        $db->table('provisioning.cp_accounts')->insert([
            'id' => $account, 'slug' => 'p37-quota', 'signup_key' => $account, 'tenant_resource_ref' => 'pg:'.$account,
            'owner_identity_id' => WireFixture::ACTOR, 'org_mode' => 'holding', 'base_plan_version' => 'enterprise@1', 'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account, 'cluster_id' => UuidV7::generate(), 'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => WireFixture::INCARNATION, 'route_revision' => '1', 'recovery_generation' => str_repeat('a', 32),
            'route_state' => 'active', 'pooler_dsn_ref' => 'test:pooler', 'direct_dsn_ref' => 'test:direct',
        ]);
    }

    private function seedPool(Application $app, Connection $db, string $space, string $account, string $metric, string $mode, string $limit): string
    {
        $pool = UuidV7::generate();
        $meter = UuidV7::generate();
        $subject = new Ref('flexcrm', 'account', $account);
        $scope = ['space_id' => $space];
        $db->transaction(static function () use ($db, $scope, $pool, $meter, $metric, $mode, $limit, $subject): void {
            $db->table('entitlements.trf_meters')->insert($scope + [
                'id' => $meter, 'meter_key' => $metric, 'version' => '1', 'unit' => $mode === 'seats' ? 'seat' : 'company',
                'scale' => 0, 'aggregation' => $mode === 'seats' ? 'seat_occupancy' : 'additive', 'dimension_schema' => '{}',
                'handler_id' => 'seat', 'handler_version' => '1', 'digest' => str_repeat('0', 64),
            ]);
            $db->table('entitlements.trf_pools')->insert($scope + [
                'id' => $pool, 'pool_key' => 'p37-'.str_replace('.', '-', $metric), 'owner_ref' => $subject->key(),
                'meter_id' => $meter, 'mode' => $mode, 'calendar_ref' => (new Ref('flexcrm', 'calendar', 'test'))->key(),
                'calendar_version' => '1', 'calendar_rules' => '{}',
            ]);
            $db->table('entitlements.trf_pool_balances')->insert($scope + [
                'pool_id' => $pool, 'meter_id' => $meter, 'mode' => $mode, 'granted' => $limit,
            ]);
        });
        if ($mode === 'seats') {
            $actor = new Ref('flexcrm', 'service', 'provisioning');
            $authority = new Ref('flexcrm', 'authority', 'global_identity');
            $head = $scope + ['authority_ref' => $authority->key(), 'stream_scope_ref' => $subject->key(),
                'epoch' => 4, 'observed_through' => 9, 'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1'];
            $app['db']->connection('p31_maintenance')->table('entitlements.trf_authority_heads')->insert([
                $head + ['head_kind' => 'stream', 'scope_key' => '*'],
                $head + ['head_kind' => 'subject', 'scope_key' => $actor->key()],
            ]);
        }

        return $pool;
    }

    private function deadlocks(Connection $db): string
    {
        $db->selectOne('SELECT pg_catalog.pg_stat_clear_snapshot()', [], false);

        return (string) $db->scalar('SELECT deadlocks FROM pg_catalog.pg_stat_database WHERE datname = pg_catalog.current_database()', [], false);
    }

    private function disconnect(Application $app): void
    {
        foreach (array_keys($app['db']->getConnections()) as $name) {
            $app['db']->disconnect($name);
        }
        $app->make('redis')->purge('central');
        $app->make('redis')->purge('cache');
    }
}

final class Concurrency
{
    /** @param Closure(int, Closure(PDO): void): array $work */
    public static function run(int $count, Closure $work): array
    {
        $workers = [];
        try {
            for ($index = 0; $index < $count; ++$index) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                Assert::assertIsArray($pair);
                [$parent, $child] = $pair;
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    foreach ($workers as $socket) {
                        fclose($socket);
                    }
                    self::worker($child, $index, $work);
                }
                fclose($child);
                if ($pid < 1) {
                    fclose($parent);
                    throw new RuntimeException('Could not fork a quota worker.');
                }
                stream_set_timeout($parent, 20);
                $workers[$pid] = $parent;
            }
            $backendPids = [];
            foreach ($workers as $socket) {
                $line = self::line($socket);
                Assert::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $line, $line);
                $backendPids[] = $line;
            }
            Assert::assertCount($count, array_unique($backendPids), 'Each ready worker must be on a different PostgreSQL backend.');
            foreach ($workers as $socket) {
                Assert::assertSame(1, fwrite($socket, '1'));
            }
            $results = [];
            foreach ($workers as $pid => $socket) {
                $result = json_decode(self::line($socket), true, flags: JSON_THROW_ON_ERROR);
                Assert::assertArrayNotHasKey('failure', $result, json_encode($result, JSON_THROW_ON_ERROR));
                fclose($socket);
                pcntl_waitpid($pid, $status);
                unset($workers[$pid]);
                $results[] = $result;
            }

            return $results;
        } finally {
            foreach ($workers as $pid => $socket) {
                fclose($socket);
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    /** @param resource $socket */
    private static function line($socket): string
    {
        $line = fgets($socket);
        if (!is_string($line) || !str_ends_with($line, "\n")) {
            throw new RuntimeException('Worker closed its barrier or timed out before reporting evidence.');
        }

        return rtrim($line, "\n");
    }

    /** @param resource $socket */
    private static function worker($socket, int $index, Closure $work): never
    {
        stream_set_timeout($socket, 20);
        try {
            $ready = static function (PDO $pdo) use ($socket): void {
                $pid = $pdo->query('SELECT pg_catalog.pg_backend_pid()')->fetchColumn();
                fwrite($socket, $pid."\n");
                if (fread($socket, 1) !== '1') {
                    throw new RuntimeException('Quota start barrier closed.');
                }
            };
            $result = $work($index, $ready);
        } catch (Throwable $failure) {
            $result = ['failure' => $failure->getMessage(), 'sqlstate' => $failure instanceof PDOException
                ? ($failure->errorInfo[0] ?? (string) $failure->getCode()) : null];
        }
        fwrite($socket, json_encode($result, JSON_THROW_ON_ERROR)."\n");
        fclose($socket);
        // Inherited PHPUnit and Laravel shutdown handlers belong to the parent process.
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }
}
