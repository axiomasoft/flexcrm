<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class UpdateTaskRecurrenceInput
{
    /**
     * @param array<string, mixed>|null $futureTemplate
     */
    public function __construct(
        public string $id,
        public int $ruleVersion,
        public ?string $status = null,
        public ?array $futureTemplate = null,
        public string $scope = 'future',
        public ?string $occurrenceKey = null,
    ) {}
}
