<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Recurrence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\Tasks\Domain\Contracts\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RRule\RfcParser;
use RRule\RRule;
use stdClass;

/**
 * Evaluates RFC 5545 `RRULE` schedules using `rlanvin/php-rrule ^3.0`
 * anchored in the creator's local `creator_timezone` and projected to UTC.
 */
final readonly class RlanvinRruleEvaluator
{
    public function assertValidRrule(string $rrule, string $creatorTimezone): DateTimeZone
    {
        $trimmed = trim($rrule);
        if ($trimmed === '' || strlen($trimmed) > 2048 || preg_match('/(?:Z|TZID)/i', $trimmed) === 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_rrule',
                detail: 'RRULE must be a valid RFC 5545 floating rule (1..2048 chars, without embedded Z or TZID).',
            );
        }

        $tz = $this->parseTimezone($creatorTimezone);
        $this->buildRRule($trimmed, new DateTimeImmutable('2026-01-01 09:00:00', $tz));

        return $tz;
    }

    /**
     * Computes the next occurrence UTC timestamp at or after `$notBeforeUtc`,
     * evaluating local wall-clock time (`$anchorLocalDate $wallTime`) in `$creatorTimezone`.
     */
    #[\NoDiscard]
    public function nextOccurrenceUtc(
        string $rrule,
        string $creatorTimezone,
        string $anchorLocalDate,
        string $wallTime,
        DateTimeImmutable $notBeforeUtc,
        ?string $untilLocalDate = null,
    ): ?DateTimeImmutable {
        $tz = $this->assertValidRrule($rrule, $creatorTimezone);
        $dtStart = $this->parseLocalDateTime($anchorLocalDate, $wallTime, $tz);
        $untilLocal = $untilLocalDate !== null
            ? $this->parseLocalDateTime($untilLocalDate, '23:59:59', $tz)
            : null;

        $rule = $this->buildRRule($rrule, $dtStart, $untilLocal);
        $notBeforeLocal = $notBeforeUtc->setTimezone($tz);

        $occurrences = $rule->getOccurrencesAfter($notBeforeLocal, inclusive: true, limit: 1);
        if ($occurrences === []) {
            return null;
        }

        $nextLocal = DateTimeImmutable::createFromInterface($occurrences[0]);
        if ($untilLocal !== null && $nextLocal > $untilLocal) {
            return null;
        }

        return $nextLocal->setTimezone(new DateTimeZone('UTC'));
    }

    private function parseTimezone(string $creatorTimezone): DateTimeZone
    {
        $trimmed = trim($creatorTimezone);
        if ($trimmed === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timezone',
                detail: 'creator_timezone must not be empty.',
            );
        }

        try {
            return new DateTimeZone($trimmed);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timezone',
                detail: sprintf('Invalid IANA creator_timezone "%s".', $creatorTimezone),
            );
        }
    }

    private function parseLocalDateTime(string $localDate, string $wallTime, DateTimeZone $tz): DateTimeImmutable
    {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $localDate) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_recurrence_anchor',
                detail: 'anchor_local_date must be formatted as YYYY-MM-DD.',
            );
        }

        $normalizedTime = preg_match('/\A[0-9]{2}:[0-9]{2}\z/', $wallTime) === 1
            ? $wallTime.':00'
            : $wallTime;

        if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $normalizedTime) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_wall_time',
                detail: 'wall_time must be formatted as HH:MM or HH:MM:SS (< 24:00).',
            );
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localDate.' '.$normalizedTime, $tz);
        if ($parsed === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_recurrence_anchor',
                detail: 'Unable to parse recurrence anchor date/time.',
            );
        }

        return $parsed;
    }

    private function buildRRule(string $rrule, DateTimeImmutable $dtStart, ?DateTimeImmutable $untilLocal = null): RRule
    {
        if (! class_exists(RRule::class)) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tasks.rrule_engine_unavailable',
                detail: 'rlanvin/php-rrule engine is unavailable.',
            );
        }

        try {
            $parsed = RfcParser::parseRRule('DTSTART:'.$dtStart->format('Ymd\THis')."\nRRULE:".$rrule);
            $parsed['DTSTART'] = $dtStart;
            if ($untilLocal !== null && ! isset($parsed['COUNT']) && ! isset($parsed['UNTIL'])) {
                $parsed['UNTIL'] = $untilLocal;
            }

            return new RRule($parsed);
        } catch (InvalidArgumentException) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_rrule',
                detail: sprintf('Invalid RFC 5545 RRULE "%s".', $rrule),
            );
        }
    }

    /**
     * @param Closure(): ConnectionInterface $resolveDb
     */
    public static function recurrenceRepository(Closure $resolveDb): RecurrenceRepository
    {
        return new class($resolveDb) implements RecurrenceRepository {
            /** @param Closure(): ConnectionInterface $db */
            public function __construct(private readonly Closure $db) {}

            public function findById(string $companyId, string $ruleId): ?RecurrenceRule
            {
                $row = ($this->db)()->selectOne(
                    'SELECT * FROM tasks.tsk_recurrence_rules WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
                    [$companyId, $ruleId],
                );

                return $row !== null ? self::hydrate($row) : null;
            }

            public function findByTaskId(string $companyId, string $taskId): ?RecurrenceRule
            {
                $row = ($this->db)()->selectOne(
                    'SELECT r.* FROM tasks.tsk_recurrence_rules r
                     JOIN tasks.tsk_tasks t ON t.company_id = r.company_id AND t.recurrence_rule_id = r.id
                     WHERE r.company_id = ?::uuid AND t.id = ?::uuid LIMIT 1',
                    [$companyId, $taskId],
                );

                return $row !== null ? self::hydrate($row, $taskId) : null;
            }

            public function upsertRule(RecurrenceRule $rule): RecurrenceRule
            {
                $conn = ($this->db)();
                $row = $conn->selectOne(
                    'INSERT INTO tasks.tsk_recurrence_rules (id, company_id, project_id, task_type_id, template_id, author_id, title, description, rfc5545_rrule, tz_name, wall_time, anchor_local_date, until_local_date, catchup_policy, status, rule_version)
                     VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::time, ?::date, ?::date, ?, ?, ?)
                     ON CONFLICT (company_id, id) DO UPDATE SET
                        rfc5545_rrule = EXCLUDED.rfc5545_rrule,
                        tz_name = EXCLUDED.tz_name,
                        wall_time = EXCLUDED.wall_time,
                        anchor_local_date = EXCLUDED.anchor_local_date,
                        until_local_date = EXCLUDED.until_local_date,
                        catchup_policy = EXCLUDED.catchup_policy,
                        status = EXCLUDED.status,
                        rule_version = tasks.tsk_recurrence_rules.rule_version + 1
                     RETURNING *',
                    [$rule->id, $rule->companyId, $rule->projectId, $rule->taskTypeId, $rule->templateId, $rule->authorUserId, $rule->title, $rule->description, $rule->rrule, $rule->creatorTimezone, $rule->wallTime, $rule->anchorLocalDate, $rule->untilLocalDate, $rule->catchupPolicy, $rule->status, $rule->version],
                    false,
                );

                if ($rule->taskId !== null && $rule->taskId !== '') {
                    $conn->statement(
                        'UPDATE tasks.tsk_tasks SET recurrence_rule_id = ?::uuid, updated_at = pg_catalog.clock_timestamp()
                         WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL',
                        [$rule->id, $rule->companyId, $rule->taskId],
                    );
                }

                return $row !== null ? self::hydrate($row, $rule->taskId) : $rule;
            }

            private static function hydrate(mixed $row, ?string $taskId = null): RecurrenceRule
            {
                $d = $row instanceof stdClass ? (array) $row : (array) $row;

                return new RecurrenceRule(
                    id: (string) ($d['id'] ?? ''),
                    companyId: (string) ($d['company_id'] ?? ''),
                    authorUserId: (string) ($d['author_id'] ?? ''),
                    title: (string) ($d['title'] ?? ''),
                    rrule: (string) ($d['rfc5545_rrule'] ?? ''),
                    creatorTimezone: (string) ($d['tz_name'] ?? 'UTC'),
                    wallTime: (string) ($d['wall_time'] ?? '09:00:00'),
                    anchorLocalDate: (string) ($d['anchor_local_date'] ?? ''),
                    taskId: $taskId,
                    projectId: isset($d['project_id']) && is_string($d['project_id']) ? $d['project_id'] : null,
                    taskTypeId: isset($d['task_type_id']) && is_string($d['task_type_id']) ? $d['task_type_id'] : null,
                    templateId: isset($d['template_id']) && is_string($d['template_id']) ? $d['template_id'] : null,
                    description: isset($d['description']) && is_string($d['description']) ? $d['description'] : null,
                    untilLocalDate: isset($d['until_local_date']) && is_string($d['until_local_date']) ? $d['until_local_date'] : null,
                    materializedUntil: isset($d['materialized_until']) && is_string($d['materialized_until']) ? $d['materialized_until'] : null,
                    catchupPolicy: (string) ($d['catchup_policy'] ?? 'skip_missed'),
                    status: (string) ($d['status'] ?? 'active'),
                    version: (int) ($d['rule_version'] ?? 1),
                );
            }
        };
    }

    /**
     * @param Closure(): ?OperationContext $contextResolver
     */
    public static function wakeupScheduler(?WakeupDispatcher $dispatcher, Closure $contextResolver): WakeupScheduler
    {
        return new class($dispatcher, $contextResolver) implements WakeupScheduler {
            /**
             * @param Closure(): ?OperationContext $contextResolver
             */
            public function __construct(
                private readonly ?WakeupDispatcher $dispatcher,
                private readonly Closure $contextResolver,
            ) {}

            public function schedule(
                string $companyId,
                string $entityType,
                string $entityId,
                string $wakeupType,
                string $dedupeKey,
                DateTimeImmutable $dueAtUtc,
                array $payload = [],
                ?string $correlationId = null,
                ?OperationContext $context = null,
            ): string {
                $dispatcher = $this->requireDispatcher();
                $effectiveCtx = $this->requireContext($context, 'Scheduling a wakeup requires an active OperationContext with accountId.');

                return $dispatcher->dispatch(
                    new WakeupIntent(
                        entity: new EntityRef(EntityTypeKey::fromString($entityType), $entityId),
                        wakeupType: $wakeupType,
                        dedupeKey: $dedupeKey,
                        dueAt: $dueAtUtc,
                        payload: $payload,
                        correlationId: $correlationId,
                    ),
                    $effectiveCtx,
                );
            }

            public function cancel(
                string $companyId,
                string $wakeupType,
                string $dedupeKey,
                ?OperationContext $context = null,
            ): ?string {
                $dispatcher = $this->requireDispatcher();
                $effectiveCtx = $this->requireContext($context, 'Cancelling a wakeup requires an active OperationContext with accountId.');

                if (method_exists($dispatcher, 'cancel')) {
                    /** @var ?string $cancelledId */
                    $cancelledId = $dispatcher->cancel($companyId, $wakeupType, $dedupeKey, $effectiveCtx);

                    return $cancelledId;
                }

                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'tasks.wakeup_cancel_unsupported',
                    detail: 'Registered WakeupDispatcher does not implement wakeup cancellation; refusing raw legacy SQL or synthetic wakeup dispatch.',
                );
            }

            private function requireDispatcher(): WakeupDispatcher
            {
                if ($this->dispatcher === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Unavailable,
                        errorCode: 'tasks.wakeup_dispatcher_unavailable',
                        detail: 'WakeupDispatcher is not registered; refusing to fabricate a wakeup ID.',
                    );
                }

                return $this->dispatcher;
            }

            private function requireContext(?OperationContext $context, string $detail): OperationContext
            {
                $effectiveCtx = $context ?? ($this->contextResolver)();
                if (! $effectiveCtx instanceof OperationContext) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'tasks.operation_context_required',
                        detail: $detail,
                    );
                }

                return $effectiveCtx;
            }
        };
    }
}
