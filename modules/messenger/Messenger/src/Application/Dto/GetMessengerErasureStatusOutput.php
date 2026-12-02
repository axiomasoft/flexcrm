<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetMessengerErasureStatusOutput
{
    public function __construct(
        public string $erasureJobId,
        public string $status,
        public int $purgedCount,
        public int $heldCount,
    ) {}
}
