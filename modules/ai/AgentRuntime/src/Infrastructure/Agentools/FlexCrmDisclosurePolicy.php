<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools;

use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Security\{DisclosureMode, DisclosurePolicy};

final class FlexCrmDisclosurePolicy
{
    public function buffered(Ref $ref, int $maxBytes): DisclosurePolicy
    {
        return new DisclosurePolicy($ref, 'flexcrm-v1', DisclosureMode::Buffered, true, $maxBytes);
    }
}
