<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetMessengerErasureStatusInput
{
    public function __construct(
        public string $erasureJobId,
    ) {}
}
