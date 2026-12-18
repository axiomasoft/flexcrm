<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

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
        public ?string $visibility = null,
        public ?int $expectedVersion = null,
        public ?string $retryOperationId = null,
    ) {}
}
