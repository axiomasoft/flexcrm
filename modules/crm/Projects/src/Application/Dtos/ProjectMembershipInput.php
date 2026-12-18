<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

final readonly class ProjectMembershipInput
{
    public function __construct(
        public string $id,
        public string $userId,
        public string $role,
        public string $action,
        public int $expectedVersion,
    ) {}
}
