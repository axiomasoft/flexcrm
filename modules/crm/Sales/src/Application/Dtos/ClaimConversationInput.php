<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class ClaimConversationInput
{
    public function __construct(
        public ?string $conversationId = null,
        public ?string $departmentId = null,
        public ?int $version = null,
    ) {}
}
