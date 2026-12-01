<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntityCapabilityVerifier
{
    public function allows(string $token, MessengerAccess $access, EntityReference $entity, int $userEpoch, int $aclVersion): bool;
}
