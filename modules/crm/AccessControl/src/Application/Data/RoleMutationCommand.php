<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Data;

final readonly class RoleMutationCommand
{
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public string $traceparent,
        public object $rawCall,
    ) {}
}
