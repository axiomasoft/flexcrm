<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use DateTimeImmutable;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\ProgressHeartbeat;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexCrm\Modules\SaasBilling\Application\ManageBilliumScheduleHandler;
use FlexCrm\Modules\SaasBilling\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\SaasBilling\Contracts\SubscriptionSchedulePort;
use FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort;
use FlexCrm\Modules\SaasBilling\Domain\LateOverdraftPolicy;
use FlexCrm\Modules\SaasBilling\Infrastructure\Jobs\RelayBillableFeedJob;
use FlexCrm\Modules\SaasBilling\Infrastructure\Jobs\RunBilliumScheduleCycleJob;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class BillableFeedQueueBoundaryTest extends TestCase
{
    public function test_registered_jobs_require_hmac_and_match_the_authenticated_scope(): void
    {
        $directory = sys_get_temp_dir().'/p84-queue-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $key = $directory.'/queue-hmac.json';
        file_put_contents($key, json_encode([
            'active' => 'p84', 'keys' => ['p84' => base64_encode(random_bytes(32))],
        ], JSON_THROW_ON_ERROR));
        try {
            $db = $this->createStub(DatabaseManager::class);
            $db->method('getConnections')->willReturn([]);
            $hygiene = new ConnectionHygiene($db);
            $registry = new QueueRegistry(new FileSecrets($directory), $hygiene);
            $boundary = new QueueContextBoundary($registry, $hygiene);
            $heartbeat = new ProgressHeartbeat($directory);
            $caller = $this->createStub(CallerContext::class);
            $caller->method('current')->willReturn(new Caller('seller', 'test', 'installation', 'worker'));
            $app = new Container();
            $relay = $this->createMock(UsageRelayPort::class);
            $relay->expects($this->once())->method('window')->with('space', 'window')->willReturn(new \stdClass());
            $relay->method('completed')->willReturn(true);
            $app->instance(RelayBillableFeedJob::class, new RelayBillableFeedJob(new RelayBillableFeedHandler($relay), $caller, $heartbeat));
            $asOf = new DateTimeImmutable('@1');
            $schedule = $this->createMock(SubscriptionSchedulePort::class);
            $schedule->expects($this->once())->method('materializeDue')->with($asOf)->willReturn(3);
            $handler = new ManageBilliumScheduleHandler($schedule, new LateOverdraftPolicy(), new MockClock('@2'));
            $app->instance(RunBilliumScheduleCycleJob::class, new RunBilliumScheduleCycleJob($handler, $caller, $heartbeat));
            RelayBillableFeedJob::register($registry, $app);
            RunBilliumScheduleCycleJob::register($registry, $app);
            $scope = ['seller_ref' => 'seller', 'installation_ref' => 'installation', 'environment' => 'test'];
            $relayEnvelope = $registry->seal(RelayBillableFeedJob::TYPE, $scope + ['space_id' => 'space', 'window_id' => 'window']);
            self::assertTrue($boundary->run($relayEnvelope));
            self::assertSame(3, $boundary->run($registry->seal(RunBilliumScheduleCycleJob::TYPE, $scope + ['as_of' => 1])));
            self::assertTrue($heartbeat->isFresh('queue'));

            try {
                $boundary->run(str_replace('installation', 'foreign-installation', $relayEnvelope));
                self::fail('A change to the signed queue payload must fail verification.');
            } catch (InvalidArgumentException $failure) {
                self::assertStringContainsString('signature', $failure->getMessage());
            }

            $this->expectExceptionMessage('differs from the authenticated billing scope');
            $boundary->run($registry->seal(RunBilliumScheduleCycleJob::TYPE,
                array_replace($scope, ['environment' => 'live', 'as_of' => 1])));
        } finally {
            foreach (glob($directory.'/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
