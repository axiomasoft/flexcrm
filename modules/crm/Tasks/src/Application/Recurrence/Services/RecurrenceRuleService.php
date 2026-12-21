<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use Illuminate\Database\ConnectionInterface;

final readonly class RecurrenceRuleService
{
    private const string WINDOW = 'tasks.recurrence_window_days';
    private const array CREATE_FIELDS = [
        'project_id', 'task_type_id', 'title', 'description', 'rfc5545_rrule', 'tz_name', 'wall_time',
        'anchor_local_date', 'until_local_date', 'catchup_policy',
    ];
    private const array READABLE = [
        'id', 'project_id', 'task_type_id', 'title', 'description', 'rfc5545_rrule', 'tz_name', 'wall_time',
        'anchor_local_date', 'until_local_date', 'materialized_until', 'catchup_policy', 'status', 'rule_version',
    ];

    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private TariffGatePort $tariffs,
        private RecurrenceRepository $rules,
        private RecurrenceDateExpander $dates,
        private RecurrenceWakeupScheduler $scheduler,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(array $input): string
    {
        if (array_diff(array_keys($input), self::CREATE_FIELDS) !== []
            || !in_array($input['catchup_policy'] ?? null, ['skip_missed', 'create_latest'], true)) {
            throw TaskRuleViolation::invalidInput('Invalid recurrence fields.', 'validation_failed');
        }
        [$company, $actor] = $this->identity();
        $grant = $this->access->prepare(
            'tsk.task.create', array_keys($input), feature: TaskDependencyService::FEATURE, input: $input,
            resource: self::facts($company, $actor, $input['project_id'] ?? null),
        );

        $schedule = new FloatingRecurrence($input['rfc5545_rrule'], $input['tz_name'], $input['wall_time'],
            $input['anchor_local_date'], $input['until_local_date'] ?? null);
        $this->dates->validate($schedule);
        $input['title'] = self::title($input['title']);
        $input['wall_time'] = $schedule->wallTime;
        $days = $this->tariffs->limitFor($grant->accountId, self::WINDOW, write: true, minimumEpoch: $grant->policyEpoch);
        $window = $days === null ? 30 : min(30, (int) $days);
        if ($window < 1) {
            throw TaskRuleViolation::invalidInput('The licensed recurrence window must be at least one day.', 'tsk_recurrence_window_invalid');
        }

        return $this->access->execute($grant, function (ConnectionInterface $db) use ($company, $actor, $input, $window): string {
            $id = $this->rules->create($db, $company, $actor, $input + ['window_days' => $window]);
            $this->scheduler->schedule($db, $company, $id, 1, new DateTimeImmutable(), 'initial');

            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function read(string $id): array
    {
        $snapshot = $this->snapshot($id);
        $grant = $this->access->prepare(
            'tsk.task.view', self::READABLE, feature: TaskDependencyService::FEATURE,
            resource: self::facts($snapshot->companyId, $snapshot->authorId, $snapshot->projectId),
        );

        return $this->access->execute($grant, function (ConnectionInterface $db) use ($grant, $snapshot): array {
            $rule = $this->rules->find($db, $snapshot->companyId, $snapshot->id);
            if ($rule === null || $rule->version !== $snapshot->version) {
                throw self::stale();
            }

            return $this->fields->projectRead($grant->fields, [
                'id' => $rule->id, 'project_id' => $rule->projectId, 'task_type_id' => $rule->taskTypeId,
                'title' => $rule->title, 'description' => $rule->description, 'rfc5545_rrule' => $rule->schedule->rrule,
                'tz_name' => $rule->schedule->zone->getName(), 'wall_time' => $rule->schedule->wallTime,
                'anchor_local_date' => $rule->schedule->anchor->format('Y-m-d'),
                'until_local_date' => $rule->schedule->until?->format('Y-m-d'),
                'materialized_until' => $rule->materializedUntil?->format('Y-m-d'),
                'catchup_policy' => $rule->catchupPolicy, 'status' => $rule->status, 'rule_version' => $rule->version,
            ]);
        });
    }

    /** @param array{title?: string, description?: ?string, status?: string} $changes */
    public function update(
        string $id,
        int $version,
        array $changes,
        string $scope = 'future',
        ?string $occurrenceKey = null,
    ): int {
        $rule = $this->snapshot($id);
        $grant = $this->access->prepare(
            'tsk.task.edit', array_keys($changes), feature: TaskDependencyService::FEATURE, input: $changes,
            resource: self::facts($rule->companyId, $rule->authorId, $rule->projectId),
        );
        if ($version !== $rule->version || $rule->status === 'archived') {
            throw self::stale();
        }
        if ($changes === [] || array_diff(array_keys($changes), ['title', 'description', 'status']) !== []
            || (isset($changes['status']) && !in_array($changes['status'], ['active', 'paused', 'archived'], true))) {
            throw TaskRuleViolation::invalidInput('Supply a future template or a valid recurrence status.', 'validation_failed');
        }
        if (isset($changes['title'])) {
            $changes['title'] = self::title($changes['title']);
        }
        $status = $changes['status'] ?? $rule->status;

        return $this->access->execute($grant, function (ConnectionInterface $db) use ($rule, $changes, $status, $scope, $occurrenceKey): int {
            $current = $this->rules->find($db, $rule->companyId, $rule->id, lock: true);
            if ($current === null || $current->version !== $rule->version) {
                throw self::stale();
            }
            if ($scope === 'existing_occurrence') {
                if ($occurrenceKey === null || trim($occurrenceKey) === '') {
                    throw TaskRuleViolation::invalidInput('occurrenceKey is required for existing_occurrence scope.', 'validation_failed');
                }
                if ($this->rules instanceof \FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgRecurrenceRepository) {
                    $this->rules->detachOccurrence($db, $current, trim($occurrenceKey), $changes);
                }

                return $current->version;
            }
            $this->rules->update($db, $current, $changes);
            $nextVersion = $rule->version + 1;
            if ($status === 'active') {
                $this->scheduler->schedule($db, $rule->companyId, $rule->id, $nextVersion, new DateTimeImmutable(), 'initial');
            }

            return $nextVersion;
        });
    }

    private function snapshot(string $id): RecurrenceRule
    {
        [$company] = $this->identity();

        return $this->db->run(fn (): RecurrenceRule => $this->rules->find($this->db->connection(), $company, $id)
            ?? throw TaskRuleViolation::notFound('tsk_recurrence_rule_not_found', 'Recurrence rule not found.'));
    }

    /** @return array{string, string} */
    private function identity(): array
    {
        $scope = $this->db->run($this->db->scope(...));
        if ($scope->scopeId === null || $scope->actorId === null) {
            throw TaskRuleViolation::denied('authorization_denied', 'An active company and actor are required.');
        }

        return [$scope->scopeId, $scope->actorId];
    }

    /** @return array<string, string|null> */
    private static function facts(string $company, string $owner, ?string $project): array
    {
        return [
            'company_id' => $company, 'owner_id' => $owner, 'author_id' => $owner,
            'assignee_id' => $owner, 'pipeline_id' => $project,
        ];
    }

    private static function title(string $title): string
    {
        if (trim($title) === '' || mb_strlen($title) > 255) {
            throw TaskRuleViolation::invalidInput('Invalid recurring task title.', 'validation_failed');
        }

        return trim($title);
    }

    private static function stale(): TaskRuleViolation
    {
        return TaskRuleViolation::conflict('stale_version', 'The recurrence rule changed. Refresh and retry.');
    }
}
