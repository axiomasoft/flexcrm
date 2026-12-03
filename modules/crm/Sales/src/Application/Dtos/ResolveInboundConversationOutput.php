<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class ResolveInboundConversationOutput
{
    public function __construct(
        public string $conversationId,
        public string $status,
        public bool $reopened,
        public bool $needsDisambiguation = false,
    ) {}
}
