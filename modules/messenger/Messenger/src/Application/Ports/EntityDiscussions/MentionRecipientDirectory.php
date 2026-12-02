<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface MentionRecipientDirectory
{
    /** Resolve the user's currently admitted company and role without deriving permissions from the author. */
    public function accessFor(MessengerAccess $author, string $recipient): ?MessengerAccess;
}
