<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;

/**
 * Live Tariffler SPI `CoverageContributor` mapping modular v2 slot pools (`plan:base`, `app:*`,
 * `addon:*`, `pack:*`) into read-only `CoverageCandidate` entries without side effects (`ADR-N20`).
 */
final readonly class FlexCrmTarifflerCoverageContributor implements CoverageContributor
{
    public const int BASE_PLAN_PRIORITY = 100;
    public const int APP_SLOT_PRIORITY = 200;

    public function __construct(
        private ?SeatPoolRepository $seatPools = null,
    ) {}

    /**
     * @return list<CoverageCandidate>
     */
    public function candidates(AccessQuery $query, AuthorityProof $proof, PolicyView $policyView): array
    {
        if ($this->seatPools === null || $query->beneficiary->namespace !== 'flexcrm' || $query->beneficiary->type !== 'account') {
            return [];
        }

        $accountId = $query->beneficiary->externalId;
        $pools = $this->seatPools->findAllPoolsForAccount($accountId);
        if ($pools === []) {
            return [];
        }

        $candidates = [];
        foreach ($pools as $slotKey => $pool) {
            if ($pool['pool_state'] === AccountSeatPool::STATE_SUSPENDED_UNPAID) {
                continue;
            }
            if ($pool['purchased_seats'] <= 0 && $pool['grace_excess_seats'] <= 0) {
                continue;
            }

            $priority = $slotKey === 'plan:base' ? self::BASE_PLAN_PRIORITY : self::APP_SLOT_PRIORITY;
            $specificity = $query->serviceContext !== null && $query->serviceContext === $slotKey ? 2 : 1;

            $candidates[] = new CoverageCandidate(
                ruleRef: 'pool:'.$pool['id'],
                assignmentId: $pool['id'],
                assignmentRevisionId: $pool['id'].':e'.$pool['pool_epoch'],
                planVersionId: $pool['edition_code'],
                coverageSelector: 'modular_slot_pool:'.$slotKey,
                scopeRef: new Ref('flexcrm', 'seat_pool', $accountId.':'.$slotKey),
                priority: $priority,
                pathLength: 1,
                specificity: $specificity,
                fundingMode: FundingMode::Direct,
                conditions: [
                    'slot_key' => $slotKey,
                    'licensing_mode' => $pool['licensing_mode'],
                    'seat_dependency' => $pool['seat_dependency'],
                    'pool_state' => $pool['pool_state'],
                    'purchased_seats' => $pool['purchased_seats'],
                    'grace_excess_seats' => $pool['grace_excess_seats'],
                    'pool_epoch' => $pool['pool_epoch'],
                ],
                evidences: $proof->evidences,
            );
        }

        return $candidates;
    }
}
