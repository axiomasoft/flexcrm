<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Ports;

interface ChannelVersions
{
    public function current(string $space, string $channel, bool $lock = false): ?int;
}
