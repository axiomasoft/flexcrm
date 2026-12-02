<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class FeedPollOptionResultDto
{
    public function __construct(
        public string $optionId,
        public string $label,
        public int $votes,
    ) {}
}
