<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntityMessageSearch
{
    public function candidates(MessengerAccess $access, string $query, int $limit): array;

    public function headlines(MessengerAccess $access, string $query, array $approved, int $limit): array;
}
