<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Dtos\ResolvePostSubjectsInput;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQuery;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class ReadFeedAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedStreamQuery $stream,
        private FeedEntitlements $entitlements,
        private ?ResolvePostSubjectsAction $resolveSubjects = null,
    ) {}

    /** @return array<string,mixed> */
    public function handle(FeedAccess $access, ?string $query, ?string $cursor, int $limit): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $result = $this->transaction->run($access->scope, fn (): array => $query === null
            ? $this->stream->page($access, $cursor, $limit)
            : ['items' => $this->stream->search($access, $query, $limit)]);

        // Enrich feed items with owner-verified subjects outside the DB transaction.
        if ($this->resolveSubjects !== null && !empty($result['items'])) {
            $postIds = array_values(array_unique(array_filter(
                array_map(static fn (array $item): ?string => isset($item['post_id']) ? (string) $item['post_id'] : null, $result['items']),
            )));
            if ($postIds !== []) {
                $subjectsByPost = $this->resolveSubjects->handle($access, new ResolvePostSubjectsInput($postIds));
                foreach ($result['items'] as &$item) {
                    $pid = (string) ($item['post_id'] ?? '');
                    $item['subjects'] = $subjectsByPost[$pid] ?? [];
                }
                unset($item);
            }
        }

        return $result;
    }
}
