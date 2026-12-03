<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class BumpPermissionVersionInput
{
    public function __construct(
        public string $scopeVector,
        public ?string $targetId = null,
    ) {}
}
