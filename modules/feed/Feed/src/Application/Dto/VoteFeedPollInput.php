<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class VoteFeedPollInput
{
    public function __construct(
        public string $pollId,
        public string $optionId,
    ) {}
}
