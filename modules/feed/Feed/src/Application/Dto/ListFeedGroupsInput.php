<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class ListFeedGroupsInput
{
    public function __construct(
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
