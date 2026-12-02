<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class ListOmnichannelChannelsInput
{
    public function __construct(
        public ?string $provider = null,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
