<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Ports\ActivityStream;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedActivityAccess;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Domain\FeedCursor;

final readonly class ReadActivityStreamAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private ActivityStream $activity,
        private FeedActivityAccess $authority,
        private FeedEntitlements $entitlements,
    ) {}

    /** @return array{items:list<array<string,mixed>>,next_cursor:?string} */
    public function handle(FeedAccess $access, ?string $cursor, int $limit): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        $limit = min(max($limit, 1), 100);
        $rows = $this->transaction->run($access->scope, fn (): array => $this->activity->candidates($cursor, $limit + 1));
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $tail = $rows[array_key_last($rows)];
            $next = FeedCursor::encode($tail['occurred_at'], $tail['id']);
        }

        return ['items' => $this->authority->filter($access, $rows), 'next_cursor' => $next];
    }
}
