<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface ReminderWakeupPort
{
    public function schedule(FeedAccess $access, string $postId, int $count, string $operationId, DateTimeImmutable $dueAt): bool;
}
