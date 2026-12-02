<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class ListOmnichannelChannelsOutput
{
    /**
     * @param list<OmnichannelChannelItemDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
