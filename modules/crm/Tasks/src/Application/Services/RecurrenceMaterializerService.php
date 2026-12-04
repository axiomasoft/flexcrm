<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RlanvinRruleEvaluator;

/**
 * Evaluates RRULE occurrences in `creator_timezone` and schedules delayed
 * `WakeupDriver` intents (zero cron polling).
 */
final readonly class RecurrenceMaterializerService
{
    public const string WAKEUP_TYPE = 'tasks.recurrence_materialize';

    public function __construct(
        private RlanvinRruleEvaluator $evaluator,
        private WakeupScheduler $wakeupScheduler,
    ) {}

    /**
     * Validates the RRULE + timezone, computes the next UTC trigger timestamp,
     * and schedules a delayed wakeup via `WakeupScheduler`.
     *
     * @return array{nextOccurrenceUtc: ?DateTimeImmutable, wakeupId: ?string}
     */
    #[\NoDiscard]
    public function scheduleNextWakeup(
        RecurrenceRule $rule,
        DateTimeImmutable $nowUtc,
        ?string $correlationId = null,
    ): array {
        $this->evaluator->assertValidRrule($rule->rrule, $rule->creatorTimezone);

        if ($rule->status !== 'active') {
            return [
                'nextOccurrenceUtc' => null,
                'wakeupId' => null,
            ];
        }

        $nextUtc = $this->evaluator->nextOccurrenceUtc(
            rrule: $rule->rrule,
            creatorTimezone: $rule->creatorTimezone,
            anchorLocalDate: $rule->anchorLocalDate,
            wallTime: $rule->wallTime,
            notBeforeUtc: $nowUtc->setTimezone(new DateTimeZone('UTC')),
            untilLocalDate: $rule->untilLocalDate,
        );

        if ($nextUtc === null) {
            return [
                'nextOccurrenceUtc' => null,
                'wakeupId' => null,
            ];
        }

        $occurrenceKey = $nextUtc->format('Y-m-d\TH:i:s\Z');
        $dedupeKey = sprintf('tasks:recurrence:%s:v%d:%s', $rule->id, $rule->version, $occurrenceKey);

        $wakeupId = $this->wakeupScheduler->schedule(
            companyId: $rule->companyId,
            entityType: 'tasks.recurrence_rule',
            entityId: $rule->id,
            wakeupType: self::WAKEUP_TYPE,
            dedupeKey: $dedupeKey,
            dueAtUtc: $nextUtc,
            payload: [
                'rule_id' => $rule->id,
                'task_id' => $rule->taskId,
                'rule_version' => $rule->version,
                'creator_timezone' => $rule->creatorTimezone,
                'occurrence_utc' => $occurrenceKey,
            ],
            correlationId: $correlationId,
        );

        return [
            'nextOccurrenceUtc' => $nextUtc,
            'wakeupId' => $wakeupId,
        ];
    }
}
