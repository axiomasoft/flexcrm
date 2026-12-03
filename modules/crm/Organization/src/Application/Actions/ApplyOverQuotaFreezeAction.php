<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Organization\Application\Ports\OrgCachePort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\OverQuotaFreezeRepositoryPort;
use FlexCrm\Modules\Organization\Contracts\HttpProblemException;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use InvalidArgumentException;

final readonly class ApplyOverQuotaFreezeAction
{
    public function __construct(
        private OrgTransactionPort $transactions,
        private OverQuotaFreezeRepositoryPort $freezeRepo,
        private ?OrgCachePort $cache = null,
    ) {}

    /**
     * @param  list<string>  $administratorIds
     * @param  list<string>  $disabledModules
     * @return array{companies: int, seats: int, modules: int}
     */
    public function execute(
        string $account,
        int $policyEpoch,
        DateTimeImmutable $graceUntil,
        DateTimeImmutable $now,
        ?string $companyLimit,
        ?string $seatLimit,
        array $administratorIds,
        array $disabledModules,
    ): array {
        if ($now < $graceUntil) {
            return ['companies' => 0, 'seats' => 0, 'modules' => 0];
        }
        foreach ([$companyLimit, $seatLimit] as $limit) {
            if ($limit !== null && preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1) {
                throw new InvalidArgumentException('Freeze limits must be exact non-negative integers.');
            }
        }
        foreach ($administratorIds as $id) {
            if (!is_string($id) || !OrgIdentifier::isUuidV7($id)) {
                throw new InvalidArgumentException('Invalid administrator identity.');
            }
        }
        foreach ($disabledModules as $module) {
            if (!is_string($module) || preg_match('/\A[a-z0-9_.-]+\/[a-z0-9_.-]+\z/', $module) !== 1 || strlen($module) > 160) {
                throw new InvalidArgumentException('Invalid disabled module name.');
            }
        }

        return $this->transactions->run(function () use (
            $account, $policyEpoch, $companyLimit, $seatLimit, $administratorIds, $disabledModules,
        ): array {
            $scope = $this->transactions->scope();
            if ($scope->accountId !== $account || $scope->scopeMode !== ScopeMode::HoldingAll) {
                throw new HttpProblemException('tenant_scope_mismatch', 403);
            }
            $this->freezeRepo->assertWorkerRole();
            if (!$this->transactions->acquireAdvisoryXactLock(ReconcileSeatsAction::lockKey($account))) {
                throw new HttpProblemException('command_in_progress', 409, true);
            }

            $currentEpoch = $this->freezeRepo->lockCurrentPolicyEpoch($account);
            if ($currentEpoch === null || $currentEpoch !== $policyEpoch || $policyEpoch < 1) {
                throw new HttpProblemException('entitlement_snapshot_stale', 503, true);
            }

            $companies = $companyLimit === null ? 0 : $this->freezeRepo->freezeCompanies($companyLimit);
            $frozenUserIds = $seatLimit === null ? [] : $this->freezeRepo->freezeSeats($seatLimit, $administratorIds);
            $modules = $this->freezeRepo->freezeModules($disabledModules);

            if ($frozenUserIds !== [] && $this->cache !== null) {
                $this->transactions->afterCommit(function () use ($account, $frozenUserIds): void {
                    foreach ($frozenUserIds as $userId) {
                        $this->cache->forgetSafely(RemoveMemberAction::userStateCacheKey($account, $userId));
                    }
                });
            }

            return [
                'companies' => $companies,
                'seats' => count($frozenUserIds),
                'modules' => $modules,
            ];
        });
    }
}
