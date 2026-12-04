<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;

/**
 * Task blueprint / template supporting `roleBinding`, `dag_edges`, `recurrence_rrule`, and `relativeOffset`.
 */
final readonly class TaskTemplate
{
    /**
     * @param list<array{
     *     node_key: string,
     *     title: string,
     *     parent_node_key?: ?string,
     *     role_slot?: ?string,
     *     relative_offset_workdays?: int,
     *     relative_start_offset_min?: int,
     *     relative_due_offset_min?: int,
     *     estimated_seconds?: int,
     *     requires_acceptance?: bool
     * }> $nodes
     * @param array<string, string> $roleBindings Map of role_slot => default user UUID
     * @param list<array{from: string, to: string, dependency_type?: string, lag_work_minutes?: int}> $dagEdges
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $title,
        public string $authorUserId,
        public array $nodes,
        public array $roleBindings = [],
        public array $dagEdges = [],
        public ?string $recurrenceRrule = null,
        public int $version = 1,
        public ?DateTimeImmutable $archivedAt = null,
    ) {}
}
