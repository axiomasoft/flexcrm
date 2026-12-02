<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface MentionNotifications
{
    public function notify(MessengerAccess $author, string $recipient, string $messageId, string $event): void;
}
