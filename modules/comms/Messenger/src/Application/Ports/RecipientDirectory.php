<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface RecipientDirectory
{
    /** @return list<string> Active companies of this principal, verified within the requesting account. */
    public function companies(MessengerAccess $access, string $recipientId): array;
}
