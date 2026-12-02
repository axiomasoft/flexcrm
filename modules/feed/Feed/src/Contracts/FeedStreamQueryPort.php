<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Contracts;

interface FeedStreamQueryPort
{
    /** @return array<string, mixed> */
    public function page(FeedContext $access, ?string $cursor, int $limit): array;

    /** @return list<array<string, mixed>> */
    public function search(FeedContext $access, string $query, int $limit): array;

    /** @return array<string, mixed>|null */
    public function find(FeedContext $access, string $postId): ?array;

    /**
     * @param list<string> $postIds
     * @return array<string, array<string, mixed>>
     */
    public function batchMeta(FeedContext $access, array $postIds): array;
}
