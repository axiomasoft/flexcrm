<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class ListFeedPostsInput
{
    public function __construct(
        public ?string $groupId = null,
        public ?string $cursor = null,
        public int $limit = 20,
    ) {}
}
