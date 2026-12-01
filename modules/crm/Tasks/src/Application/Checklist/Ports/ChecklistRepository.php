<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Checklist\Ports;

interface ChecklistRepository
{
    public function count(string $company, string $taskId): int;

    public function add(string $company, string $taskId, string $title, int $position): string;

    public function toggle(string $company, string $taskId, string $itemId, string $actor, ?bool $completed): bool;

    public function remove(string $company, string $taskId, string $itemId): void;
}
