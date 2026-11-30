<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Quotas;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\EntitlementsDatabaseFixture;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Quotas\SeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Meters\SeatOccupancy;

require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';

#[Group('pg-integration')]
final class ClassBSeatCustodyRaceTest extends TestCase
{
    public function test_ten_contending_holders_can_only_acquire_the_two_remaining_seats(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        $workers = [];
        try {
            [$app, $db] = $fixture->boot();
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
            foreach (array_keys($app['db']->getConnections()) as $name) {
                $app['db']->purge($name);
            }
            for ($i = 0; $i < 10; $i++) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                if ($sockets === false) {
                    throw new RuntimeException('Unable to create a race start barrier.');
                }
                [$parent, $child] = $sockets;
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($parent);
                    $this->runWorker($child, $workers, $app, $query, $pool);
                }
                fclose($child);
                self::assertGreaterThan(0, $pid);
                stream_set_timeout($parent, 15);
                $workers[$pid] = $parent;
            }
            foreach ($workers as $socket) {
                self::assertSame(1, fwrite($socket, '1'));
            }
            $admitted = $denied = 0;
            foreach ($workers as $pid => $socket) {
                $result = json_decode(stream_get_contents($socket), true, flags: JSON_THROW_ON_ERROR);
                fclose($socket);
                pcntl_waitpid($pid, $status);
                unset($workers[$pid]);
                if ($result['code'] === 'succeeded') {
                    $admitted++;
                } else {
                    self::assertSame(['code' => 'rejected', 'reason' => 'seat_capacity_exhausted'], $result);
                    $denied++;
                }
            }
            self::assertSame(2, $admitted);
            self::assertSame(8, $denied);
            $db = $app->make(CentralDatabase::class)->verified();
            self::assertSame(5, $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->whereNull('released_at')->count());
            self::assertSame('5', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
            self::assertSame($before, $this->deadlocks($db));
        } finally {
            foreach ($workers as $pid => $socket) {
                fclose($socket);
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            $fixture->close();
        }
    }

    /** @param resource $socket @param array<int, resource> $inherited */
    private function runWorker($socket, array $inherited, Application $app, AccessQuery $query, string $pool): never
    {
        foreach ($inherited as $unused) {
            fclose($unused);
        }
        try {
            if (fread($socket, 1) !== '1') {
                throw new RuntimeException('Race start barrier closed.');
            }
            $receipt = $this->acquire($app, $query, $pool, UuidV7::generate(), UuidV7::generate());
            $app['db']->connection('central')->selectOne('SELECT pg_catalog.pg_stat_force_next_flush()', [], false);
            $output = ['code' => $receipt->resultCode->value, 'reason' => $receipt->resultBody['reason'] ?? null];
        } catch (\Throwable $error) {
            $output = ['code' => (string) $error->getCode(), 'reason' => get_class($error)];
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
        $db = $app->make(CentralDatabase::class)->verified();
        $holderQuery = SeatOccupancyHandler::holderQuery($query, $holder);
        $identity = CommandIdentity::fromPayload($query->space, new Ref('flexcrm', 'crm-core', $query->beneficiary->externalId),
            SeatOccupancy::ACQUIRE, $operation, SeatOccupancy::input($holderQuery, $pool));
        $time = CommandJournal::now($db);
        $grant = new AuthorityGrant($query->space->externalId, $query->beneficiary->externalId, $query->actor->type,
            $query->actor->externalId, $identity->kind, null, $operation, 4, 9, $time, $time->modify('+45 seconds'), $identity->inputDigest);

        return $app->make(AuthorityContext::class)->withVerifiedGrant($grant,
            fn (): CommandReceipt => $app->make(SeatOccupancyHandler::class)->change($db, $identity, $query, $holderQuery, $pool, null));
    }

    private function seedPool(Application $app, PostgresConnection $db, Ref $space, Ref $account, Ref $actor): string
    {
        $pool = UuidV7::generate();
        $meter = UuidV7::generate();
        $db->transaction(static function () use ($db, $space, $account, $pool, $meter): void {
            $scope = ['space_id' => $space->externalId];
            $db->table('entitlements.trf_meters')->insert($scope + [
                'id' => $meter, 'meter_key' => SeatOccupancyHandler::METRIC, 'version' => '1', 'unit' => 'seat',
                'scale' => 0, 'aggregation' => 'seat_occupancy', 'dimension_schema' => '{}',
                'handler_id' => 'seat', 'handler_version' => '1', 'digest' => str_repeat('0', 64),
            ]);
            $db->table('entitlements.trf_pools')->insert($scope + [
                'id' => $pool, 'pool_key' => 'test-seat-pool', 'owner_ref' => $account->key(), 'meter_id' => $meter, 'mode' => 'seats',
                'calendar_ref' => (new Ref('flexcrm', 'calendar', 'test'))->key(), 'calendar_version' => '1', 'calendar_rules' => '{}',
            ]);
            $db->table('entitlements.trf_pool_balances')->insert($scope + [
                'pool_id' => $pool, 'meter_id' => $meter, 'mode' => 'seats', 'granted' => '5',
            ]);
        });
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
