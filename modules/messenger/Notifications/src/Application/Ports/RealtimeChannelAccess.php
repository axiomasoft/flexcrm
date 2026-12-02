<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;

interface RealtimeChannelAccess
{
    /** @param array{account: string, type: string, id: string, version: ?int, presence: bool} $channel */
    public function allows(RealtimePrincipal $principal, array $channel): bool;
}
