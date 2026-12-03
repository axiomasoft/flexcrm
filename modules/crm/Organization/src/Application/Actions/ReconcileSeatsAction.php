<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;

final readonly class ReconcileSeatsAction
{
    public function __construct(
        private OrgTransaction $transactions,
        private OrgMemberRepository $members,
        private ?OrgCache $cache = null,
    ) {}

    public static function lockKey(string $account): string
    {
        return 'org:member-removal:'.$account;
    }

    /** @return array{frozen: int, unfrozen: int} */
    public function execute(OrgActorContext $actor, ?string $limit): array
    {
        if (!$this->transactions->acquireAdvisoryXactLock(self::lockKey($actor->accountId))) {
            throw OrganizationProblems::fromCode('command_in_progress', 409, true);
        }

        $result = $this->members->reconcileSeats($limit);
        $this->invalidateAfterCommit($actor->accountId, $result['affected_user_ids']);

        return ['frozen' => $result['frozen'], 'unfrozen' => $result['unfrozen']];
    }

    public function exchange(string $account, string $freeze, string $activate): int
    {
        if ($freeze === $activate || !OrgIdentifier::isUuidV7($freeze) || !OrgIdentifier::isUuidV7($activate)) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }

        return $this->transactions->run(function () use ($account, $freeze, $activate): int {
            $scope = $this->transactions->scope();
            if ($scope->accountId !== $account
                || !in_array($scope->scopeMode, [ScopeMode::Scoped, ScopeMode::HoldingAll], true)
                || $scope->activeRoleSlug !== 'company_owner') {
                throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
            }

            $changed = $this->members->exchangeSeats($freeze, $activate);
            if ($changed > 0) {
                $this->invalidateAfterCommit($account, [$freeze, $activate]);
            }

            return $changed;
        });
    }

    /** @param list<string> $userIds */
    private function invalidateAfterCommit(string $accountId, array $userIds): void
    {
        if ($userIds === [] || $this->cache === null) {
            return;
        }

        $this->transactions->afterCommit(function () use ($accountId, $userIds): void {
            foreach ($userIds as $userId) {
                $this->cache->forgetSafely(RemoveMemberAction::userStateCacheKey($accountId, $userId));
            }
        });
    }
}
