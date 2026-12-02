<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetUnreadSummaryInput
{
    public function __construct(
        public bool $includeMuted = false,
    ) {}
}
