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
        public string $visibility = 'private',
        /** @var list<array{userId:string,role:string}> */
        public array $memberRefs = [],
        /** @var array<string,bool> */
        public array $switches = [],
        public string $guestScope = 'assigned_or_followed_only',
        public ?string $goal = null,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
        /** @var list<string> */
        public array $tags = [],
    ) {}
}
