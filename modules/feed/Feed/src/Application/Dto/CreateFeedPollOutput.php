<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class CreateFeedPollOutput
{
    public function __construct(
        public string $pollId,
        public string $postId,
        public bool $isAnonymous,
    ) {}
}
