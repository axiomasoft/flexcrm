<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class ResolveFeedAccessBatchInput
{
    /**
     * @param list<FeedEntityRefDto> $items
     */
    public function __construct(
        public array $items,
        public string $ability = 'view',
    ) {}
}
