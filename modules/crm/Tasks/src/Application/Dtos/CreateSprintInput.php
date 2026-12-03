<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateSprintInput
{
    /**
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $name,
        public string $projectId,
        public string $startsAt,
        public string $endsAt,
        public ?string $goal = null,
        public ?string $status = null,
        public array $providedFields = [],
    ) {}
}
