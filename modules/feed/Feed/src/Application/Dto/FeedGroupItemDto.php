<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class FeedGroupItemDto
{
    public function __construct(
        public string $groupId,
        public string $name,
        public int $memberCount,
        public bool $isProjectGroup = false,
    ) {}
}
