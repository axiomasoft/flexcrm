<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntitySubscriptions
{
    public function seed(string $company, EntityChannel $channel, array $subscribers): void;

    public function subscribe(string $company, EntityChannel $channel, string $user, string $reason = 'manual'): void;

    public function revoked(string $company, EntityChannel $channel, string $user): bool;

    public function badgeRows(MessengerAccess $access): array;
}
