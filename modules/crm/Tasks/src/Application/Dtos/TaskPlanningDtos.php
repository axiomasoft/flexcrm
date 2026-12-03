<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class ListPlanningRecordsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class GetPlanningRecordInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class DeletePlanningRecordInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class CreateStageInput
{
    /**
     * @param list<string>|null $requiredFieldKeys
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $name,
        public string $projectId,
        public ?string $taskTypeId = null,
        public ?string $autoStatus = null,
        public ?array $requiredFieldKeys = null,
        public ?int $sortOrder = null,
        public ?int $wipLimit = null,
        public array $providedFields = [],
    ) {}
}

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

final readonly class CreateTaskTypeInput
{
    /**
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $slug,
        public ?string $parentTypeId = null,
        public ?bool $requiresAcceptance = null,
        public ?bool $isArchived = null,
        public array $providedFields = [],
    ) {}
}

final readonly class UpdateTaskTypeInput
{
    /**
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $id,
        public ?string $slug = null,
        public ?string $parentTypeId = null,
        public ?bool $requiresAcceptance = null,
        public ?bool $isArchived = null,
        public array $providedFields = [],
    ) {}
}
