<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OrgMemberRepository
{
    public function preview(string $company, string $user, bool $lock = false): array;

    public function closeCompany(\FlexChassis\Kernel\Scope\ScopeContext $scope, string $user, int $epoch, string $operation): array;

    /**
     * Executes atomic member removal via SECURITY DEFINER helper.
     *
     * @return array{removed: bool, revocation_epoch: int, seat_allocation_ref: ?string}
     */
    public function removeMember(string $companyId, string $userId): array;

    /**
     * Reconciles active seats against exact decimal limit (or null for unlimited).
     *
     * @return array{frozen: int, unfrozen: int, affected_user_ids: list<string>}
     */
    public function reconcileSeats(?string $limit): array;

    public function exchangeSeats(string $freezeUserId, string $activateUserId): int;

    public function findUserLocale(string $userId): ?string;
}
