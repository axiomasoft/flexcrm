<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

interface TaskRepository
{
    public function find(string $company, string $id, bool $lock = false): TaskSnapshot;

    public function applyTransition(TaskSnapshot $task, TaskTransition $action, string $target, DateTimeImmutable $at, ?string $reason): int;

    /** @param array<string, mixed> $fields */
    public function create(string $company, string $author, array $fields, DateTimeImmutable $at): TaskSnapshot;

    /** @return array<string, mixed> */
    public function details(string $company, string $id): array;

    /** @param array<string, mixed> $fields */
    public function update(TaskSnapshot $task, array $fields): TaskSnapshot;

    public function delete(TaskSnapshot $task): int;

    /** @return list<array<string, mixed>> */
    public function page(PreparedAuthorization $grant, SavedViewVisibility $visibility, ?string $after): array;

    public function nextEventSequence(object $db, string $company, string $id): int;
}
