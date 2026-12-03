<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Timeline\Ports;

use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use Illuminate\Database\ConnectionInterface;

interface TimelineRelatedRecordsPort
{
    /** @param list<string> $include @return list<TimelineTarget> */
    public function related(ConnectionInterface $db, string $company, TimelineTarget $target, array $include): array;
}
