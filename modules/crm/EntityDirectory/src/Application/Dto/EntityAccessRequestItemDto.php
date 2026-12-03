<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntityAccessRequestItemDto
{
    public function __construct(
        public string $type,
        public string $id,
        public ?int $min_acl_version = null,
    ) {}
}
