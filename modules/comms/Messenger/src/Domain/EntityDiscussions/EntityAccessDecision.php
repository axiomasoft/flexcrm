<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

final readonly class EntityAccessDecision
{
    /** @param array<string, string> $subscribers User UUID to server-verified subscription reason. */
    public function __construct(
        public bool $allowed,
        public ?bool $archived = null,
        public array $subscribers = [],
    ) {}
}
