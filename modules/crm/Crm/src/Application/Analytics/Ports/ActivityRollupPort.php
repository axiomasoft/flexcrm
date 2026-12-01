<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Analytics\Ports;

use FlexCrm\Modules\Crm\Domain\Timeline\TimelineTarget;
use Illuminate\Database\ConnectionInterface;

interface ActivityRollupPort
{
    /** @param list<TimelineTarget> $targets */
    public function refreshTargets(ConnectionInterface $db, string $company, array $targets): void;
}
