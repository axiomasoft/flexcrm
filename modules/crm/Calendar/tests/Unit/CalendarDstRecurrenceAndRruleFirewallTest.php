<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Unit;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use FlexCrm\Modules\Calendar\Domain\FreeBusySweepLine;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Calendar\Domain\RruleFirewall;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

final class CalendarDstRecurrenceAndRruleFirewallTest extends TestCase
{
    public function testSpringGapDoesNotConsumeCount(): void
    {
        $engine = new RecurrenceEngine(new RruleFirewall());
        $instances = $engine->expand('2026-03-07 02:30:00', 'America/New_York', 'FREQ=DAILY;COUNT=3',
            new DateTimeImmutable('2026-03-07Z'), new DateTimeImmutable('2026-03-13Z'));
        self::assertSame(['2026-03-07 02:30:00', '2026-03-09 02:30:00', '2026-03-10 02:30:00'], array_column($instances, 'local'));
        self::assertTrue($engine->start('2026-03-08 02:30:00', 'America/New_York')['dst_adjusted']);
    }

    public function testEarlierFallFoldAndUnpaddedUntil(): void
    {
        $engine = new RecurrenceEngine(new RruleFirewall());
        $instances = $engine->expand('2026-10-31 01:30:00', 'America/New_York', 'FREQ=DAILY;UNTIL=20261101T053000Z',
            new DateTimeImmutable('2026-10-31Z'), new DateTimeImmutable('2026-11-05Z'));
        self::assertCount(2, $instances);
        self::assertSame('2026-11-01T05:30:00+00:00', $instances[1]['utc']->format(DATE_ATOM));
        self::assertSame(0, $instances[1]['fold']);
    }

    public function testSplitPreservesRemainingCountAfterGap(): void
    {
        $engine = new RecurrenceEngine(new RruleFirewall());
        $split = $engine->split('2026-03-07 02:30:00', 'America/New_York', 'FREQ=DAILY;COUNT=5',
            new DateTimeImmutable('2026-03-10T06:30:00Z'));
        self::assertSame('FREQ=DAILY;UNTIL=20260309T063000Z', $split['previous_rule']);
        self::assertSame('FREQ=DAILY;COUNT=3', $split['following_rule']);
        self::assertSame('2026-03-10 02:30:00', $split['following_local']);
    }

    public function testTzdataRematerializationOnlyReplacesFutureRows(): void
    {
        $now = new DateTimeImmutable('2026-03-08T12:00:00Z');
        $event = (object) [
            'id' => 'event', 'company_id' => 'company', 'status' => 'confirmed', 'rrule' => 'FREQ=DAILY;COUNT=4',
            'dtstart_utc' => '2026-03-07T07:30:00Z', 'dtstart_local' => '2026-03-07 02:30:00',
            'timezone' => 'America/New_York', 'tzdata_version' => 'retired', 'duration_seconds' => 1800,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'transparency' => 'opaque',
            'title' => 'Weekly meeting', 'visibility' => 'private',
        ];
        $db = $this->createStub(Connection::class);
        $store = $this->createMock(CalendarEventStore::class);
        $store->method('overrides')->willReturn([]);
        $store->expects(self::once())->method('save')->with($db, 'company', 'event', self::callback(
            static fn (array $fields): bool => $fields['tzdata_version'] === (new RecurrenceEngine(new RruleFirewall()))->tzdataVersion('America/New_York') && !isset($fields['dtstart_utc']),
        ))->willReturn($event);
        $store->expects(self::once())->method('replaceFuture')->with($db, $event, $now, self::callback(
            static fn (array $instances): bool => count($instances) === 3 && $instances[0]['start'] == new DateTimeImmutable('2026-03-09T06:30:00Z'),
        ));
        (new MaterializeOccurrencesAction($store, new RecurrenceEngine(new RruleFirewall())))->execute($db, $event, $now, true);
    }

    #[DataProvider('invalidRules')]
    public function testFirewallRejectsExcessiveOrInvalidRules(string $rule): void
    {
        try {
            (new RruleFirewall())->parse($rule);
            self::fail('Expected recurrence rejection.');
        } catch (CalendarProblem $error) {
            self::assertSame(422, $error->status);
            self::assertSame('cal.rrule.dos_or_invalid', $error->errorCode);
        }
    }

    public static function invalidRules(): iterable
    {
        yield ['FREQ=SECONDLY'];
        yield ['FREQ=MINUTELY'];
        yield ['FREQ=HOURLY'];
        yield ['FREQ=DAILY;COUNT=10001'];
        yield ['FREQ=DAILY;INTERVAL=1001'];
        yield ['FREQ=DAILY;COUNT=2;UNTIL=20260412T000000Z'];
        yield ['FREQ=DAILY;COUNT=2;COUNT=3'];
        yield ['FREQ=DAILY;BYDAY='.implode(',', array_fill(0, 65, 'MO'))];
    }

    public function testFreeBusyCombinesFixedAndRoundRobinHostsWithoutDisclosingDetails(): void
    {
        $slot = static fn (int $a, int $b, string $status = 'confirmed'): array =>
            ['start' => $a, 'end' => $b, 'status' => $status, 'transparency' => 'opaque'];
        self::assertSame([
            ['start' => 0, 'end' => 10, 'hosts' => ['a']],
            ['start' => 20, 'end' => 30, 'hosts' => ['b']],
        ], (new FreeBusySweepLine())->available(0, 30, [
            'fixed' => [$slot(10, 20)], 'a' => [$slot(20, 30)], 'b' => [$slot(0, 20), $slot(20, 30, 'cancelled')],
        ], ['fixed'], ['a', 'b']));
    }
}
