<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class AckRecipientStatusDto
{
    public function __construct(
        public string $recipientUserId,
        public ?string $acknowledgedAt = null,
    ) {}
}
