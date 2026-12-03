<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\SmartProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillHandler;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillSchedule;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class SmartProcessIndexWakeupTest extends TestCase
{
    private const string ID = '018f0000-0000-7000-8000-000000000001';
    private const string GENERATION = '018f0000-0000-7000-8000-000000000002';

    public function testBackfillSchedulesContinuationThenMakesIndexReady(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $repository = $this->createMock(ProjectionRepository::class);
        $repository->method('field')->willReturn((object) [
            'id' => self::ID, 'schema_id' => self::ID, 'index_generation' => self::GENERATION, 'index_state' => 'backfilling',
        ]);
        $repository->expects(self::exactly(2))->method('lockSchema')->with($db, self::ID, true);
        $repository->method('backfillChunk')->willReturnOnConsecutiveCalls(self::ID, null);
        $repository->expects(self::once())->method('changeIndex')->with($db, self::ID, self::ID, ['index_state' => 'ready']);
        $wakeup = $this->createMock(WakeupScheduler::class);
        $wakeup->expects(self::once())->method('schedule')->with($db, self::ID, self::callback(
            static fn (WakeupSchedule $next): bool => $next->payload->after === self::ID && $next->payload->generation === self::GENERATION,
        ))->willReturn(self::ID);
        $handler = new IndexBackfillHandler($repository, new IndexBackfillSchedule($wakeup));

        self::assertSame(WakeupOutcome::Done, $handler->handle($db, $this->scope(), $this->lease(self::GENERATION)));
        self::assertSame(WakeupOutcome::Done, $handler->handle($db, $this->scope(), $this->lease(self::GENERATION, self::ID)));
    }

    public function testStaleGenerationCannotWriteProjections(): void
    {
        $repository = $this->createMock(ProjectionRepository::class);
        $repository->method('field')->willReturn((object) [
            'id' => self::ID, 'schema_id' => self::ID, 'index_generation' => self::GENERATION, 'index_state' => 'backfilling',
        ]);
        $repository->expects(self::never())->method('backfillChunk');
        $repo = $this->createStub(WakeupScheduler::class);
        $handler = new IndexBackfillHandler($repository, new IndexBackfillSchedule($repo));

        self::assertSame(WakeupOutcome::Obsolete, $handler->handle(
            $this->createStub(ConnectionInterface::class), $this->scope(), $this->lease(self::ID),
        ));
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::ID, self::ID, self::ID, \FlexChassis\Kernel\Scope\ScopeMode::Scoped,
            [self::ID], self::ID, self::ID, \FlexChassis\Kernel\Scope\SchemaSearchPath::from(['tasks']));
    }

    private function lease(string $generation, ?string $after = null): WakeupContext
    {
        $now = new DateTimeImmutable();
        $wakeup = new WakeupSchedule(WakeupTypeRegistry::IndexBackfill, 'proc.index', 'proc.field', self::ID,
            $now, (object) ['generation' => $generation, 'after' => $after]);

        return new WakeupContext(self::ID, self::ID, $wakeup, 'worker', '1', $now, 1, 0.0);
    }
}
