<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence;

use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use stdClass;

final readonly class StoredTaskTemplate
{
    /**
     * @param list<array{from: string, to: string, dependency_type?: string, lag_work_minutes?: int}> $edges
     * @param array<string, string> $bindings
     */
    private function __construct(public array $edges, public array $bindings, public ?string $recurrence) {}

    /** @param array<string, mixed> $row */
    public static function header(array $row): self
    {
        $rawEdges = json_decode($row['dag_edges_json'] ?? '[]', depth: 16, flags: JSON_THROW_ON_ERROR);
        $rawBindings = json_decode($row['role_bindings_json'] ?? '{}', depth: 16, flags: JSON_THROW_ON_ERROR);
        // Older writes encoded sequential numeric role slots as a JSON list.
        if (!is_array($rawEdges) || (!$rawBindings instanceof stdClass && (!is_array($rawBindings) || $rawBindings === []))) {
            throw self::invalidStorage();
        }

        $edges = [];
        foreach ($rawEdges as $edge) {
            if (!$edge instanceof stdClass || !is_string($edge->from ?? null) || !is_string($edge->to ?? null)
                || (property_exists($edge, 'dependency_type') && (!is_string($edge->dependency_type) || DependencyType::tryFrom($edge->dependency_type) === null))
                || (property_exists($edge, 'lag_work_minutes') && !is_int($edge->lag_work_minutes))) {
                throw self::invalidStorage();
            }
            $edges[] = (array) $edge;
        }

        $bindings = [];
        foreach ($rawBindings as $slot => $user) {
            if (!is_string($user)) {
                throw self::invalidStorage();
            }
            $bindings[$slot] = $user;
        }

        return new self($edges, $bindings, $row['recurrence_rrule'] ?? null);
    }

    /** @return array{array<string, mixed>|null, list<array<string, mixed>>} */
    public function child(string $json, ?bool $previousUsesWorkdayOffsets): array
    {
        $entries = json_decode($json, depth: 16, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries)) {
            throw self::invalidStorage();
        }

        $meta = null;
        $dependencies = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof stdClass) {
                throw self::invalidStorage();
            }
            if (!property_exists($entry, 'kind')) {
                $dependencies[] = (array) $entry;
                continue;
            }
            if ($entry->kind !== 'node_meta' || $meta !== null) {
                throw self::invalidStorage();
            }
            $meta = (array) $entry;
        }

        $usesWorkdayOffsets = $meta !== null;
        if (($previousUsesWorkdayOffsets !== null && $previousUsesWorkdayOffsets !== $usesWorkdayOffsets)
            || ($usesWorkdayOffsets && $dependencies !== [])
            || (!$usesWorkdayOffsets && ($this->edges !== [] || $this->bindings !== [] || $this->recurrence !== null))) {
            throw self::invalidStorage();
        }

        return [$meta, $dependencies];
    }

    private static function invalidStorage(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Invalid persisted template format.', 'validation_failed');
    }
}
