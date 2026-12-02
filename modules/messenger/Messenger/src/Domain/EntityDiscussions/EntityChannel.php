<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

final readonly class EntityChannel
{
    public function __construct(
        public string $channelId,
        public int $aclVersion,
        public string $status,
        public int $lastMessageSeq = 0,
    ) {}

    public function requireActive(): void
    {
        if ($this->status !== 'active') {
            throw new MessengerProblem(409, 'entity_archived');
        }
    }

    public function requireVersion(int $expected): void
    {
        if ($this->aclVersion !== $expected) {
            throw new MessengerProblem(403, 'entity_access_denied');
        }
        $this->requireActive();
    }
}
