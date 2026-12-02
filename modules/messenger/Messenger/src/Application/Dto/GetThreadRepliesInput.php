<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetThreadRepliesInput
{
    public function __construct(
        public string $messageId,
        public ?string $cursor = null,
    ) {}
}
