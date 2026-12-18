<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

use FlexCrm\Modules\Feed\Application\Dto\{EnsureProjectFeedGroupInput, EnsureProjectFeedGroupOutput};
use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface FeedGroupStorage
{
    public function ensureProject(FeedAccess $access, EnsureProjectFeedGroupInput $input, ?string $limit): EnsureProjectFeedGroupOutput;

    /** Consumes the verified exact quota atomically with the group write. */
    public function create(FeedContext $access, string $groupId, string $name, ?string $limit): void;

    /** @return list<array{group_id: string, name: string, member_count: int}> */
    public function list(FeedContext $access, ?string $cursor, int $limit): array;

    public function manageMember(FeedContext $access, string $groupId, string $memberUserId, string $action): string;
}
