<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface MentionFanOutQueue
{
    public function dispatch(MessengerAccess $author, EntityReference $entity, int $version, array $message): void;
}
