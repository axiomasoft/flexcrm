<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;

interface EntityChannelRepository
{
    public function find(string $company, EntityReference $entity, bool $lockForShare = false): ?EntityChannel;

    /** @param list<EntityReference> $entities @return array<string, bool> */
    public function existsBatch(string $company, array $entities): array;

    public function lockProvisioning(string $company, EntityReference $entity): void;

    public function create(string $company, EntityReference $entity, string $channelId): EntityChannel;

    public function rotate(string $company, EntityReference $entity, string $user, int $expectedVersion): ?int;

    public function recordMessage(string $company, EntityReference $entity, EntityChannel $channel, array $message): bool;

    /**
     * CF-15: switches the source channel to `read_only_merged` pointing at the canonical merge target. Messages stay
     * in the source channel (no history transfer). Idempotent; returns null when the source has no channel.
     */
    public function markReadOnlyMerged(string $company, EntityReference $source, string $targetTypeKey, string $targetId): ?EntityChannel;
}
