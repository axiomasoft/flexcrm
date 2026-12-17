<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Dtos;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;

final readonly class DepartmentChangePreviewInput
{
    /** @param 'move'|'close'|'reassign' $change */
    public function __construct(
        public string $departmentId,
        public string $change,
        public ?int $expectedVersion,
        public ?string $parentId = null,
        public bool $parentSpecified = false,
        public ?string $headId = null,
        public bool $headSpecified = false,
        public ?string $userId = null,
        public ?string $targetDepartmentId = null,
        public ?string $memberRole = null,
        public ?bool $isPrimary = null,
    ) {
        if ($change === 'reassign' && ($userId === null || $targetDepartmentId === null || $departmentId === $targetDepartmentId)) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
    }

    public static function from(array $input): self
    {
        return new self(
            departmentId: $input['departmentId'],
            change: $input['change'],
            expectedVersion: (int) $input['expectedVersion'],
            parentId: $input['parentId'] ?? null,
            parentSpecified: array_key_exists('parentId', $input),
            headId: $input['headId'] ?? null,
            headSpecified: array_key_exists('headId', $input),
            userId: $input['userId'] ?? null,
            targetDepartmentId: $input['targetDepartmentId'] ?? null,
            memberRole: $input['memberRole'] ?? null,
            isPrimary: isset($input['isPrimary']) ? (bool) $input['isPrimary'] : null,
        );
    }
}
