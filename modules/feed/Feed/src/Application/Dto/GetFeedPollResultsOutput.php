<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class GetFeedPollResultsOutput
{
    /**
     * @param list<FeedPollOptionResultDto> $options
     */
    public function __construct(
        public string $pollId,
        public bool $isAnonymous,
        public int $totalVotes,
        public array $options,
    ) {}
}
