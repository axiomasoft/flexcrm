<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntityAclAuthority
{
    public function evaluate(MessengerAccess $access, EntityReference $entity, bool $provisioning): EntityAccessDecision;

    /** @param list<EntityReference> $entities @return array<string, bool> Keyed by EntityReference::key(). */
    public function checkBatch(MessengerAccess $access, array $entities): array;
}
