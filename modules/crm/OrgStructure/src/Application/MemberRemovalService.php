<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application;

use FlexCrm\Modules\OrgStructure\Application\Actions\ReconcileSeatsAction;
use FlexCrm\Modules\OrgStructure\Application\Actions\RemoveMemberAction;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;

final readonly class MemberRemovalService
{
    public function __construct(
        private RemoveMemberAction $removeAction,
        private ReconcileSeatsAction $reconcileAction,
    ) {}

    public static function userStateCacheKey(string $account, string $user): string
    {
        return RemoveMemberAction::userStateCacheKey($account, $user);
    }

    /** @param array<string, mixed> $claims */
    public function remove(OrgActorContext $actor, string $identity, array $claims, string $operation): void
    {
        $this->removeAction->execute($actor, $identity, $claims, $operation);
    }

    /** @return array{frozen: int, unfrozen: int} */
    public function reconcile(OrgActorContext $actor, ?string $limit): array
    {
        return $this->reconcileAction->execute($actor, $limit);
    }
}
