<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireResult;

interface WakeupWireCommand
{
    public function apply(WireCall $call): WireResult;
}
