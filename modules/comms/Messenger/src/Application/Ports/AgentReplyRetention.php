<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use DateTimeInterface;

interface AgentReplyRetention
{
    public function deleteChanges(string $space, DateTimeInterface $cutoff, int $limit): int;

    public function deleteSlots(string $space, DateTimeInterface $cutoff, int $limit): int;
}
