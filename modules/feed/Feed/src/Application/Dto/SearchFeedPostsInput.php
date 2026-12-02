<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class SearchFeedPostsInput
{
    public function __construct(
        public string $query,
        public ?string $groupId = null,
        public int $limit = 20,
    ) {}
}
