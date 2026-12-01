<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports;

use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewQuery;
use Illuminate\Database\ConnectionInterface;

interface SmartProcessQueryRepository
{
    public function page(ConnectionInterface $db, string $company, string $entity, SavedViewQuery $query, ?array $trigram): array;
}
