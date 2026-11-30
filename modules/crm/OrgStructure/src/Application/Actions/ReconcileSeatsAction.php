<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;

final readonly class ReconcileSeatsAction
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private OrgMemberRepositoryPort $members,
        private ?OrgCachePort $cache = null,
    ) {}

    public static function lockKey(string $account): string
    {
        return 'org:member-removal:'.$account;
    }

    /** @return array{frozen: int, unfrozen: int} */
    public function execute(OrgActorContext $actor, ?string $limit): array
    {
        if (!$this->transactions->acquireAdvisoryXactLock(self::lockKey($actor->accountId))) {
            throw new HttpProblemException('command_in_progress', 409, true);
        }

        $result = $this->members->reconcileSeats($limit);
        $this->invalidateAfterCommit($actor->accountId, $result['affected_user_ids']);

        return ['frozen' => $result['frozen'], 'unfrozen' => $result['unfrozen']];
    }

    public function exchange(string $account, string $freeze, string $activate): int
    {
        if ($freeze === $activate || !OrgIdentifier::isUuidV7($freeze) || !OrgIdentifier::isUuidV7($activate)) {
            throw new HttpProblemException('validation_failed', 422);
        }

        return $this->transactions->run(function () use ($account, $freeze, $activate): int {
            $scope = $this->transactions->scope();
            if ($scope->accountId !== $account
                || !in_array($scope->scopeMode, [ScopeMode::Scoped, ScopeMode::HoldingAll], true)
                || $scope->activeRoleSlug !== 'company_owner') {
                throw new HttpProblemException('tenant_scope_mismatch', 403);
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
