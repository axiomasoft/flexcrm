<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain;

enum Integrity: int
{
    case System = 0;
    case DirectUser = 1;
    case InternalContent = 2;
    case ExternalUntrusted = 3;
}
