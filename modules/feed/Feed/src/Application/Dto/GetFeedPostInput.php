<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class GetFeedPostInput
{
    public function __construct(
        public string $postId,
    ) {}
}
