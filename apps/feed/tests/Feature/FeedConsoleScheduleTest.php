<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class FeedConsoleScheduleTest extends TestCase
{
    private ?Container $previousContainer = null;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        foreach ([
            'APP_ENV', 'CHASSIS_UNIT_TEST', 'DB_USERNAME', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS',
            'AUDIT_PROCESS', 'FEED_PROCESS', 'FLEXCRM_FEED_PROCESS',
        ] as $var) {
            $this->savedEnv[$var] = getenv($var);
        }
    }

    protected function tearDown(): void
    {
        \Illuminate\Foundation\Bootstrap\HandleExceptions::flushState($this);
        foreach ($this->savedEnv as $var => $value) {
            putenv($value === false ? $var : $var.'='.$value);
        }
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testScheduleWorkResolvesTheCellKernelCadence(): void
    {
        // Each cell ships its own App\Console\Kernel.
        require_once dirname(__DIR__, 2).'/vendor/autoload.php';
        putenv('APP_ENV=testing');
        putenv('CHASSIS_UNIT_TEST=0');
        putenv('DB_USERNAME=feed_runtime');
        putenv('FLEXCRM_TEST_RUN_ID=f1e2d3c4');
        putenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1,localhost');
        putenv('AUDIT_PROCESS=scheduler');
        putenv('FLEXCRM_FEED_PROCESS=scheduler');
        putenv('FEED_PROCESS');

        /** @var Application $app */
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $kernel = $app->make(ConsoleKernelContract::class);
        $kernel->bootstrap();

        $schedule = $app->make(Schedule::class);
        $names = array_map(static fn (object $event): string => (string) $event->description, $schedule->events());

        self::assertEqualsCanonicalizing([
            'audit:partitions:ensure',
            'audit:merkle:seal',
            'audit:partitions:archive-expired',
            'audit:outbox:consume',
            'audit:erasure:receipts',
            'audit:erasure:advance',
            'audit:webhooks:consume',
            'audit:webhooks:schedule',
            'feed:events:consume',
            'feed:sck-outbox:relay',
            'feed:outbox:reconcile',
        ], $names);
        self::assertCount(11, $names);
        self::assertTrue($schedule->events()[0]->onOneServer);

        // Calling registerSchedule again on the same Schedule (e.g. from Kernel::schedule) must not duplicate jobs.
        \App\Console\Kernel::registerSchedule($schedule, $app);
        self::assertCount(11, $schedule->events());
    }
}
