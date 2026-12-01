<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class ReadFeedAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private FeedStreamQueryPort $stream,
        private FeedEntitlements $entitlements,
    ) {}

    /** @return array<string,mixed> */
    public function handle(FeedAccess $access, ?string $query, ?string $cursor, int $limit): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        return $this->transaction->run($access->scope, fn (): array => $query === null
            ? $this->stream->page($access, $cursor, $limit)
            : ['items' => $this->stream->search($access, $query, $limit)]);
    }
}
