<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Data;

final readonly class RoleMutationCommand
{
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public string $traceparent,
        public object $rawCall,
        public ?string $ifMatch = null,
        public ?string $userId = null,
        public ?string $departmentId = null,
        public bool $isDefault = false,
        public array $permissions = [],
    ) {}
}
