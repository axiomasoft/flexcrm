<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\Blueprint;

/**
 * Instantiates TaskTemplateBlueprint / ProjectTemplateBlueprint specs:
 * resolves `roleBinding`, expands `dag_edges` in topological order, preserves `recurrence_rrule`,
 * and calculates `relativeOffset` due dates over working days via `WorkCalendarReader` (`Calendar`).
 */
final readonly class BlueprintInstantiationService
{
    private const string DATE_PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';

    /**
     * @param (Closure(string, DateTimeImmutable): bool)|object|null $workCalendarReader
     *        WorkCalendarReader adapter: closure `fn(string $companyId, DateTimeImmutable $day): bool`,
     *        or object exposing `addWorkingDays(string, DateTimeImmutable, int): DateTimeImmutable`
     *        and/or `isWorkingDay(string, DateTimeImmutable): bool`.
     */
    public function __construct(
        private ?object $workCalendarReader = null,
    ) {}

    /**
     * @param array<string, string> $roleBindings Map of role slot key => user UUID
     * @return array{
     *     blueprint_id: string,
     *     blueprint_kind: string,
     *     anchor_date: string,
     *     recurrence_rrule: ?string,
     *     tasks: list<array{
     *         key: string,
     *         title: string,
     *         assignee_user_id: ?string,
     *         role_slot: ?string,
     *         relative_offset_workdays: int,
     *         due_date: string
     *     }>,
     *     dag_edges: list<array{from: string, to: string}>
     * }
     */
    #[\NoDiscard]
    public function instantiate(
        Blueprint $blueprint,
        string $companyId,
        string $anchorDateIso,
        array $roleBindings = [],
    ): array {
        $anchor = self::parseDate($anchorDateIso);
        $spec = $blueprint->spec;

        /** @var array<string, string> $defaultBindings */
        $defaultBindings = [];
        if (isset($spec['roleBinding']) && is_array($spec['roleBinding'])) {
            foreach ($spec['roleBinding'] as $slot => $userId) {
                if (is_string($slot) && is_string($userId) && trim($userId) !== '') {
                    $defaultBindings[$slot] = trim($userId);
                }
            }
        }
        $effectiveBindings = array_merge($defaultBindings, $roleBindings);

        /** @var array<string, array<string, mixed>> $tasksByKey */
        $tasksByKey = [];
        /** @var list<string> $originalOrder */
        $originalOrder = [];
        $rawTasks = is_array($spec['tasks'] ?? null) ? $spec['tasks'] : [];
        foreach ($rawTasks as $rawTask) {
            if (! is_array($rawTask) || ! is_string($rawTask['key'] ?? null)) {
                continue;
            }
            $key = $rawTask['key'];
            $tasksByKey[$key] = $rawTask;
            $originalOrder[] = $key;
        }

        /** @var list<array{from: string, to: string}> $edges */
        $edges = [];
        /** @var array<string, list<string>> $predecessors */
        $predecessors = [];
        /** @var array<string, list<string>> $adj */
        $adj = [];
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        foreach ($originalOrder as $k) {
            $predecessors[$k] = [];
            $adj[$k] = [];
            $inDegree[$k] = 0;
        }

        $rawEdges = is_array($spec['dag_edges'] ?? null) ? $spec['dag_edges'] : [];
        foreach ($rawEdges as $rawEdge) {
            if (! is_array($rawEdge) || ! is_string($rawEdge['from'] ?? null) || ! is_string($rawEdge['to'] ?? null)) {
                continue;
            }
            $from = $rawEdge['from'];
            $to = $rawEdge['to'];
            if (! isset($tasksByKey[$from]) || ! isset($tasksByKey[$to])) {
                continue;
            }
            $edges[] = ['from' => $from, 'to' => $to];
            $adj[$from][] = $to;
            $predecessors[$to][] = $from;
            ++$inDegree[$to];
        }

        $queue = [];
        foreach ($originalOrder as $k) {
            if ($inDegree[$k] === 0) {
                $queue[] = $k;
            }
        }

        /** @var list<string> $topoOrder */
        $topoOrder = [];
        while ($queue !== []) {
            $curr = array_shift($queue);
            $topoOrder[] = $curr;
            foreach ($adj[$curr] as $next) {
                --$inDegree[$next];
                if ($inDegree[$next] === 0) {
                    $queue[] = $next;
                }
            }
        }

        /** @var array<string, DateTimeImmutable> $computedDueByKey */
        $computedDueByKey = [];
        /** @var list<array{key: string, title: string, assignee_user_id: ?string, role_slot: ?string, relative_offset_workdays: int, due_date: string}> $instantiatedTasks */
        $instantiatedTasks = [];

        foreach ($topoOrder as $key) {
            $task = $tasksByKey[$key];
            $offset = is_int($task['relativeOffset'] ?? null) ? $task['relativeOffset'] : 0;

            $baseDate = $anchor;
            $chainFromPredecessor = ($task['relativeToPredecessor'] ?? false) === true;
            if ($chainFromPredecessor && $predecessors[$key] !== []) {
                foreach ($predecessors[$key] as $predKey) {
                    $predDate = $computedDueByKey[$predKey] ?? $anchor;
                    if ($predDate > $baseDate) {
                        $baseDate = $predDate;
                    }
                }
            }

            $dueDate = $this->addWorkingDays($companyId, $baseDate, $offset);
            $computedDueByKey[$key] = $dueDate;

            $roleSlot = is_string($task['roleSlot'] ?? null) ? $task['roleSlot'] : null;
            $assigneeUserId = $roleSlot !== null ? ($effectiveBindings[$roleSlot] ?? null) : null;

            $instantiatedTasks[] = [
                'key' => $key,
                'title' => (string) ($task['title'] ?? $key),
                'assignee_user_id' => $assigneeUserId,
                'role_slot' => $roleSlot,
                'relative_offset_workdays' => $offset,
                'due_date' => $dueDate->format('Y-m-d'),
            ];
        }

        $rrule = is_string($spec['recurrence_rrule'] ?? null) ? $spec['recurrence_rrule'] : null;

        return [
            'blueprint_id' => $blueprint->id,
            'blueprint_kind' => $blueprint->blueprintKind,
            'anchor_date' => $anchor->format('Y-m-d'),
            'recurrence_rrule' => $rrule,
            'tasks' => $instantiatedTasks,
            'dag_edges' => $edges,
        ];
    }

    /**
     * Advances a date by `$workDaysOffset` working days using the configured WorkCalendarReader.
     */
    #[\NoDiscard]
    public function addWorkingDays(string $companyId, DateTimeImmutable $startDate, int $workDaysOffset): DateTimeImmutable
    {
        if ($workDaysOffset < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_blueprint_offset',
                detail: 'relativeOffset workdays must be >= 0.',
            );
        }

        if (is_object($this->workCalendarReader)
            && ! ($this->workCalendarReader instanceof Closure)
            && method_exists($this->workCalendarReader, 'addWorkingDays')) {
            /** @var mixed $result */
            $result = $this->workCalendarReader->addWorkingDays($companyId, $startDate, $workDaysOffset);
            if ($result instanceof DateTimeImmutable) {
                return $result;
            }
        }

        $cursor = $startDate;
        $remaining = $workDaysOffset;
        $guard = 0;

        if ($remaining === 0) {
            while (! $this->isWorkingDay($companyId, $cursor) && $guard < 3660) {
                $cursor = $cursor->modify('+1 day');
                ++$guard;
            }

            return $cursor;
        }

        while ($remaining > 0 && $guard < 3660) {
            $cursor = $cursor->modify('+1 day');
            ++$guard;
            if ($this->isWorkingDay($companyId, $cursor)) {
                --$remaining;
            }
        }

        return $cursor;
    }

    private function isWorkingDay(string $companyId, DateTimeImmutable $day): bool
    {
        if ($this->workCalendarReader instanceof Closure) {
            return (bool) ($this->workCalendarReader)($companyId, $day);
        }

        if (is_object($this->workCalendarReader) && method_exists($this->workCalendarReader, 'isWorkingDay')) {
            return (bool) $this->workCalendarReader->isWorkingDay($companyId, $day);
        }

        return (int) $day->format('N') <= 5;
    }

    private static function parseDate(string $dateIso): DateTimeImmutable
    {
        $trimmed = trim($dateIso);
        if (preg_match(self::DATE_PATTERN, $trimmed) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_anchor_date',
                detail: sprintf('Anchor date "%s" must be an ISO date YYYY-MM-DD.', $dateIso),
            );
        }

        $utc = new DateTimeZone('UTC');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $utc);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_anchor_date',
                detail: sprintf('Anchor date "%s" is not a valid calendar date.', $dateIso),
            );
        }

        return $parsed;
    }
}
