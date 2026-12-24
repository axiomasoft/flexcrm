<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Tasks\Application\Recurrence\Actions\MaterializeRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceWakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use FlexCrm\Modules\Tasks\Domain\Recurrence\LocalWallTime;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('TasksAdvanced')]
final class RecurrenceMaterializationTest extends TestCase
{
    private const string RULE = '018f0000-0000-7000-8000-000000000001';

    public function testThirtyDayHorizonSchedulesNextLocalMidnightAndPublishesOnlyNewInstances(): void
    {
        $scope = $this->scope();
        $connection = $this->createStub(ConnectionInterface::class);
        $repo = $this->createMock(RecurrenceRepository::class);
        $dates = $this->createStub(RecurrenceDateExpander::class);
        $events = $this->createMock(RecurrenceInstancePublisher::class);
        $rule = $this->rule('skip_missed', 30);
        $repo->expects(self::exactly(2))->method('find')->with($connection, 'company', self::RULE, true)->willReturn($rule);
        $dates->method('dates')->willReturn(array_map(
            static fn (int $offset): DateTimeImmutable => $rule->schedule->anchor->modify('+'.$offset.' days'), range(0, 30),
        ));

        $keys = [];
        $repo->expects(self::exactly(30))->method('insertOccurrence')->willReturnCallback(
            function (ConnectionInterface $db, RecurrenceRule $recurrence, string $key, DateTimeImmutable $dueAt) use (&$keys): array {
                $keys[] = $key;
                $time = $key === '2026-03-29' ? '03:00' : '02:30';
                self::assertSame($key.' '.$time, $dueAt->format('Y-m-d H:i'));

                return ['id' => $key, 'was_inserted' => $key !== '2026-03-01'];
            },
        );
        $repo->expects(self::once())->method('advance')->with($connection, $rule, FloatingRecurrence::date('2026-03-30'));
        $repo->expects(self::once())->method('schedule')->willReturnCallback(
            function (ConnectionInterface $db, string $company, WakeupSchedule $wakeup): string {
                self::assertSame('company', $company);
                self::assertSame(self::RULE.':2:2026-03-02', $wakeup->dedupeKey);
                self::assertSame('2026-03-02T00:00:00+01:00', $wakeup->dueAt->format(DATE_ATOM));

                return 'scheduled';
            },
        );
        $events->expects(self::exactly(29))->method('publish');
        $action = new MaterializeRecurrenceAction($repo, $dates, new LocalWallTime(), new RecurrenceWakeupScheduler($repo), $events);
        self::assertSame(WakeupOutcome::Obsolete, $action->execute($connection, $scope, self::RULE, 1, new DateTimeImmutable('2026-02-28T23:00:00Z')));
        self::assertSame(WakeupOutcome::Done, $action->execute($connection, $scope, self::RULE, 2, new DateTimeImmutable('2026-02-28T23:00:00Z')));
        self::assertSame('2026-03-01', $keys[0]);
        self::assertSame('2026-03-30', $keys[29]);
    }

    public function testCreateLatestSkipsEarlierMissedOccurrences(): void
    {
        $rule = $this->rule('create_latest', 1);
        $repo = $this->createMock(RecurrenceRepository::class);
        $repo->method('find')->willReturn($rule);
        $repo->expects(self::once())->method('insertOccurrence')->with(
            self::anything(), $rule, '2026-03-03', new DateTimeImmutable('2026-03-03T02:30:00+01:00'),
        )->willReturn(['id' => 'instance', 'was_inserted' => true]);
        $repo->expects(self::never())->method('schedule');
        $dates = $this->createStub(RecurrenceDateExpander::class);
        $dates->method('dates')->willReturn(array_map(FloatingRecurrence::date(...), ['2026-03-01', '2026-03-02', '2026-03-03']));
        $events = $this->createMock(RecurrenceInstancePublisher::class);
        $events->expects(self::once())->method('publish');
        $action = new MaterializeRecurrenceAction($repo, $dates, new LocalWallTime(), new RecurrenceWakeupScheduler($repo), $events);

        self::assertSame(WakeupOutcome::Done, $action->execute(
            $this->createStub(ConnectionInterface::class), $this->scope(), self::RULE, 2, new DateTimeImmutable('2026-03-04T00:00:00Z'),
        ));
    }

    private function rule(string $catchup, int $days): RecurrenceRule
    {
        return new RecurrenceRule(self::RULE, 'company', 'actor', null, null, 'Daily task', null,
            new FloatingRecurrence('FREQ=DAILY', 'Europe/Berlin', '02:30', '2026-03-01', null), $catchup, 'active', 2, $days, null);
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', 'account', 'incarnation', 'company', ScopeMode::Scoped, ['company'],
            null, null, SchemaSearchPath::from(['tasks']), scopeGucNoun: 'company');
    }
}
