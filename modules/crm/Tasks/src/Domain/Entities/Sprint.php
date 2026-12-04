<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;

/**
 * Scrum / planning sprint owned by a project (`tasks.tsk_sprints`).
 */
final readonly class Sprint
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $projectId,
        public string $name,
        public string $status,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public ?string $goal = null,
    ) {}
}
