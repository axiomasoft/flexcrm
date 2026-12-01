<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceWakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use FlexCrm\Modules\Tasks\Domain\Recurrence\LocalWallTime;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class MaterializeRecurrenceAction
{
    public function __construct(
        private RecurrenceRepository $rules,
        private RecurrenceDateExpander $dates,
        private LocalWallTime $wallTime,
        private RecurrenceWakeupScheduler $scheduler,
        private RecurrenceInstancePublisher $events,
    ) {}

    public function execute(ConnectionInterface $db, ScopeContext $scope, string $id, int $version, DateTimeImmutable $now): WakeupOutcome
    {
        $company = $scope->scopeId ?? throw new LogicException('Recurrence materialization requires company scope.');
        $rule = $this->rules->find($db, $company, $id, lock: true);
        if ($rule === null || $rule->status !== 'active' || $rule->version !== $version) {
            return WakeupOutcome::Obsolete;
        }

        $schedule = $rule->schedule;
        $today = FloatingRecurrence::date($now->setTimezone($schedule->zone)->format('Y-m-d'));
        $lastDay = $today->modify('+'.($rule->windowDays - 1).' days');
        $through = $schedule->until === null ? $lastDay : min($lastDay, $schedule->until);
        $latestMissed = null;
        $more = false;
        foreach ($this->dates->dates($schedule) as $date) {
            if ($schedule->until !== null && $date > $schedule->until) {
                break;
            }
            if ($date > $through) {
                $more = true;
                break;
            }
            if ($rule->materializedUntil !== null && $date <= $rule->materializedUntil) {
                continue;
            }

            $key = $date->format('Y-m-d');
            $dueAt = $this->wallTime->resolve($date, $schedule->wallTime, $schedule->zone);
            if ($dueAt >= $now) {
                $this->materialize($db, $scope, $rule, $key, $dueAt, $now);
            } elseif ($rule->catchupPolicy === 'create_latest') {
                $latestMissed = [$key, $dueAt];
            }
        }
        if ($latestMissed !== null) {
            $this->materialize($db, $scope, $rule, $latestMissed[0], $latestMissed[1], $now);
        }
        if ($rule->materializedUntil === null || $through > $rule->materializedUntil) {
            $this->rules->advance($db, $rule, $through);
        }
        if ($more) {
            $tomorrow = $today->modify('+1 day');
            $this->scheduler->schedule(
                $db, $company, $id, $version,
                $this->wallTime->resolve($tomorrow, '00:00:00', $schedule->zone),
                $tomorrow->format('Y-m-d'),
            );
        }

        return WakeupOutcome::Done;
    }

    private function materialize(
        ConnectionInterface $db,
        ScopeContext $scope,
        RecurrenceRule $rule,
        string $key,
        DateTimeImmutable $dueAt,
        DateTimeImmutable $now,
    ): void {
        $receipt = $this->rules->insertOccurrence($db, $rule, $key, $dueAt);
        if ($receipt['was_inserted']) {
            $this->events->publish($db, $scope, $rule, $receipt['id'], $key, $now);
        }
    }
}
