<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use Illuminate\Database\ConnectionInterface;
use stdClass;

interface SmartProcessEvents
{
    public function publish(ConnectionInterface $db, PreparedAuthorization $auth, string $slug, string $event, stdClass $record, array $metadata = []): void;
}
