<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Tests\Unit;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerCoverageContributor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;

/**
 * Unit regression tests for `FlexCrmTarifflerCoverageContributor` (P06):
 * - Explicit priority (`plan:base`=100, `app:*`=200, `addon:*`=300, `pack:*`=350), source, and pool revision.
 * - Deterministic canonical ordering independent of repository return order.
 * - Single read-only re-read on unknown/stale pool versions and fail-closed `unresolvedCoverageChain` when still invalid.
 * - Cross-space isolation (`trf_space_id`), suspended/zero-seat filtering, and non-Flex beneficiary guard.
 * - Pure direct candidate preservation compatible with pre-P06 rollback.
 *
 * @phpstan-import-type AccountSeatPoolRecord from SeatPoolRepository
 */
final class FlexCrmTarifflerCoverageContributorTest extends TestCase
{
    private const string SPACE_ID = '01940000-0000-7000-8000-000000000001';
    private const string OTHER_SPACE_ID = '01940000-0000-7000-8000-000000000099';
    private const string ACCOUNT_ID = '0194f3a0-0606-7000-8000-000000000001';
    private const string ACTOR_ID = '0194f3a0-0606-7000-8000-000000000010';
    private const string BASE_POOL_ID = '0194f3a0-0606-7000-8000-000000000101';
    private const string APP_POOL_ID = '0194f3a0-0606-7000-8000-000000000102';
    private const string SECOND_APP_POOL_ID = '0194f3a0-0606-7000-8000-000000000103';
    private const string ADDON_POOL_ID = '0194f3a0-0606-7000-8000-000000000104';
    private const string PACK_POOL_ID = '0194f3a0-0606-7000-8000-000000000105';

    public function test_emits_base_app_addon_and_pack_candidates_with_priority_source_and_revision(): void
    {
        $repo = $this->repoReturning([
            $this->pool(self::PACK_POOL_ID, 'pack:ai_credits_1m', 'ai_pack_v2', 4, purchased: 1, licensingMode: 'account_flat', seatDependency: 'none'),
            $this->pool(self::ADDON_POOL_ID, 'addon:collab', 'collab_v1', 2, purchased: 1, licensingMode: 'account_flat', seatDependency: 'none'),
            $this->pool(self::SECOND_APP_POOL_ID, 'app:accounting', 'accounting_v3', 5, purchased: 12, licensingMode: 'hybrid_base_plus_seats', seatDependency: 'requires_base_seat'),
            $this->pool(self::APP_POOL_ID, 'app:construction', 'construction_v2', 3, purchased: 5),
            $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 7, purchased: 25, licensingMode: 'per_seat_subset', seatDependency: 'none'),
        ]);

        $evidence = $this->allowEvidence();
        $query = $this->query(serviceContext: 'app:construction');
        $proof = $this->proof($query, [$evidence]);
        $policy = $this->policyView(self::SPACE_ID);

        $contributor = new FlexCrmTarifflerCoverageContributor($repo);
        $candidates = $contributor->candidates($query, $proof, $policy);

        self::assertSame(1, $repo->calls);
        self::assertFalse($policy->hasUnresolvedCoverageChain());
        self::assertCount(5, $candidates);

        // Canonical order: plan:base first, then lexicographical slot_key.
        self::assertSame([
            'modular_slot_pool:plan:base',
            'modular_slot_pool:addon:collab',
            'modular_slot_pool:app:accounting',
            'modular_slot_pool:app:construction',
            'modular_slot_pool:pack:ai_credits_1m',
        ], array_map(static fn (CoverageCandidate $c): string => $c->coverageSelector, $candidates));

        self::assertSame([100, 300, 200, 200, 350], array_map(static fn (CoverageCandidate $c): int => $c->priority, $candidates));
        self::assertSame([1, 1, 1, 2, 1], array_map(static fn (CoverageCandidate $c): int => $c->specificity, $candidates));

        $base = $candidates[0];
        self::assertSame('pool:'.self::BASE_POOL_ID, $base->ruleRef);
        self::assertSame(self::BASE_POOL_ID, $base->assignmentId);
        self::assertSame(self::BASE_POOL_ID.':e7', $base->assignmentRevisionId);
        self::assertSame('standard', $base->planVersionId);
        self::assertSame('flexcrm:seat_pool:'.self::ACCOUNT_ID.':plan:base', $base->scopeRef->namespace.':'.$base->scopeRef->type.':'.$base->scopeRef->externalId);
        self::assertSame(FundingMode::Direct, $base->fundingMode);
        self::assertSame(1, $base->pathLength);
        self::assertNull($base->includedFunding);
        self::assertNull($base->overageFunding);
        self::assertNull($base->payerRef);
        self::assertSame(FlexCrmTarifflerCoverageContributor::CANDIDATE_SOURCE, $base->conditions['source']);
        self::assertSame('plan:base', $base->conditions['slot_key']);
        self::assertSame('standard', $base->conditions['edition_code']);
        self::assertSame(7, $base->conditions['pool_epoch']);
        self::assertSame([$evidence], $base->evidences);

