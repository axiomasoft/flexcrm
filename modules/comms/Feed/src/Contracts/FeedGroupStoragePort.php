<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

interface FeedGroupStoragePort
{
    /** Consumes the verified exact quota atomically with the group write. */
    public function create(FeedContext $access, string $groupId, string $name, ?string $limit): void;
}
