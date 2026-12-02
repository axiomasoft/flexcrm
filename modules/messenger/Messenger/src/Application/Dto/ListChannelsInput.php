<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class ListChannelsInput
{
    public function __construct(
        public ?string $afterId = null,
        public int $limit = 50,
    ) {}
}
