<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class ResolveFeedAccessBatchOutput
{
    /**
     * @param list<FeedEntityAccessDecisionDto> $decisions
     */
    public function __construct(
        public array $decisions,
    ) {}
}
