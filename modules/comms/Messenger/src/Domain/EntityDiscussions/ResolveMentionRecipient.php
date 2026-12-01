<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ResolveMentionRecipient
{
    public function __construct(public MessengerAccess $author, public string $recipient) {}
}
