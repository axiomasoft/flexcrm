<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class AcknowledgeAnnouncementAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private AnnouncementTargets $targets,
        private FeedEvents $events,
        private FeedEntitlements $entitlements,
    ) {}

    /** @return array{acknowledged_at:string,newly_acknowledged:bool} */
    public function handle(FeedAccess $access, string $postId): array
    {
        $access->require('soc.post.acknowledge');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        return $this->transaction->run($access->scope, function () use ($access, $postId): array {
            $result = $this->targets->acknowledge($postId, $access->scope->actorId);
            if ($result['newly_acknowledged']) {
                $this->events->acknowledged($access, $postId, $result['acknowledged_at']);
            }

            return $result;
        });
    }
}
