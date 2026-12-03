<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class ListProjectsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class GetProjectInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class CreateProjectInput
{
    public function __construct(
        public string $code,
        public string $name,
        public ?string $description = null,
        public ?string $ownerId = null,
        public ?string $departmentId = null,
        public ?string $groupId = null,
        public ?string $defaultTaskTypeId = null,
        public ?bool $autoScheduleDag = null,
        public ?string $status = null,
        /** @var list<string> */
        public array $providedFields = [],
    ) {}
}

final readonly class UpdateProjectInput
{
    public function __construct(
        public string $id,
        public ?string $code = null,
        public ?string $name = null,
        public ?string $description = null,
        public ?string $ownerId = null,
        public ?string $departmentId = null,
        public ?string $groupId = null,
        public ?string $defaultTaskTypeId = null,
        public ?bool $autoScheduleDag = null,
        public ?string $status = null,
        /** @var list<string> */
        public array $providedFields = [],
    ) {}
}

final readonly class DeleteProjectInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class CreatedProjectOutput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class ProjectsPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $items
     */
    public function __construct(
        public array $items,
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}
