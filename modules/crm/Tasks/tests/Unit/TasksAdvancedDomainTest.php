<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Template\Services\TemplateSchedule;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use FlexCrm\Modules\Tasks\Domain\Recurrence\LocalWallTime;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\RussianProductionCalendar2026;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Domain\Template\TemplateNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('TasksAdvanced')]
final class TasksAdvancedDomainTest extends TestCase
{
    #[DataProvider('transitions')]
    public function testWallTimeResolvesOnBerlinDstBoundary(string $day, string $expectedLocal, string $expectedUtc): void
    {
        $rule = new FloatingRecurrence('FREQ=DAILY', 'Europe/Berlin', '02:30', $day, null);
        $due = (new LocalWallTime())->resolve($rule->anchor, $rule->wallTime, $rule->zone);
        self::assertSame($expectedLocal, $due->format(DATE_ATOM));
        self::assertSame($expectedUtc, gmdate('Y-m-d\TH:i:s\Z', $due->getTimestamp()));
        self::assertSame($day.'T00:00:00+00:00', $rule->anchor->format(DATE_ATOM));
    }

    public static function transitions(): iterable
    {
        yield 'spring gap' => ['2026-03-29', '2026-03-29T03:00:00+02:00', '2026-03-29T01:00:00Z'];
        yield 'earlier autumn instant' => ['2026-10-25', '2026-10-25T02:30:00+02:00', '2026-10-25T00:30:00Z'];
        yield 'day after autumn fold' => ['2026-10-26', '2026-10-26T02:30:00+01:00', '2026-10-26T01:30:00Z'];
    }

    #[DataProvider('invalidRules')]
    public function testZonedInvalidAndDuplicateRecurrenceInputIsRejected(string $value, string $zone): void
    {
        try {
            new FloatingRecurrence($value, $zone, '02:30', '2026-03-28', null);
            self::fail('Expected invalid floating recurrence.');
        } catch (TaskRuleViolation $error) {
            self::assertSame(422, $error->status);
            self::assertSame('tsk_recurrence_rule_invalid', $error->errorCode);
        }
    }

    public static function invalidRules(): iterable
    {
        yield ['DTSTART:20260328T023000Z'."\n".'RRULE:FREQ=DAILY', 'Europe/Berlin'];
        yield ['DTSTART;TZID=Europe/Berlin:20260328T023000'."\n".'RRULE:FREQ=DAILY', 'Europe/Berlin'];
        yield ['FREQ=DAILY;UNTIL=20260329T023000Z', 'Europe/Berlin'];
        yield ['FREQ=DAILY;FREQ=WEEKLY', 'Europe/Berlin'];
        yield ['FREQ=DAILY', '+02:00'];
        yield ['FREQ=HOURLY', 'Europe/Berlin'];
        yield ['FREQ=DAILY;UNTIL=20260230', 'Europe/Berlin'];
    }

    public function testFloatingUntilDateUsesTheWallClockCutoff(): void
    {
        $rule = new FloatingRecurrence(
            "DTSTART:20260328T023000\nRRULE:FREQ=DAILY;UNTIL=20260329T022959",
            'Europe/Berlin', '02:30', '2026-03-28', null,
        );
        self::assertSame(['FREQ' => 'DAILY'], $rule->parts);
        self::assertSame('2026-03-28T00:00:00+00:00', $rule->until?->format(DATE_ATOM));
    }

    public function testTemplateTreeOrdersParentsAndChecksIndependentDependencyGraph(): void
    {
        $tree = new TaskTemplateTree([
            ['node_key' => 'child', 'parent_node_key' => 'root', 'title' => 'Child',
                'intra_dependencies_json' => [['predecessor_node_key' => 'root', 'dependency_type' => 'SS', 'lag_minutes' => 15]]],
            ['node_key' => 'root', 'title' => 'Root'],
        ]);

        self::assertSame(['root', 'child'], array_map(static fn (TemplateNode $node): string => $node->key, $tree->nodes));
        self::assertSame(1, $tree->edgeCount());
        self::assertSame(15, $tree->nodes[1]->dependencies[0]['lag_minutes']);
    }

    public function testBusinessOffsetsSkipJanuaryAndDecemberTransfers(): void
    {
        $schedule = new TemplateSchedule(new RussianProductionCalendar2026());
        $node = TemplateNode::fromArray(['node_key' => 'node', 'title' => 'Task', 'calendar_mode' => 'business',
            'relative_start_offset_min' => 0, 'relative_due_offset_min' => 1440]);
        [$start, $due] = $schedule->dates($node, new DateTimeImmutable('2026-01-09T10:00:00+03:00'));
        self::assertSame('2026-01-12T10:00:00+03:00', $start->format(DATE_ATOM));
        self::assertSame('2026-01-13T10:00:00+03:00', $due->format(DATE_ATOM));
        [$start] = $schedule->dates($node, new DateTimeImmutable('2026-12-30T10:00:00+03:00')->modify('-1 day'));
        self::assertSame('2026-12-29T10:00:00+03:00', $start->format(DATE_ATOM));
        $this->expectException(TaskRuleViolation::class);
        $schedule->dates($node, new DateTimeImmutable('2026-12-30T10:00:00+03:00'));
    }
}
