<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use Closure;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Domain\Entities\CatalogComponent;
use InvalidArgumentException;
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
 *
 * Host rules stay inside FlexCRM: each candidate carries explicit priority, source, and pool
 * revision (`pool_epoch` + `edition_code`). When a pool reports an unknown or stale version, the
 * contributor re-reads once before failing closed for that pool (leaving any prior direct handler
 * untouched and flagging an unresolved coverage chain when no valid direct basis exists).
 *
 * @phpstan-import-type AccountSeatPoolRecord from SeatPoolRepository
 */
final readonly class FlexCrmTarifflerCoverageContributor implements CoverageContributor
{
    public const int BASE_PLAN_PRIORITY = 100;
    public const int APP_SLOT_PRIORITY = 200;
    public const int ADDON_SLOT_PRIORITY = 300;
    public const int PACK_SLOT_PRIORITY = 350;
    public const string CANDIDATE_SOURCE = 'flexcrm.seat_pool';

    /**
     * @param (Closure(string, string, int): bool)|null $knownPoolVersionCheck
     */
    public function __construct(
        private ?SeatPoolRepository $seatPools = null,
        private ?Closure $knownPoolVersionCheck = null,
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
        $pools = $this->readCanonicalPools($accountId);
        if ($pools === []) {
            return [];
        }

        $needsReread = false;
        foreach ($pools as $slotKey => $pool) {
            if ($this->belongsToAnotherSpace($pool, $policyView->spaceId)) {
                continue;
            }
            if (!$this->isRecognizedPoolVersion($slotKey, $pool)) {
                $needsReread = true;
                break;
            }
        }

        if ($needsReread) {
            $pools = $this->readCanonicalPools($accountId);
        }

        $candidates = [];
        $unresolvedPoolVersion = false;
        foreach ($pools as $slotKey => $pool) {
            if ($this->belongsToAnotherSpace($pool, $policyView->spaceId)) {
                continue;
            }
            if (!$this->isRecognizedPoolVersion($slotKey, $pool)) {
                $unresolvedPoolVersion = true;
                continue;
            }
            if ($pool['pool_state'] === AccountSeatPool::STATE_SUSPENDED_UNPAID) {
                continue;
            }
            if ($pool['purchased_seats'] <= 0 && $pool['grace_excess_seats'] <= 0) {
                continue;
            }

            $priority = self::priorityForSlot($slotKey);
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
                    'source' => self::CANDIDATE_SOURCE,
                    'slot_key' => $slotKey,
                    'edition_code' => $pool['edition_code'],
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

        if ($unresolvedPoolVersion) {
            $policyView->reportUnresolvedCoverageChain();
        }

        return $candidates;
    }

    public static function priorityForSlot(string $slotKey): int
    {
        return match (true) {
            $slotKey === 'plan:base' => self::BASE_PLAN_PRIORITY,
            str_starts_with($slotKey, 'app:') => self::APP_SLOT_PRIORITY,
            str_starts_with($slotKey, 'addon:') => self::ADDON_SLOT_PRIORITY,
            str_starts_with($slotKey, 'pack:') => self::PACK_SLOT_PRIORITY,
            default => throw new InvalidArgumentException(sprintf('Unsupported FlexCRM slot_key "%s".', $slotKey)),
        };
    }

    /**
     * @return array<string, AccountSeatPoolRecord>
     */
    private function readCanonicalPools(string $accountId): array
    {
        if ($this->seatPools === null) {
            return [];
        }

        $pools = $this->seatPools->findAllPoolsForAccount($accountId);
        if ($pools === []) {
            return [];
        }

        uksort(
            $pools,
            static fn (string $a, string $b): int => [
                $a === 'plan:base' ? 0 : 1,
                $a,
            ] <=> [
                $b === 'plan:base' ? 0 : 1,
                $b,
            ],
        );

        return $pools;
    }

    /**
     * @param AccountSeatPoolRecord $pool
     */
    private function belongsToAnotherSpace(array $pool, string $expectedSpaceId): bool
    {
        return $pool['trf_space_id'] !== null && $pool['trf_space_id'] !== $expectedSpaceId;
    }

    /**
     * @param AccountSeatPoolRecord $pool
     */
    private function isRecognizedPoolVersion(string $slotKey, array $pool): bool
    {
        if (preg_match(CatalogComponent::SLOT_KEY_PATTERN, $slotKey) !== 1) {
            return false;
        }
        if (trim($pool['id']) === '' || trim($pool['edition_code']) === '' || $pool['pool_epoch'] < 1) {
            return false;
        }
        if (!in_array($pool['pool_state'], AccountSeatPool::VALID_STATES, true)) {
            return false;
        }
        if ($this->knownPoolVersionCheck !== null && !($this->knownPoolVersionCheck)($slotKey, $pool['edition_code'], $pool['pool_epoch'])) {
            return false;
        }

        return true;
    }
}
