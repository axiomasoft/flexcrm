<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class ClaimConversationOutput
{
    public function __construct(
        public bool $claimed,
        public ?string $conversationId = null,
        public ?string $status = null,
        public ?string $assignedUserId = null,
        public ?int $version = null,
        public ?string $queueDepartmentId = null,
    ) {}
}
