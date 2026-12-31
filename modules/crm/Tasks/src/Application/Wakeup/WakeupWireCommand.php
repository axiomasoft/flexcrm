<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup;

use Flex\Wire\Server\WireCall;
use Flex\Wire\WireResult;

interface WakeupWireCommand
{
    public function apply(WireCall $call): WireResult;
}