        $construction = $candidates[3];
        self::assertSame(self::APP_POOL_ID.':e3', $construction->assignmentRevisionId);
        self::assertSame('construction_v2', $construction->planVersionId);
        self::assertSame(FlexCrmTarifflerCoverageContributor::CANDIDATE_SOURCE, $construction->conditions['source']);
        self::assertSame(2, $construction->specificity);
    }

    public function test_candidate_output_is_invariant_under_repository_pool_order_permutation(): void
    {
        $base = $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 2, purchased: 10);
        $construction = $this->pool(self::APP_POOL_ID, 'app:construction', 'standard', 3, purchased: 5);
        $accounting = $this->pool(self::SECOND_APP_POOL_ID, 'app:accounting', 'pro', 4, purchased: 3, licensingMode: 'hybrid_base_plus_seats');

        $query = $this->query(serviceContext: 'app:construction');
        $proof = $this->proof($query, [$this->allowEvidence()]);

        $forward = (new FlexCrmTarifflerCoverageContributor($this->repoReturning([$base, $construction, $accounting])))
            ->candidates($query, $proof, $this->policyView(self::SPACE_ID));
        $reversed = (new FlexCrmTarifflerCoverageContributor($this->repoReturning([$accounting, $construction, $base])))
            ->candidates($query, $proof, $this->policyView(self::SPACE_ID));
        $shuffled = (new FlexCrmTarifflerCoverageContributor($this->repoReturning([$construction, $base, $accounting])))
            ->candidates($query, $proof, $this->policyView(self::SPACE_ID));

        self::assertEquals($forward, $reversed);
        self::assertEquals($forward, $shuffled);
    }

    public function test_rereads_once_on_stale_or_unknown_pool_version_and_recovers_when_updated(): void
    {
        $staleRead = [
            $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 2, purchased: 10),
            $this->pool(self::APP_POOL_ID, 'app:construction', 'legacy_unknown_v0', 1, purchased: 5),
        ];
        $freshRead = [
            $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 2, purchased: 10),
            $this->pool(self::APP_POOL_ID, 'app:construction', 'construction_v2', 2, purchased: 5),
        ];

        $repo = $this->repoReturningSequence([$staleRead, $freshRead]);
        $contributor = new FlexCrmTarifflerCoverageContributor(
            seatPools: $repo,
            knownPoolVersionCheck: static fn (string $slotKey, string $editionCode, int $poolEpoch): bool => match ($slotKey) {
                'plan:base' => $editionCode === 'standard' && $poolEpoch >= 1,
                'app:construction' => $editionCode === 'construction_v2' && $poolEpoch >= 2,
                default => false,
            },
        );

        $query = $this->query(serviceContext: 'app:construction');
        $policy = $this->policyView(self::SPACE_ID);
        $candidates = $contributor->candidates($query, $this->proof($query, []), $policy);

        self::assertSame(2, $repo->calls);
        self::assertFalse($policy->hasUnresolvedCoverageChain());
        self::assertCount(2, $candidates);
        self::assertSame('construction_v2', $candidates[1]->planVersionId);
        self::assertSame(self::APP_POOL_ID.':e2', $candidates[1]->assignmentRevisionId);
    }

    public function test_fails_closed_for_still_unknown_pool_version_after_single_reread_and_preserves_valid_pools(): void
    {
        $invalidRead = [
            $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 2, purchased: 10),
            $this->pool(self::APP_POOL_ID, 'app:construction', 'unknown_edition', 1, purchased: 5),
            $this->pool(self::SECOND_APP_POOL_ID, 'conf:warehouse', 'aifina_v1', 1, purchased: 5),
            $this->pool(self::ADDON_POOL_ID, 'addon:collab', 'collab_v1', 0, purchased: 1, licensingMode: 'account_flat', seatDependency: 'none'),
        ];

        $repo = $this->repoReturningSequence([$invalidRead, $invalidRead]);
        $contributor = new FlexCrmTarifflerCoverageContributor(
            seatPools: $repo,
            knownPoolVersionCheck: static fn (string $slotKey, string $editionCode, int $poolEpoch): bool => $editionCode !== 'unknown_edition',
        );

        $query = $this->query(serviceContext: 'app:construction');
        $policy = $this->policyView(self::SPACE_ID);
        $candidates = $contributor->candidates($query, $this->proof($query, []), $policy);

        // Must re-read at most once (no retry loop).
        self::assertSame(2, $repo->calls);
        // Must signal unresolved chain so Tariffler does not silently substitute another basis when no direct rule exists.
        self::assertTrue($policy->hasUnresolvedCoverageChain());
        // Only the valid base pool candidate remains; unknown edition, Aifina `conf:*` code, and epoch=0 pool are dropped.
        self::assertCount(1, $candidates);
        self::assertSame('modular_slot_pool:plan:base', $candidates[0]->coverageSelector);
        self::assertSame(FlexCrmTarifflerCoverageContributor::BASE_PLAN_PRIORITY, $candidates[0]->priority);
    }

    public function test_invalid_pool_state_and_empty_edition_code_trigger_reread_and_fail_closed(): void
    {
        $badPools = [
            $this->pool(self::APP_POOL_ID, 'app:construction', '   ', 2, purchased: 5),
            $this->pool(self::SECOND_APP_POOL_ID, 'app:accounting', 'standard', 2, purchased: 5, state: 'mystery_state'),
        ];

        $repo = $this->repoReturningSequence([$badPools, $badPools]);
        $policy = $this->policyView(self::SPACE_ID);
        $query = $this->query();
        $candidates = (new FlexCrmTarifflerCoverageContributor($repo))->candidates($query, $this->proof($query, []), $policy);

        self::assertSame(2, $repo->calls);
        self::assertTrue($policy->hasUnresolvedCoverageChain());
        self::assertSame([], $candidates);
    }

    public function test_filters_cross_space_suspended_zero_seat_and_non_flex_beneficiaries(): void
    {
        $repo = $this->repoReturning([
            $this->pool(self::BASE_POOL_ID, 'plan:base', 'standard', 2, purchased: 10, spaceId: self::SPACE_ID),
            $this->pool(self::APP_POOL_ID, 'app:construction', 'standard', 2, purchased: 5, spaceId: self::OTHER_SPACE_ID),
            $this->pool(self::SECOND_APP_POOL_ID, 'app:accounting', 'standard', 2, purchased: 5, state: AccountSeatPool::STATE_SUSPENDED_UNPAID),
            $this->pool(self::ADDON_POOL_ID, 'addon:collab', 'collab_v1', 2, purchased: 0, graceExcess: 0, licensingMode: 'account_flat', seatDependency: 'none'),
            $this->pool(self::PACK_POOL_ID, 'pack:ai_credits_1m', 'pack_v1', 2, purchased: 0, graceExcess: 3, state: AccountSeatPool::STATE_GRACE_OVER_QUOTA, licensingMode: 'account_flat', seatDependency: 'none'),
        ]);

        $policy = $this->policyView(self::SPACE_ID);
        $query = $this->query();
        $contributor = new FlexCrmTarifflerCoverageContributor($repo);

        $candidates = $contributor->candidates($query, $this->proof($query, []), $policy);
        self::assertSame(1, $repo->calls);
        self::assertFalse($policy->hasUnresolvedCoverageChain());
        self::assertSame([
            'modular_slot_pool:plan:base',
            'modular_slot_pool:pack:ai_credits_1m',
        ], array_map(static fn (CoverageCandidate $c): string => $c->coverageSelector, $candidates));

        // Non-flex beneficiary and null repository return empty without hitting repository.
        $foreignQuery = new AccessQuery(
            space: new Ref('tariffler', 'space', self::SPACE_ID),
            actor: new Ref('airesto', 'user', self::ACTOR_ID),
            beneficiary: new Ref('airesto', 'venue', self::ACCOUNT_ID),
            featureKey: 'crm.core.enabled',
        );
        self::assertSame([], $contributor->candidates($foreignQuery, $this->proof($foreignQuery, []), $policy));
        self::assertSame(1, $repo->calls);
        self::assertSame([], (new FlexCrmTarifflerCoverageContributor(null))->candidates($query, $this->proof($query, []), $policy));
    }

    public function test_priority_for_slot_rejects_non_flex_or_unknown_slot_keys(): void
    {
        self::assertSame(100, FlexCrmTarifflerCoverageContributor::priorityForSlot('plan:base'));
        self::assertSame(200, FlexCrmTarifflerCoverageContributor::priorityForSlot('app:construction'));
        self::assertSame(300, FlexCrmTarifflerCoverageContributor::priorityForSlot('addon:collab'));
        self::assertSame(350, FlexCrmTarifflerCoverageContributor::priorityForSlot('pack:ai_credits_1m'));

        $this->expectException(InvalidArgumentException::class);
        FlexCrmTarifflerCoverageContributor::priorityForSlot('conf:warehouse');
    }

    /**
     * @param list<AccountSeatPoolRecord> $pools
     * @return SeatPoolRepository&object{calls: int}
     */
    private function repoReturning(array $pools): SeatPoolRepository
    {
        return $this->repoReturningSequence([$pools]);
    }

    /**
     * @param list<list<AccountSeatPoolRecord>> $sequence
     * @return SeatPoolRepository&object{calls: int}
     */
    private function repoReturningSequence(array $sequence): SeatPoolRepository
    {
        return new class($sequence) implements SeatPoolRepository {
            public int $calls = 0;

            /**
             * @param list<list<array{
             *     id: string,
             *     account_id: string,
             *     trf_space_id: ?string,
             *     slot_key: string,
             *     edition_code: string,
             *     licensing_mode: string,
             *     seat_dependency: string,
             *     purchased_seats: int,
             *     min_committed_seats: int,
             *     assigned_seats: int,
             *     grace_excess_seats: int,
             *     pool_state: string,
             *     grace_started_at: ?string,
             *     grace_ends_at: ?string,
             *     pool_epoch: int,
             *     updated_at: string
             * }>> $sequence
             */
            public function __construct(private array $sequence) {}

            public function transaction(callable $callback): mixed
            {
                return $callback();
            }

            public function lockPoolsCanonical(string $accountId, array $slotKeys): array
            {
                return [];
            }

            public function lockAllPoolsForAccountCanonical(string $accountId): array
            {
                return [];
            }

            public function findPool(string $accountId, string $slotKey): ?array
            {
                return null;
            }

            public function findAllPoolsForAccount(string $accountId): array
            {
                $idx = min($this->calls, count($this->sequence) - 1);
                ++$this->calls;
                $map = [];
                foreach ($this->sequence[$idx] as $pool) {
                    $map[$pool['slot_key']] = $pool;
                }

                return $map;
            }

            public function findDueGracePools(string $asOfIso8601, int $limit = 100): array
            {
                return [];
            }

            public function upsertPool(array $pool): void {}

            public function savePoolState(
                string $poolId,
                int $purchasedSeats,
                int $assignedSeats,
                int $graceExcessSeats,
                string $poolState,
                ?string $graceStartedAt,
                ?string $graceEndsAt,
                int $poolEpoch,
            ): array {
                throw new \LogicException('Read-only contributor must never mutate pools.');
            }
        };
    }

    /**
     * @return AccountSeatPoolRecord
     */
    private function pool(
        string $id,
        string $slotKey,
        string $editionCode,
        int $epoch,
        int $purchased,
        int $graceExcess = 0,
        string $state = AccountSeatPool::STATE_ACTIVE,
        string $licensingMode = 'per_seat_subset',
        string $seatDependency = 'requires_base_seat',
        ?string $spaceId = self::SPACE_ID,
    ): array {
        return [
            'id' => $id,
            'account_id' => self::ACCOUNT_ID,
            'trf_space_id' => $spaceId,
            'slot_key' => $slotKey,
            'edition_code' => $editionCode,
            'licensing_mode' => $licensingMode,
            'seat_dependency' => $seatDependency,
            'purchased_seats' => $purchased,
            'min_committed_seats' => 0,
            'assigned_seats' => 0,
            'grace_excess_seats' => $graceExcess,
            'pool_state' => $state,
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => $epoch,
            'updated_at' => '2026-12-25T07:00:00Z',
        ];
    }

    private function query(?string $serviceContext = null): AccessQuery
    {
        return new AccessQuery(
            space: new Ref('tariffler', 'space', self::SPACE_ID),
            actor: new Ref('flexcrm', 'user', self::ACTOR_ID),
            beneficiary: new Ref('flexcrm', 'account', self::ACCOUNT_ID),
            featureKey: 'crm.core.enabled',
            serviceContext: $serviceContext,
        );
    }

    /**
     * @param list<AuthorityEvidence> $evidences
     */
    private function proof(AccessQuery $query, array $evidences): AuthorityProof
    {
        return new AuthorityProof('decide', $query->actor, $query->beneficiary, $query->serviceContext, null, $evidences);
    }

    private function allowEvidence(): AuthorityEvidence
    {
        $now = new DateTimeImmutable('2026-12-25T07:00:00Z');

        return new AuthorityEvidence(
            authorityRef: new Ref('flexcrm', 'authority', 'global_identity'),
            streamScopeRef: new Ref('flexcrm', 'account', self::ACCOUNT_ID),
            subjectScopeRef: new Ref('flexcrm', 'user', self::ACTOR_ID),
            expectedEpoch: 1,
            minimumSourceSeq: 1,
            checkedAt: $now,
            validUntil: $now->modify('+60 seconds'),
            scope: 'decide',
            outcome: EvidenceOutcome::Allow,
            digest: str_repeat('a', 64),
        );
    }

    private function policyView(string $spaceId): PolicyView
    {
        $ref = new ReflectionClass(PolicyView::class);
        /** @var PolicyView $policy */
        $policy = $ref->newInstanceWithoutConstructor();
        $prop = new ReflectionProperty(PolicyView::class, 'spaceId');
        $prop->setValue($policy, $spaceId);

        return $policy;
    }
}
