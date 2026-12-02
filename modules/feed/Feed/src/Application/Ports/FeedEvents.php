<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface FeedEvents
{
    public function published(FeedAccess $access, FeedPost $post): void;

    public function acknowledged(FeedAccess $access, string $postId, string $at): void;

    public function pollVoted(FeedAccess $access, string $pollId, bool $anonymous, bool $thresholdMet, DateTimeImmutable $at): void;

    public function reminderDue(ScopeContext $scope, string $postId, string $recipientId, int $count): void;
}
