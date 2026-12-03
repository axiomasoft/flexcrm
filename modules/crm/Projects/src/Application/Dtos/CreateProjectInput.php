<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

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
