<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};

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
        if ($this->status === 'read_only_merged') {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.channel_read_only_merged', 'Entity discussion channel is read-only merged.');
        }
        if ($this->status !== 'active') {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.entity_archived', 'Entity discussion channel is archived.');
        }
    }

    public function requireVersion(int $expected): void
    {
        if ($this->aclVersion !== $expected) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity channel ACL version mismatch.');
        }
        $this->requireActive();
    }
}
