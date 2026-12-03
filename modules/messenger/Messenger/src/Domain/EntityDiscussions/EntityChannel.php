<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;

final readonly class EntityChannel
{
    public function __construct(
        public string $channelId,
        public int $aclVersion,
        public string $status,
        public int $lastMessageSeq = 0,
        public string $channelMode = DiscussionBindingState::CHANNEL_MODE_NORMAL,
        public ?string $mergedIntoEntityType = null,
        public ?string $mergedIntoEntityId = null,
    ) {
        DiscussionBindingState::assertChannelMode($channelMode);
        if (($channelMode === DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED)
            !== ($mergedIntoEntityType !== null && $mergedIntoEntityId !== null)) {
            throw new DomainProblem(ProblemCategory::Internal, 'messenger.invalid_channel_mode', 'A read_only_merged channel must reference its merge target.');
        }
    }

    public function isReadOnlyMerged(): bool
    {
        return $this->channelMode === DiscussionBindingState::CHANNEL_MODE_READ_ONLY_MERGED;
    }

    /**
     * CF-15: canonical `<domain>.<entity>` reference of the merge target (null for normal channels).
     *
     * @return array{type: string, id: string}|null
     */
    public function mergedInto(): ?array
    {
        if (!$this->isReadOnlyMerged() || $this->mergedIntoEntityType === null || $this->mergedIntoEntityId === null) {
            return null;
        }

        return ['type' => $this->mergedIntoEntityType, 'id' => $this->mergedIntoEntityId];
    }

    public function requireActive(): void
    {
        DiscussionBindingState::assertChannelWritable($this->channelMode);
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
