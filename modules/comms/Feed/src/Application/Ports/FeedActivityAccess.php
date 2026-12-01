<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexCrm\Modules\Feed\Domain\FeedAccess;

interface FeedActivityAccess
{
    /** @param list<array<string,mixed>> $entries
     * @return list<array<string,mixed>> */
    public function filter(FeedAccess $access, array $entries): array;
}
