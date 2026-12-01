<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Activity\Ports;

use FlexCrm\Modules\Crm\Domain\Activity\ActivityInput;
use Illuminate\Database\ConnectionInterface;

interface ActivityRepository
{
    /** @return array{id: string, created: bool} */
    public function create(ConnectionInterface $db, string $company, string $owner, ?string $department, ActivityInput $activity): array;
}
