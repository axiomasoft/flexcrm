<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Recurrence;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\OutboxTaskEventPublisher;
use Illuminate\Database\ConnectionInterface;

final readonly class OutboxRecurrenceInstancePublisher implements RecurrenceInstancePublisher
{
    public function __construct(private OutboxTaskEventPublisher $events, private PerformanceRepository $performance) {}

    public function publish(
        ConnectionInterface $db,
        ScopeContext $scope,
        RecurrenceRule $rule,
        string $taskId,
        string $occurrenceKey,
        DateTimeImmutable $now,
    ): void {
        $this->performance->increment(
            $db, $rule->companyId, $rule->authorId, TaskPerformanceProjector::utcDay($now), PerformanceMetric::Assigned, 1,
        );
        $this->events->write($db, $scope, 'tsk.recurrence.instance_created', $taskId, 1, [
            'recurrence_rule_id' => $rule->id, 'occurrence_key' => $occurrenceKey, 'assignee_id' => $rule->authorId,
        ]);
    }
}
