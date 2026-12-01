<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

interface CompanyFeedStorePort
{
    public function driver(): string;

    /** Called inside the verified host publish transaction. */
    public function publish(FeedContext $access, FeedPost $post): string;

    /** @param list<string> $postIds
     * @return array<string, array<string, mixed>> */
    public function readMany(FeedContext $access, array $postIds): array;
}
