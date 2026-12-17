<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Quotas;

use Closure;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\EntitlementsDatabaseFixture;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerCapacityQuotaHandler as CapacityQuotaHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerSeatOccupancyHandler as SeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerStorageGaugeRecorder as StorageGaugeRecorder;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Meters\SeatOccupancy;

require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';
require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('pg-integration')]
final class ClassBSeatCustodyRaceTest extends TestCase
{
    public function test_ten_contending_holders_can_only_acquire_the_two_remaining_seats(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->migrate(EntitlementsDatabaseFixture::QUOTA);
            $app->make(TariffCatalogSeeder::class)->seed();
            $space = new Ref('tariffler', 'space', $app['config']->get('tariffler.space_id'));
            $account = new Ref('flexcrm', 'account', UuidV7::generate());
            $actor = new Ref('flexcrm', 'service', 'provisioning');
            $pool = $this->seedPool($app, $db, $space, $account, $actor);
            $query = new AccessQuery($space, $actor, $account, SeatOccupancyHandler::METRIC);
            for ($i = 0; $i < 3; $i++) {
                $receipt = $this->acquire($app, $query, $pool, UuidV7::generate(), UuidV7::generate());
                self::assertSame('succeeded', $receipt->resultCode->value, json_encode($receipt->resultBody));
            }
            $before = $this->deadlocks($db);
            $results = $this->race($app, 10, function () use ($app, $query, $pool): array {
                $receipt = $this->acquire($app, $query, $pool, UuidV7::generate(), UuidV7::generate());

                return ['code' => $receipt->resultCode->value, 'reason' => $receipt->resultBody['reason'] ?? null];
            });
            self::assertCount(2, array_filter($results, static fn (array $row): bool => $row['code'] === 'succeeded'));
            self::assertCount(8, array_filter($results, static fn (array $row): bool =>
                $row === ['code' => 'rejected', 'reason' => 'seat_capacity_exhausted']));
            $db = $app->make(CentralDatabase::class)->verifiedControlPlane();
            self::assertSame(5, $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->whereNull('released_at')->count());
            self::assertSame('5', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
            self::assertSame($before, $this->deadlocks($db));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_signed_quota_routes_use_runtime_role_and_capacity_commands_replay_under_contention(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app] = $fixture->boot();
            $app->make(TariffCatalogSeeder::class)->seed();
            $worker = $fixture->migrate(EntitlementsDatabaseFixture::WIRE);
            $space = new Ref('tariffler', 'space', $app['config']->get('tariffler.space_id'));
            $account = new Ref('flexcrm', 'account', UuidV7::generate());
            $actor = new Ref('flexcrm', 'service', 'provisioning');
            $this->seedPool($app, $worker, $space, $account, $actor);
            $worker->table('provisioning.cp_accounts')->insert([
                'id' => $account->externalId, 'slug' => 'quota-wire', 'signup_key' => $account->externalId,
                'tenant_resource_ref' => 'quota-wire', 'owner_identity_id' => WireFixture::ACTOR,
                'org_mode' => 'holding', 'base_plan_version' => 'solo@1', 'status' => 'active',
            ]);
            $worker->table('provisioning.cp_control_routes')->insert([
                'account_id' => $account->externalId, 'cluster_id' => UuidV7::generate(),
                'database_name' => 'acc_'.bin2hex(random_bytes(8)), 'incarnation' => WireFixture::INCARNATION,
                'route_revision' => '1', 'recovery_generation' => str_repeat('a', 32), 'route_state' => 'active',
                'pooler_dsn_ref' => 'test:pooler', 'direct_dsn_ref' => 'test:direct',
            ]);
            $pools = [];
            foreach (CapacityQuotaHandler::METRICS as $metric) {
                $pools[$metric] = $this->seedPool($app, $worker, $space, $account, $actor, $metric, 'capacity', '2');
            }
            $window = $this->seedStorage($worker, $space, $account);
            $app['db']->purge('control_plane');
            $app['db']->purge('control_plane::direct');
            $app['config']->set('database.connections.control_plane', $app['config']->get('database.connections.pgsql'));
            $runtime = $app->make(CentralDatabase::class)->verifiedControlPlane();
            self::assertSame('cp_runtime', $runtime->scalar('SELECT session_user'));
            $keys = new WireFixture();
            $app->instance(WireProtocol::class, $this->protocol($app, $keys, 'central'));
            $nonceStore = $this->createStub(PhpRedisConnection::class);
            $nonceStore->method('set')->willReturn(true);
            $redis = $this->createStub(RedisManager::class);
            $redis->method('connection')->willReturn($nonceStore);
            $app->instance('redis', $redis);

            $seat = ['metric_key' => SeatOccupancyHandler::METRIC, 'seat_holder_id' => UuidV7::generate()];
            $result = $this->postQuota($app, $keys, $account, 'acquire-seat', $seat, UuidV7::generate());
            self::assertSame(200, $result->status);
            $released = $this->postQuota($app, $keys, $account, 'release-seat',
                $seat + ['allocation_ref' => $result->data->allocation_ref], UuidV7::generate());
            self::assertSame(200, $released->status);

            $boundSeat = ['metric_key' => SeatOccupancyHandler::METRIC, 'seat_holder_id' => UuidV7::generate()];
            $denied = $this->postQuota($app, $keys, $account, 'acquire-seat', $boundSeat,
                UuidV7::generate(), role: 'company_owner');
            self::assertSame(403, $denied->status);
            self::assertSame('entitlement_unverifiable', $denied->problem->error_code);
            $mismatched = $this->postQuota($app, $keys, $account, 'acquire-seat',
                $boundSeat + ['seat_preset' => 'system.company_admin'], UuidV7::generate(), role: 'company_owner');
            self::assertSame(403, $mismatched->status);
            $wrongIssuer = $this->postQuota($app, $keys, $account, 'acquire-seat',
                $boundSeat + ['seat_preset' => 'system.account_owner'], UuidV7::generate(), issuer: 'ai', role: 'company_owner');
            self::assertSame(403, $wrongIssuer->status);

            $ownerSeat = $boundSeat + ['seat_preset' => 'system.account_owner'];
            $acquireKey = UuidV7::generate();
            $owned = $this->postQuota($app, $keys, $account, 'acquire-seat', $ownerSeat, $acquireKey, role: 'company_owner');
            self::assertSame(200, $owned->status);
            $ownedReplay = $this->postQuota($app, $keys, $account, 'acquire-seat', $ownerSeat, $acquireKey, role: 'company_owner');
            self::assertTrue($ownedReplay->replayed);
            self::assertSame($owned->data->allocation_ref, $ownedReplay->data->allocation_ref);
            $adminSeat = $boundSeat + ['seat_preset' => 'system.company_admin', 'allocation_ref' => $owned->data->allocation_ref];
            $releaseKey = UuidV7::generate();
            $adminRelease = $this->postQuota($app, $keys, $account, 'release-seat', $adminSeat, $releaseKey, role: 'company_admin');
            self::assertSame(200, $adminRelease->status);
            self::assertTrue($this->postQuota($app, $keys, $account, 'release-seat', $adminSeat, $releaseKey, role: 'company_admin')->replayed);

            $legacySeat = ['metric_key' => SeatOccupancyHandler::METRIC, 'seat_holder_id' => UuidV7::generate()];
            $acquired = $this->postQuota($app, $keys, $account, 'acquire-seat', $legacySeat, UuidV7::generate());
            self::assertSame(200, $acquired->status);
            $legacyKey = UuidV7::generate();
            $legacy = $this->postQuota($app, $keys, $account, 'release-seat', $legacySeat, $legacyKey);
            self::assertSame($acquired->data->allocation_ref, $legacy->data->allocation_ref);
            self::assertTrue($this->postQuota($app, $keys, $account, 'release-seat', $legacySeat, $legacyKey)->replayed);

            foreach ($pools as $metric => $pool) {
                $issuer = $metric === 'ai.agents.max' ? 'ai' : 'crm';
                $results = $this->race($app, 4, function () use ($app, $keys, $account, $metric, $issuer): array {
                    $key = UuidV7::generate();
                    $body = ['metric_key' => $metric, 'resource_id' => UuidV7::generate()]
                        + ($metric === 'org.companies.max' ? ['delta' => 1] : ['amount_minor' => '1']);
                    $result = $this->postQuota($app, $keys, $account, 'acquire-capacity', $body, $key, $issuer);

                    return [$result->status, $result->data->allocation_ref ?? null, $body, $key, $result->problem->error_code ?? null];
                });
                $admitted = array_values(array_filter($results, static fn (array $row): bool => $row[0] === 200));
                self::assertCount(2, $admitted, json_encode($results, JSON_THROW_ON_ERROR));
                self::assertCount(2, array_filter($results, static fn (array $row): bool =>
                    $row[0] === 402 && $row[4] === 'quota_exceeded'));
                $runtime = $app->make(CentralDatabase::class)->verifiedControlPlane();
                self::assertSame('2', (string) $runtime->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
                [, $allocation, $body, $key] = $admitted[0];
                $replay = $this->postQuota($app, $keys, $account, 'acquire-capacity', $body, $key, $issuer);
                self::assertTrue($replay->replayed);
                self::assertSame($allocation, $replay->data->allocation_ref);

                $release = ['metric_key' => $metric, 'resource_id' => $body['resource_id'], 'allocation_ref' => $allocation];
                $releaseKey = UuidV7::generate();
                $guard = $app->make(StateMachineSqlGuard::class);
                $this->interruptCapacityRelease($runtime, $guard, $allocation);
                $conflict = $this->postQuota($app, $keys, $account, 'release-capacity', $release, $releaseKey, $issuer);
                self::assertSame(409, $conflict->status);
                self::assertSame('command_in_progress', $conflict->problem->error_code);
                self::assertFalse($guard->isActive($runtime));
                self::assertSame('', (string) $runtime->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
                self::assertFalse($runtime->table('entitlements.trf_commands')->where('operation_key', $releaseKey)->exists());
                $allocations = $runtime->table('entitlements.trf_capacity_allocations')->where('id', $allocation);
                $held = (clone $allocations)->sole();
                self::assertSame('held', $held->state);
                self::assertSame(1, $held->version);
                self::assertSame('2', (string) $runtime->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
                $movements = $app->make(CentralDatabase::class)->verified()->table('entitlements.trf_movements')
                    ->where('pool_id', $pool)->where('kind', CapacityQuotaHandler::RELEASE);
                self::assertSame(0, $movements->count());

                $released = $this->postQuota($app, $keys, $account, 'release-capacity', $release, $releaseKey, $issuer);
                self::assertSame(200, $released->status);
                $replay = $this->postQuota($app, $keys, $account, 'release-capacity', $release, $releaseKey, $issuer);
                self::assertTrue($replay->replayed);
                self::assertSame($released->data->allocation_ref, $replay->data->allocation_ref);
                self::assertSame($allocation, $this->postQuota($app, $keys, $account, 'release-capacity', $release, UuidV7::generate(), $issuer)->data->allocation_ref);
                self::assertSame(1, $movements->count());
                self::assertSame(2, $allocations->value('version'));
                self::assertFalse($guard->isActive($runtime));
                self::assertSame('1', (string) $runtime->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
            }
            $sample = [
                'sampled_at' => '2026-11-30T12:00:00.000000Z', 'source_seq' => '1',
                'active_window_id' => $window, 'legal_hold_window_id' => $window,
                'active_bytes_str' => '2147483648', 'legal_hold_bytes_str' => '9663676416',
            ];
            $key = UuidV7::generate();
            self::assertSame(200, $this->postQuota($app, $keys, $account, 'record-storage-sample', $sample, $key, 'files')->status);
            self::assertTrue($this->postQuota($app, $keys, $account, 'record-storage-sample', $sample, $key, 'files')->replayed);
            self::assertSame(2, $app->make(CentralDatabase::class)->verifiedControlPlane()->table('entitlements.trf_gauge_samples')->count());
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    private function interruptCapacityRelease(PostgresConnection $db, StateMachineSqlGuard $guard, string $allocation): void
    {
        $armed = true;
        $db->beforeExecuting(static function (string $sql) use ($db, $guard, $allocation, &$armed): void {
            if (!$armed || !str_starts_with($sql, 'update "entitlements"."trf_capacity_allocations" set "state"')) {
                return;
            }
            $armed = false;
            self::assertTrue($guard->isActive($db));
            self::assertSame($guard->currentToken($db), $db->scalar("SELECT current_setting('chassis.fsm_guard_token')"));
            try {
                $db->table('entitlements.trf_stream_windows')->whereRaw('false')->update(['status' => 'open']);
                self::fail('The capacity guard authorized an unrelated transition.');
            } catch (DirectStateMutationException $error) {
                self::assertStringContainsString('trf_stream_windows.status', $error->getMessage());
            }
            // Invalidate the version read under the pool lock. The journal must also undo this write.
            self::assertSame(1, $db->table('entitlements.trf_capacity_allocations')->where('id', $allocation)->increment('version'));
        });
    }

    private function seedStorage(PostgresConnection $db, Ref $space, Ref $account): string
    {
        $window = UuidV7::generate();
        $source = new Ref('flexcrm', 'storage_sampler', $account->externalId);
        $basis = new Ref('flexcrm', 'billing_basis', 'wire-test');
        $scope = ['space_id' => $space->externalId];
        $series = [StorageGaugeRecorder::ACTIVE, StorageGaugeRecorder::LEGAL_HOLD];
        $inputs = [];
        foreach ($series as $metric) {
            $inputs[$account->externalId.':'.$metric.':'.$window] = $source;
        }
        $db->table('entitlements.trf_stream_windows')->insert($scope + [
            'id' => $window, 'export_partition' => 'wire-test', 'period_ref' => '2026-11',
            'starts_at' => '2026-11-01T00:00:00Z', 'ends_at' => '2026-12-01T00:00:00Z',
            'basis_refs' => CanonicalJson::encode([$basis]), 'required_inputs' => CanonicalJson::encode($inputs),
        ]);
        foreach ($series as $metric) {
            $meter = UuidV7::generate();
            $db->table('entitlements.trf_meters')->insert($scope + [
                'id' => $meter, 'meter_key' => $metric, 'version' => '1', 'unit' => 'byte', 'scale' => 0,
                'aggregation' => 'storage_gauge', 'dimension_schema' => '{}', 'handler_id' => 'wire-gauge',
                'handler_version' => '1', 'digest' => str_repeat('0', 64),
            ]);
            $db->table('entitlements.trf_window_sources')->insert($scope + [
                'window_id' => $window, 'input_partition' => $account->externalId.':'.$metric.':'.$window, 'source_ref' => $source->key(),
            ]);
            $db->table('entitlements.trf_window_series')->insert($scope + [
                'window_id' => $window, 'series_ref' => (new Ref('flexcrm', $metric, $account->externalId))->key(),
                'meter_id' => $meter, 'source_ref' => $source->key(), 'basis_ref' => $basis->key(), 'metric' => 'latest',
            ]);
        }

        return $window;
    }

    private function protocol(Application $app, WireFixture $keys, string $cell): WireProtocol
    {
        $headers = new WireHeaderConfig(
            'FlexCrm', $cell, $app['config']->array('wire.cells'), $app['config']->string('wire.control_plane_cell'),
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        );

        return new WireProtocol($headers, $keys, nonceStore: new InMemoryRingNonceStore());
    }

    private function postQuota(
        Application $app, WireFixture $keys, Ref $account, string $route, array $body, string $key, string $issuer = 'crm',
        string $role = 'system_company_admin',
    ): WireResult {
        $sender = $this->protocol($app, $keys, $issuer);
        $claims = WireFixture::claims();
        unset($claims['scope_id'], $claims['scope_mode']);
        $context = WireContext::fromClaims(array_replace($claims, [
            'company_id' => WireFixture::SCOPE, 'company_mode' => 'scoped',
            'account_id' => $account->externalId, 'issuer_cell' => $issuer, 'audience_cell' => 'central',
            'active_role_slug' => $role, 'nonce' => bin2hex(random_bytes(16)),
        ]), $sender->headers, accountLevel: true);
        $storage = $route === 'record-storage-sample';
        $operation = new WireOperation(
            ($storage ? 'cp.entitlements.' : 'cp.quotas.').str_replace('-', '_', $route),
            'POST', ($storage ? '/internal/v1/entitlements/' : '/internal/v1/quotas/').$route, accountLevel: true,
        );
        $request = $sender->request($operation, $context, $key, $key,
            json_encode(['account_id' => $account->externalId] + $body, JSON_THROW_ON_ERROR), 5000, WireFixture::TRACE);
        $http = Request::create($request->path, 'POST', content: $request->body);
        $http->headers->add($request->headers);
        $response = $app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($http);

        return $sender->verifyResponse($request, 'central',
            new WireResponse($response->getStatusCode(), $response->headers->all(), $response->getContent()))->result;
    }

    private function race(Application $app, int $count, Closure $command): array
    {
        $workers = [];
        try {
            foreach (array_keys($app['db']->getConnections()) as $name) {
                $app['db']->purge($name);
            }
            for ($i = 0; $i < $count; $i++) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                self::assertIsArray($pair);
                [$parent, $child] = $pair;
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    $this->runWorker($child, $workers, $command);
                }
                fclose($child);
                self::assertGreaterThan(0, $pid);
                stream_set_timeout($parent, 15);
                $workers[$pid] = $parent;
            }
            foreach ($workers as $socket) {
                self::assertSame(1, fwrite($socket, '1'));
            }
            $results = [];
            foreach ($workers as $pid => $socket) {
                $output = stream_get_contents($socket);
                fclose($socket);
                pcntl_waitpid($pid, $status);
                unset($workers[$pid]);
                $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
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

    /** @param resource $socket @param array<int, resource> $inherited */
    private function runWorker($socket, array $inherited, Closure $command): never
    {
        foreach ($inherited as $unused) {
            fclose($unused);
        }
        try {
            if (fread($socket, 1) !== '1') {
                throw new RuntimeException('Race start barrier closed.');
            }
            $output = $command();
        } catch (\Throwable $error) {
            $output = ['code' => (string) $error->getCode(), 'reason' => $error->getMessage()];
        }
        fwrite($socket, json_encode($output, JSON_THROW_ON_ERROR));
        fclose($socket);
        // Child processes inherit the test runner and its cleanup handlers.
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }

    private function deadlocks(PostgresConnection $db): string
    {
        $db->selectOne('SELECT pg_catalog.pg_stat_clear_snapshot()', [], false);

        return (string) $db->scalar(
            'SELECT deadlocks FROM pg_catalog.pg_stat_database WHERE datname = pg_catalog.current_database()', [], false,
        );
    }

    private function acquire(Application $app, AccessQuery $query, string $pool, string $holder, string $operation): CommandReceipt
    {
        $db = $app->make(CentralDatabase::class)->verifiedControlPlane();
        $holderQuery = SeatOccupancyHandler::holderQuery($query, $holder);
        $identity = CommandIdentity::fromPayload($query->space, new Ref('flexcrm', 'crm', $query->beneficiary->externalId),
            SeatOccupancy::ACQUIRE, $operation, SeatOccupancy::input($holderQuery, $pool));
        $time = CommandJournal::now($db);
        $grant = new AuthorityGrant($query->space->externalId, $query->beneficiary->externalId, $query->actor->type,
            $query->actor->externalId, $identity->kind, null, $operation, 4, 9, $time, $time->modify('+45 seconds'), $identity->inputDigest);

        return $app->make(AuthorityContext::class)->withVerifiedGrant($grant,
            fn (): CommandReceipt => $app->make(SeatOccupancyHandler::class)->change($db, $identity, $query, $holderQuery, $pool, null));
    }

    private function seedPool(
        Application $app, PostgresConnection $db, Ref $space, Ref $account, Ref $actor,
        string $metric = SeatOccupancyHandler::METRIC, string $mode = 'seats', string $granted = '5',
    ): string {
        $pool = UuidV7::generate();
        $meter = UuidV7::generate();
        $db->transaction(static function () use ($db, $space, $account, $pool, $meter, $metric, $mode, $granted): void {
            $scope = ['space_id' => $space->externalId];
            $db->table('entitlements.trf_meters')->insert($scope + [
                'id' => $meter, 'meter_key' => $metric, 'version' => '1', 'unit' => 'seat',
                'scale' => 0, 'aggregation' => $mode === 'seats' ? 'seat_occupancy' : 'additive', 'dimension_schema' => '{}',
                'handler_id' => 'seat', 'handler_version' => '1', 'digest' => str_repeat('0', 64),
            ]);
            $db->table('entitlements.trf_pools')->insert($scope + [
                'id' => $pool, 'pool_key' => 'test-'.str_replace('.', '-', $metric), 'owner_ref' => $account->key(), 'meter_id' => $meter, 'mode' => $mode,
                'calendar_ref' => (new Ref('flexcrm', 'calendar', 'test'))->key(), 'calendar_version' => '1', 'calendar_rules' => '{}',
            ]);
            $db->table('entitlements.trf_pool_balances')->insert($scope + [
                'pool_id' => $pool, 'meter_id' => $meter, 'mode' => $mode, 'granted' => $granted,
            ]);
        });
        if ($mode !== 'seats') {
            return $pool;
        }
        $authority = new Ref('flexcrm', 'authority', 'global_identity');
        $head = [
            'space_id' => $space->externalId, 'authority_ref' => $authority->key(), 'stream_scope_ref' => $account->key(),
            'epoch' => 4, 'observed_through' => 9, 'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $app['db']->connection('p31_maintenance')->table('entitlements.trf_authority_heads')->insert([
            $head + ['head_kind' => 'stream', 'scope_key' => '*'],
            $head + ['head_kind' => 'subject', 'scope_key' => $actor->key()],
        ]);

        return $pool;
    }
}
