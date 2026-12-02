<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class GetFeedSummaryBatchOutput
{
    /**
     * @param list<FeedEntitySummaryDto> $summaries
     */
    public function __construct(
        public array $summaries,
    ) {}
}
