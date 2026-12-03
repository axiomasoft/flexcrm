<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class UpdateStageInput
{
    /**
     * @param list<string>|null $requiredFieldKeys
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $id,
        public ?string $taskTypeId = null,
        public ?string $name = null,
        public ?string $autoStatus = null,
        public ?array $requiredFieldKeys = null,
        public ?int $sortOrder = null,
        public ?int $wipLimit = null,
        public array $providedFields = [],
    ) {}
}
