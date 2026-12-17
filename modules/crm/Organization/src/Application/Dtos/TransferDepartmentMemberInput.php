<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Dtos;

final readonly class TransferDepartmentMemberInput
{
    public function __construct(
        public string $departmentId,
        public string $userId,
        public string $targetDepartmentId,
        public string $memberRole,
        public bool $isPrimary,
        public string $previewRef,
        public int $expectedOrgEpoch,
    ) {}

    public function previewInput(): DepartmentChangePreviewInput
    {
        return new DepartmentChangePreviewInput(
            departmentId: $this->departmentId,
            change: 'reassign',
            expectedVersion: null,
            userId: $this->userId,
            targetDepartmentId: $this->targetDepartmentId,
            memberRole: $this->memberRole,
            isPrimary: $this->isPrimary,
        );
    }
}
