<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class UpdateSprintInput
{
    /**
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $goal = null,
        public ?string $status = null,
        public ?string $startsAt = null,
        public ?string $endsAt = null,
        public array $providedFields = [],
    ) {}
}
