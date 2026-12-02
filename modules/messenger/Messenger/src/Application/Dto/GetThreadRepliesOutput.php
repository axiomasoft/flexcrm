<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetThreadRepliesOutput
{
    /**
     * @param list<MessengerMessageItemDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
