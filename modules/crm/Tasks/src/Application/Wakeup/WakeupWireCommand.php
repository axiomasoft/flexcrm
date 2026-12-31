<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup;

use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\WireResult;

interface WakeupWireCommand
{
    public function apply(WireCall $call): WireResult;
}
