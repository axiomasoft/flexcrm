<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntityDiscussionEvents
{
    public function enqueue(MessengerAccess $access, string $event, string $stream, int $sequence, array $payload): void;
}
