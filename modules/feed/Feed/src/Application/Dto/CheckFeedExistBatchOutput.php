<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class CheckFeedExistBatchOutput
{
    /**
     * @param list<FeedEntityExistenceDto> $results
     */
    public function __construct(
        public array $results,
    ) {}
}
