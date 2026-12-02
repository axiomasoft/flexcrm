<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

interface EntityAclCache
{
    /** @return ?array{int, int} */
    public function epochs(MessengerAccess $access, EntityReference $entity): ?array;

    public function decision(MessengerAccess $access, EntityReference $entity, int $userEpoch, int $entityEpoch, int $version): ?bool;

    public function storeDecision(MessengerAccess $access, EntityReference $entity, int $userEpoch, int $entityEpoch, int $version, bool $allowed): void;

    public function rotate(MessengerAccess $access, EntityReference $entity, int $version): void;

    /** @return array<string, int> */
    public function visibleChannels(MessengerAccess $access): array;

    /** @param array<string, int> $channels */
    public function storeVisibleChannels(MessengerAccess $access, int $userEpoch, array $channels): void;

    public function userEpoch(MessengerAccess $access): ?int;
}
