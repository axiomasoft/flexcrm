<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Boards\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Boards\Domain\Entities\EntityDependency;
use FlexCrm\Modules\Boards\Domain\Services\DependencyCycleGuard;
use PHPUnit\Framework\TestCase;

final class DependencyCycleGuardTest extends TestCase
{
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000001';

    private const string NODE_A = '0194f3a0-2000-7000-8000-00000000000a';

    private const string NODE_B = '0194f3a0-2000-7000-8000-00000000000b';

    private const string NODE_C = '0194f3a0-2000-7000-8000-00000000000c';

    private const string NODE_D = '0194f3a0-2000-7000-8000-00000000000d';

    public function test_allows_dag_edges_with_calendar_lag(): void
    {
        $calendar = $this->createHolidayAwareCalendar(['2026-05-01' => false]);
        $guard = new DependencyCycleGuard($calendar);

        $edgeAB = $this->edge(self::NODE_A, self::NODE_B, 'FS', 480); // +1 working day
        $edgeBC = $this->edge(self::NODE_B, self::NODE_C, 'SS', 120); // +2 working hours
        $edgeBD = $this->edge(self::NODE_B, self::NODE_D, 'FF', 0);
        $edgeCD = $this->edge(self::NODE_C, self::NODE_D, 'SF', -60);

        $graph = [];
        foreach ([$edgeAB, $edgeBC, $edgeBD, $edgeCD] as $edge) {
            $guard->assertAcyclic($graph, $edge);
            $graph[] = $edge;
        }
        self::assertCount(4, $graph);

        // Predecessor finishes Thu 2026-04-30 18:00; Fri 2026-05-01 is a holiday, Sat/Sun weekend -> +480 work min lands Mon 2026-05-04!
        $predStart = new DateTimeImmutable('2026-04-30T09:00:00+03:00');
        $predFinish = new DateTimeImmutable('2026-04-30T18:00:00+03:00');

        $fsConstraint = $guard->calculateSuccessorConstraint($edgeAB, $predStart, $predFinish, self::COMPANY_ID);
        self::assertSame('start', $fsConstraint['constrainedBoundary']);
        self::assertSame('2026-05-04', $fsConstraint['earliestAt']->format('Y-m-d'));

        $ssConstraint = $guard->calculateSuccessorConstraint($edgeBC, $predStart, $predFinish, self::COMPANY_ID);
        self::assertSame('start', $ssConstraint['constrainedBoundary']);
        self::assertSame('2026-04-30T11:00:00+03:00', $ssConstraint['earliestAt']->format('Y-m-d\TH:i:sP'));

        $ffConstraint = $guard->calculateSuccessorConstraint($edgeBD, $predStart, $predFinish, self::COMPANY_ID);
        self::assertSame('finish', $ffConstraint['constrainedBoundary']);

        $sfConstraint = $guard->calculateSuccessorConstraint($edgeCD, $predStart, $predFinish, self::COMPANY_ID);
        self::assertSame('finish', $sfConstraint['constrainedBoundary']);
    }

    public function test_rejects_direct_and_transitive_cycles(): void
    {
        $guard = new DependencyCycleGuard();

        // 1. Self-loop A -> A rejected immediately
        try {
            $ignored = $this->edge(self::NODE_A, self::NODE_A, 'FS', 0);
            unset($ignored);
            self::fail('Expected self-loop dependency to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.dependency_cycle_detected', $problem->errorCode);
        }

        // 2. Direct 2-node cycle A -> B -> A rejected
        $edgeAB = $this->edge(self::NODE_A, self::NODE_B, 'FS', 0);
        $edgeBA = $this->edge(self::NODE_B, self::NODE_A, 'SS', 0);
        try {
            $guard->assertAcyclic([$edgeAB], $edgeBA);
            self::fail('Expected direct cycle A -> B -> A to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.dependency_cycle_detected', $problem->errorCode);
        }

        // 3. Transitive 4-node cycle A -> B -> C -> D -> A rejected
        $edgeBC = $this->edge(self::NODE_B, self::NODE_C, 'FF', 30);
        $edgeCD = $this->edge(self::NODE_C, self::NODE_D, 'SF', 0);
        $edgeDA = $this->edge(self::NODE_D, self::NODE_A, 'FS', 0);
        try {
            $guard->assertAcyclic([$edgeAB, $edgeBC, $edgeCD], $edgeDA);
            self::fail('Expected transitive cycle A -> B -> C -> D -> A to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('boards.dependency_cycle_detected', $problem->errorCode);
        }
    }

    private function edge(string $fromId, string $toId, string $depType, int $lagMinutes): EntityDependency
    {
        return new EntityDependency(
            id: '0194f3a0-9999-7000-8000-000000000001',
            companyId: self::COMPANY_ID,
            predecessorType: 'sp.work_item',
            predecessorId: $fromId,
            successorType: 'sp.work_item',
            successorId: $toId,
            depType: $depType,
            lagWorkMinutes: $lagMinutes,
        );
    }

    /**
     * @param array<string, bool> $exceptions
     */
    private function createHolidayAwareCalendar(array $exceptions): WorkCalendarReader
    {
        return new class($exceptions) implements WorkCalendarReader {
            /** @param array<string, bool> $exceptions */
            public function __construct(private readonly array $exceptions) {}

            public function addWorkMinutes(DateTimeImmutable $anchor, int $workMinutes, string $companyId): DateTimeImmutable
            {
                if ($workMinutes === 0) {
                    return $anchor;
                }
                $dir = $workMinutes > 0 ? 1 : -1;
                $rem = abs($workMinutes);
                $days = intdiv($rem, 480);
                $mins = $rem % 480;
                $cur = $anchor;

                while ($days > 0) {
                    $cur = $cur->modify(($dir > 0 ? '+1' : '-1').' day');
                    if ($this->isWorkingDay($cur, $companyId)) {
                        --$days;
                    }
                }
                if ($mins > 0) {
                    $cur = $cur->modify(($dir > 0 ? '+' : '-').$mins.' minutes');
                    while (! $this->isWorkingDay($cur, $companyId)) {
                        $cur = $cur->modify(($dir > 0 ? '+1' : '-1').' day');
                    }
                }

                return $cur;
            }

            public function isWorkingDay(DateTimeImmutable $date, string $companyId): bool
            {
                $ymd = $date->format('Y-m-d');
                if (array_key_exists($ymd, $this->exceptions)) {
                    return $this->exceptions[$ymd];
                }
                $dow = (int) $date->format('N');

                return $dow >= 1 && $dow <= 5;
            }
        };
    }
}
