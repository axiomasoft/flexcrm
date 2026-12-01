<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Ports;

interface DisclosureSanitizer
{
    public function structured(#[\SensitiveParameter] mixed $value): mixed;
}
