<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Kpi\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric as Metric;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class TaskPerformanceProjector
{
    public function __construct(private ScopedDatabasePort $db, private PerformanceRepository $performance) {}

    public function assigned(TaskSnapshot $task, DateTimeImmutable $at): void
    {
        $this->credit($task, $at, Metric::Assigned);
    }

    public function logged(string $company, string $user, DateTimeImmutable $stoppedAt, int $seconds): void
    {
        $this->performance->increment($this->db->connection(), $company, $user, self::utcDay($stoppedAt), Metric::LoggedSeconds, $seconds);
    }

    public static function utcDay(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }

    private function credit(TaskSnapshot $task, DateTimeImmutable $at, Metric $metric): void
    {
        $this->performance->increment($this->db->connection(), $task->companyId, $task->assigneeId, self::utcDay($at), $metric, 1);
    }
}
