<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Data;

final readonly class RoleMutationOutcome
{
    /** @param ?array<string, mixed> $body */
    public function __construct(
        public int $status,
        public ?array $body = null,
        public bool $replayed = false,
    ) {}
}
