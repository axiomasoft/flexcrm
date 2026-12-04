<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldInput;
use FlexCrm\Modules\DocumentVault\Application\Consumers\LegalHoldReleasedReevalConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\StatutoryLegalHoldAutoPlaceConsumer;
use FlexCrm\Modules\DocumentVault\Application\Queries\EvaluateLegalHoldBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\EvaluateLegalHoldBatchQuery;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use PHPUnit\Framework\TestCase;

final class LegalHoldSoDAndTwoPhaseStateMachineTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string PLACER_ID = '01950000-0000-7000-8000-000000000003';
    private const string RELEASER_ID = '01950000-0000-7000-8000-000000000004';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000005';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000010';
    private const string PLEDGE_NODE_ID = '01950000-0000-7000-8000-000000000011';
    private const string ERASED_NODE_ID = '01950000-0000-7000-8000-000000000012';

    public function testStatutoryAutoPlaceConsumerAppliesFiveAndTenYearRetention(): void
    {
        $repo = new InMemoryHoldAndReevalRepo();
        $consumer = new StatutoryLegalHoldAutoPlaceConsumer($repo);
        $occurred = new DateTimeImmutable('2026-06-15T10:00:00+00:00');

        // Standard 402-FZ primary accounting document (КС-2) -> >= 5 years
        $ks2Envelope = new EventEnvelope(
            eventId: '01950000-0000-7000-8000-000000000101',
            eventType: 'core.finance.document_ready.v1',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'crm.document',
            originScopeId: self::NODE_ID,
            actorId: self::PLACER_ID,
            payload: [
                'company_id' => self::COMPANY_ID,
                'node_id' => self::NODE_ID,
                'document_kind' => 'КС-2',
                'tax_date' => '2026-06-15',
                'source_entity_ref' => 'crm.document:'.self::NODE_ID,
            ],
            occurredAt: $occurred,
        );
        $consumer->handle(new ConsumedDelivery(1, $ks2Envelope));

        // Pledge contract (договор залога) -> 10 years
        $pledgeEnvelope = new EventEnvelope(
            eventId: '01950000-0000-7000-8000-000000000102',
            eventType: 'core.finance.document_ready.v1',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'crm.contract',
            originScopeId: self::PLEDGE_NODE_ID,
            actorId: self::PLACER_ID,
            payload: [
                'company_id' => self::COMPANY_ID,
                'node_id' => self::PLEDGE_NODE_ID,
                'document_kind' => 'pledge_contract',
                'tax_date' => '2026-06-15',
                'source_entity_ref' => 'crm.contract:'.self::PLEDGE_NODE_ID,
            ],
            occurredAt: $occurred,
        );
        $consumer->handle(new ConsumedDelivery(2, $pledgeEnvelope));

        self::assertCount(2, $repo->holds);
        $holds = array_values($repo->holds);
        self::assertSame('402fz_accounting_primary', $holds[0]['hold_category']);
        self::assertSame('2031-12-31T23:59:59+00:00', $holds[0]['retain_until']);
        self::assertSame('402fz_accounting_primary', $holds[1]['hold_category']);
        self::assertSame('2036-12-31T23:59:59+00:00', $holds[1]['retain_until']);
    }

    public function testPlaceEvaluateBatchAndFourEyesSodReleaseWithReevaluation(): void
    {
        $repo = new InMemoryHoldAndReevalRepo();
        $placeAction = new PlaceLegalHoldAction($repo);
        $evalQuery = new EvaluateLegalHoldBatchQuery($repo);
        $releaseAction = new ReleaseLegalHoldAction($repo);
        $reevalConsumer = new LegalHoldReleasedReevalConsumer($repo);

        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');
        $placerCtx = $this->makeContext(self::PLACER_ID, 'at1:place-token-0001');

        $placed = $placeAction->execute(
            new PlaceLegalHoldInput(
                scopeType: 'node',
                scopeId: self::NODE_ID,
                holdCategory: '402fz_accounting_primary',
                legalBasisCode: 'fz402_art29',
                reason: 'Primary accounting contract KS-2 retention under 402-FZ Art. 29.',
                retentionYears: 5,
                externalRef: 'contract-2026-01',
            ),
            $placerCtx,
            $now,
        );

        self::assertSame('active', $placed->status);
        self::assertSame('files.legal_hold.placed.v1', $placed->outboxEvent);

        // EvaluateBatch sees held node
        $batch = $evalQuery->execute(
            new EvaluateLegalHoldBatchInput([
                ['target_type' => 'node', 'target_id' => self::NODE_ID],
                ['target_type' => 'node', 'target_id' => self::PLEDGE_NODE_ID],
            ]),
            $placerCtx,
        );
        self::assertSame([self::NODE_ID], $batch->heldTargetIds);

        // Seed a quarantined 152-FZ item blocked by this hold
        $repo->seedBlockedItem($placed->legalHoldId, self::NODE_ID);

        // Releasing by another actor with dualControlApproverId and reason >= 20 chars succeeds
        $releaserCtx = $this->makeContext(self::RELEASER_ID, 'at1:release-token-0002');
        $released = $releaseAction->execute(
            new ReleaseLegalHoldInput(
                holdId: $placed->legalHoldId,
                dualControlApproverId: self::APPROVER_ID,
                releaseReason: 'Statutory 5-year retention period elapsed and verified by compliance.',
            ),
            $releaserCtx,
        );
        self::assertSame('released', $released->status);
        self::assertSame('files.legal_hold.released.v1', $released->outboxEvent);

        // Consumer returns blocked item to pending_eval
        $reevalConsumer->handle(new ConsumedDelivery(10, new EventEnvelope(
            eventId: '01950000-0000-7000-8000-000000000103',
            eventType: 'files.legal_hold.released.v1',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'files.legal_hold',
            originScopeId: $placed->legalHoldId,
            actorId: self::RELEASER_ID,
            payload: ['legal_hold_id' => $placed->legalHoldId],
            occurredAt: $now,
        )));

        self::assertSame('pending_eval', $repo->items[self::NODE_ID]['state']);
    }

    public function testNegativeValidationSoDAndAlreadyErasedGuards(): void
    {
        $repo = new InMemoryHoldAndReevalRepo();
        $repo->erasedIds[self::ERASED_NODE_ID] = true;

        $placeAction = new PlaceLegalHoldAction($repo);
        $releaseAction = new ReleaseLegalHoldAction($repo);
        $evalQuery = new EvaluateLegalHoldBatchQuery($repo);
        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');
        $placerCtx = $this->makeContext(self::PLACER_ID, 'at1:place-token-0003');

        // 1. Reason < 15 chars -> 422
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Too short'),
                $placerCtx,
                $now,
            );
            self::fail('Expected 422 for short placement reason.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // 2. Target already erased -> 410 target_already_erased
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::ERASED_NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.'),
                $placerCtx,
                $now,
            );
            self::fail('Expected 410 target_already_erased.');
        } catch (DomainProblem $problem) {
            self::assertSame(410, $problem->httpStatus());
            self::assertSame('files.target_already_erased', $problem->errorCode);
        }

        // 3. Invalid retention period (< 5y for 402-FZ) -> 422
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, '402fz_accounting_primary', 'fz402_art29', 'Retention below 5y test reason.', retentionYears: 3),
                $placerCtx,
                $now,
            );
            self::fail('Expected 422 invalid_retention_period.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('files.invalid_retention_period', $problem->errorCode);
        }

        // 4. Insufficient capability -> 403
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.', hasComplianceCapability: false),
                $placerCtx,
                $now,
            );
            self::fail('Expected 403 insufficient_capability.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('files.insufficient_capability', $problem->errorCode);
        }

        // Place valid hold for SoD release tests
        $placed = $placeAction->execute(
            new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.'),
            $placerCtx,
            $now,
        );

        // 5. Release with reason < 20 chars -> 422
        $releaserCtx = $this->makeContext(self::RELEASER_ID, 'at1:release-token-0004');
        try {
            $_ = $releaseAction->execute(
                new ReleaseLegalHoldInput($placed->legalHoldId, self::APPROVER_ID, 'Short reason < 20'),
                $releaserCtx,
            );
            self::fail('Expected 422 for short release reason.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // 6. Release by same actor (actor === placed_by_user_id) -> SoD rejection (403)
        try {
            $_ = $releaseAction->execute(
                new ReleaseLegalHoldInput($placed->legalHoldId, self::APPROVER_ID, 'Attempting self-release violates 4-eyes SoD.'),
                $placerCtx,
            );
            self::fail('Expected SoD rejection when actor === placed_by_user_id.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('files.sod_violation', $problem->errorCode);
        }

        // 7. Batch limit > 500 -> 400 batch_limit_exceeded
        $tooMany = [];
        for ($i = 1; $i <= 501; ++$i) {
            $tooMany[] = ['target_type' => 'node', 'target_id' => sprintf('01950000-0000-7000-8000-%012x', $i)];
        }
        try {
            $_ = $evalQuery->execute(new EvaluateLegalHoldBatchInput($tooMany), $placerCtx);
            self::fail('Expected 400 batch_limit_exceeded.');
        } catch (DomainProblem $problem) {
            self::assertSame(400, $problem->httpStatus());
            self::assertSame('files.batch_limit_exceeded', $problem->errorCode);
        }
    }

    private function makeContext(string $actorId, string $idempotencyKey): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000099'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'addon:compliance_archive'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000200'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

final class InMemoryHoldAndReevalRepo implements LegalHoldRepository, ErasureJobRepository
{
    /** @var array<string, array<string, mixed>> */
    public array $holds = [];

    /** @var array<string, true> */
    public array $erasedIds = [];

    /** @var array<string, array<string, mixed>> */
    public array $items = [];

    private int $seq = 0;

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
        return false;
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        return '01950000-0000-7000-8000-000000000999';
    }

    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
    ): array {
        if (isset($this->erasedIds[$scopeId])) {
            throw DocumentVaultProblems::fromCode('target_already_erased', 410);
        }
        $id = sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $this->holds[$id] = [
            'id' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'hold_category' => $holdCategory,
            'legal_basis_code' => $legalBasisCode,
            'reason' => $reason,
            'external_ref' => $externalRef,
            'status' => 'active',
            'placed_by_user_id' => $placedByUserId,
            'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ];

        return $this->holds[$id];
    }

    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        $out = [];
        foreach ($targets as $target) {
            $key = $target['target_type'].':'.$target['target_id'];
            $holdIds = [];
            $cats = [];
            foreach ($this->holds as $hold) {
                if ($hold['status'] === 'active' && $hold['scope_id'] === $target['target_id']) {
                    $holdIds[] = $hold['id'];
                    $cats[] = $hold['hold_category'];
                }
            }
            $out[$key] = [
                'held' => $holdIds !== [],
                'hold_ids' => $holdIds,
                'hold_categories' => $cats,
                'max_retain_until' => null,
            ];
        }

        return $out;
    }

    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array
    {
        return $this->holds[$holdId] ?? null;
    }

    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
    ): array {
        $this->holds[$holdId]['status'] = 'released';
        $this->holds[$holdId]['released_by_user_id'] = $releasedByUserId;
        $this->holds[$holdId]['dual_control_approver_id'] = $dualControlApproverId;
        $this->holds[$holdId]['release_reason'] = $releaseReason;
        $this->holds[$holdId]['released_at'] = '2026-12-04T07:05:00+00:00';

        return $this->holds[$holdId];
    }

    public function seedBlockedItem(string $holdId, string $targetId): void
    {
        $this->items[$targetId] = [
            'target_id' => $targetId,
            'state' => 'blocked_by_legal_hold',
            'blocking_hold_ids' => [$holdId],
        ];
    }

    public function requeueBlockedItemsOnHoldReleased(string $accountId, string $holdId): int
    {
        $count = 0;
        foreach ($this->items as $id => $item) {
            if ($item['state'] === 'blocked_by_legal_hold' && in_array($holdId, $item['blocking_hold_ids'], true)) {
                $remaining = array_values(array_diff($item['blocking_hold_ids'], [$holdId]));
                if ($remaining === []) {
                    $this->items[$id]['state'] = 'pending_eval';
                    $this->items[$id]['blocking_hold_ids'] = [];
                    ++$count;
                }
            }
        }

        return $count;
    }

    public function findSubjectTargets(string $accountId, string $subjectPersonId): array { return []; }
    public function findByOrchestratorRunId(string $accountId, string $orchestratorRunId): ?array { return null; }
    public function findById(string $accountId, string $erasureJobId): ?array { return null; }
    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool { return false; }
    public function createJobWithItems(array $jobData, array $items): array { return $jobData; }
    public function shredPhase1InTransaction(string $accountId, string $erasureJobId, array $shredTargets, array $blockedItems, ?DateTimeImmutable $pitrSafeAfter): array { return []; }
    public function claimPitrReadyItems(DateTimeImmutable $now, string $pitrOldestRecoverableLsn, int $limit = 100): array { return []; }
    public function markItemS3Purged(string $accountId, string $itemId, DateTimeImmutable $purgedAt): void {}
    public function completeJobWithRkn179(string $accountId, string $erasureJobId, array $logExtractJsonb, string $actNodeId, DateTimeImmutable $completedAt): array { return []; }
}
