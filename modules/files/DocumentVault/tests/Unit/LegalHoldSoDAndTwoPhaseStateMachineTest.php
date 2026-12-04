<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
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
        $ks2Envelope = $this->makeEnvelope(
            eventId: '01950000-0000-7000-8000-000000000101',
            eventType: 'core.finance.document_ready.v1',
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
        $consumer->handle($this->makeDelivery('1', $ks2Envelope));

        // Pledge contract (договор залога) -> 10 years
        $pledgeEnvelope = $this->makeEnvelope(
            eventId: '01950000-0000-7000-8000-000000000102',
            eventType: 'core.finance.document_ready.v1',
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
        $consumer->handle($this->makeDelivery('2', $pledgeEnvelope));

        self::assertCount(2, $repo->holds);
        $holds = array_values($repo->holds);
        self::assertSame('402fz_accounting_primary', $holds[0]['hold_category']);
        self::assertSame('2031-12-31T23:59:59+00:00', $holds[0]['retain_until']);
        self::assertSame('402fz_accounting_primary', $holds[1]['hold_category']);
        self::assertSame('2036-12-31T23:59:59+00:00', $holds[1]['retain_until']);
        self::assertSame(['files.legal_hold.placed.v1', 'files.legal_hold.placed.v1'], $repo->outboxEvents);
    }

    public function testPlaceEvaluateBatchAndFourEyesSodReleaseWithReevaluationAndJcsIdempotency(): void
    {
        $repo = new InMemoryHoldAndReevalRepo();
        $jcs = new JcsCanonicalizer();
        $placeAction = new PlaceLegalHoldAction($repo, $jcs);
        $evalQuery = new EvaluateLegalHoldBatchQuery($repo);
        $releaseAction = new ReleaseLegalHoldAction($repo, $jcs);
        $reevalConsumer = new LegalHoldReleasedReevalConsumer($repo);

        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');
        $placerCtx = $this->makeContext(self::PLACER_ID, 'idem-place-0001');

        $retainUntil = $now->modify('+5 years +2 hours');
        $placeDigest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'scope_type' => 'node',
            'scope_id' => self::NODE_ID,
            'hold_category' => '402fz_accounting_primary',
            'legal_basis_code' => 'fz402_art29',
            'reason' => 'Primary accounting contract KS-2 retention under 402-FZ Art. 29.',
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'external_ref' => 'contract-2026-01',
        ]))->value;

        $placeTicket = 'at1:place-ticket-0001';
        $repo->issueTicket(self::ACCOUNT_ID, self::PLACER_ID, 'files.legal_hold.place', $placeDigest, $placeTicket, $now->modify('+5 minutes'));

        $placeInput = new PlaceLegalHoldInput(
            scopeType: 'node',
            scopeId: self::NODE_ID,
            holdCategory: '402fz_accounting_primary',
            legalBasisCode: 'fz402_art29',
            reason: 'Primary accounting contract KS-2 retention under 402-FZ Art. 29.',
            retainUntilIso: $retainUntil->format(DATE_ATOM),
            retentionYears: 5,
            externalRef: 'contract-2026-01',
            confirmationToken: $placeTicket,
        );

        $placed = $placeAction->execute($placeInput, $placerCtx, $now);

        self::assertSame('active', $placed->status);
        self::assertSame('files.legal_hold.placed.v1', $placed->outboxEvent);
        self::assertSame(['files.legal_hold.placed.v1'], $repo->outboxEvents);

        // Idempotent 7d JCS replay with identical payload returns existing hold without writing duplicate hold/outbox
        $replayed = $placeAction->execute($placeInput, $placerCtx, $now->modify('+1 hour'));
        self::assertSame($placed->legalHoldId, $replayed->legalHoldId);
        self::assertCount(1, $repo->holds);
        self::assertSame(['files.legal_hold.placed.v1'], $repo->outboxEvents);

        // Divergent payload with same idempotencyKey -> 409 idempotency_payload_mismatch
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput(
                    scopeType: 'node',
                    scopeId: self::NODE_ID,
                    holdCategory: '402fz_accounting_primary',
                    legalBasisCode: 'fz402_art29',
                    reason: 'Different reason payload using the same idempotency key.',
                    retentionYears: 5,
                    externalRef: 'contract-2026-01',
                    confirmationToken: $placeTicket,
                ),
                $placerCtx,
                $now,
            );
            self::fail('Expected 409 idempotency_payload_mismatch on divergent PlaceLegalHold payload.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('files.idempotency_payload_mismatch', $problem->errorCode);
        }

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

        // Releasing by another actor with dualControlApproverId and reason >= 20 chars + verified ticket succeeds
        $releaserCtx = $this->makeContext(self::RELEASER_ID, 'idem-release-0002');
        $releaseDigest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'hold_id' => $placed->legalHoldId,
            'dual_control_approver_id' => self::APPROVER_ID,
            'release_reason' => 'Statutory 5-year retention period elapsed and verified by compliance.',
        ]))->value;
        $releaseTicket = 'at1:release-ticket-0002';
        $repo->issueTicket(self::ACCOUNT_ID, self::RELEASER_ID, 'files.legal_hold.release', $releaseDigest, $releaseTicket, $now->modify('+5 minutes'));

        $released = $releaseAction->execute(
            new ReleaseLegalHoldInput(
                holdId: $placed->legalHoldId,
                dualControlApproverId: self::APPROVER_ID,
                releaseReason: 'Statutory 5-year retention period elapsed and verified by compliance.',
                confirmationToken: $releaseTicket,
            ),
            $releaserCtx,
            $now,
        );
        self::assertSame('released', $released->status);
        self::assertSame('files.legal_hold.released.v1', $released->outboxEvent);
        self::assertSame(['files.legal_hold.placed.v1', 'files.legal_hold.released.v1'], $repo->outboxEvents);

        // Consumer returns blocked item to pending_eval
        $reevalConsumer->handle($this->makeDelivery('10', $this->makeEnvelope(
            eventId: '01950000-0000-7000-8000-000000000103',
            eventType: 'files.legal_hold.released.v1',
            originScopeType: 'files.legal_hold',
            originScopeId: $placed->legalHoldId,
            actorId: self::RELEASER_ID,
            payload: ['legal_hold_id' => $placed->legalHoldId],
            occurredAt: $now,
        )));

        self::assertSame('pending_eval', $repo->items[self::NODE_ID]['state']);
    }

    public function testNegativeValidationSoDS11FailClosedConfirmationAndAlreadyErasedGuards(): void
    {
        $repo = new InMemoryHoldAndReevalRepo();
        $repo->erasedIds[self::ERASED_NODE_ID] = true;
        $jcs = new JcsCanonicalizer();

        $placeAction = new PlaceLegalHoldAction($repo, $jcs);
        $releaseAction = new ReleaseLegalHoldAction($repo, $jcs);
        $evalQuery = new EvaluateLegalHoldBatchQuery($repo);
        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');
        $placerCtx = $this->makeContext(self::PLACER_ID, 'idem-neg-0003');

        // 0a. Empty licensedAppSlots -> S11 fail-closed 403 insufficient_capability
        $emptySlotsCtx = $this->makeContext(self::PLACER_ID, 'idem-empty-slots', []);
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.', confirmationToken: 'at1:dummy-ticket-01'),
                $emptySlotsCtx,
                $now,
            );
            self::fail('Expected 403 insufficient_capability when licensedAppSlots is empty (S11 fail-closed).');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('files.insufficient_capability', $problem->errorCode);
        }

        // 0b. Missing confirmationToken MUST fail even when idempotencyKey starts with at1: (no bypass)
        $at1IdemCtx = $this->makeContext(self::PLACER_ID, 'at1:fake-idempotency-bypass');
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.'),
                $at1IdemCtx,
                $now,
            );
            self::fail('Expected 428 confirmation_required when confirmationToken is omitted.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('files.confirmation_required', $problem->errorCode);
        }

        // 0c. Unissued/unverified at1: confirmationToken fails closed with 428
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.', confirmationToken: 'at1:unissued-forged-token'),
                $placerCtx,
                $now,
            );
            self::fail('Expected 428 confirmation_required for unverified confirmationToken.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('files.confirmation_required', $problem->errorCode);
        }

        // Helper to issue a matching confirmation ticket for valid-shape tests
        $issuePlaceTicket = function (string $scopeId, string $category, string $basis, string $reason, ?int $years = null) use ($repo, $jcs, $now): string {
            $retainUntil = $category === '402fz_accounting_primary' ? $now->modify(sprintf('+%d years', $years ?? 5)) : null;
            $digest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_ID,
                'scope_type' => 'node',
                'scope_id' => $scopeId,
                'hold_category' => $category,
                'legal_basis_code' => $basis,
                'reason' => $reason,
                'retain_until' => $retainUntil?->format(DATE_ATOM),
                'external_ref' => null,
            ]))->value;
            $token = 'at1:tkt-'.substr($digest, -16);
            $repo->issueTicket(self::ACCOUNT_ID, self::PLACER_ID, 'files.legal_hold.place', $digest, $token, $now->modify('+5 minutes'));

            return $token;
        };

        // 1. Reason < 15 chars -> 422
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Too short', confirmationToken: 'at1:valid-format-0001'),
                $placerCtx,
                $now,
            );
            self::fail('Expected 422 for short placement reason.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // 2. Target already erased -> 410 target_already_erased
        $erasedReason = 'Litigation hold reason >= 15 chars.';
        $erasedTicket = $issuePlaceTicket(self::ERASED_NODE_ID, 'litigation', 'lit_01', $erasedReason);
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::ERASED_NODE_ID, 'litigation', 'lit_01', $erasedReason, confirmationToken: $erasedTicket),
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
                new PlaceLegalHoldInput('node', self::NODE_ID, '402fz_accounting_primary', 'fz402_art29', 'Retention below 5y test reason.', retentionYears: 3, confirmationToken: 'at1:valid-format-0002'),
                $placerCtx,
                $now,
            );
            self::fail('Expected 422 invalid_retention_period.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('files.invalid_retention_period', $problem->errorCode);
        }

        // 4. Unauthorized AppSlot -> 403 insufficient_capability
        $wrongSlotCtx = $this->makeContext(self::PLACER_ID, 'idem-wrong-slot', ['app:crm']);
        try {
            $_ = $placeAction->execute(
                new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', 'Litigation hold reason >= 15 chars.', confirmationToken: 'at1:valid-format-0003'),
                $wrongSlotCtx,
                $now,
            );
            self::fail('Expected 403 insufficient_capability.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('files.insufficient_capability', $problem->errorCode);
        }

        // Place valid hold for SoD release tests
        $validReason = 'Litigation hold reason >= 15 chars.';
        $validTicket = $issuePlaceTicket(self::NODE_ID, 'litigation', 'lit_01', $validReason);
        $placed = $placeAction->execute(
            new PlaceLegalHoldInput('node', self::NODE_ID, 'litigation', 'lit_01', $validReason, confirmationToken: $validTicket),
            $placerCtx,
            $now,
        );

        // 5. Release with reason < 20 chars -> 422
        $releaserCtx = $this->makeContext(self::RELEASER_ID, 'idem-neg-0004');
        try {
            $_ = $releaseAction->execute(
                new ReleaseLegalHoldInput($placed->legalHoldId, self::APPROVER_ID, 'Short reason < 20', confirmationToken: 'at1:valid-format-0004'),
                $releaserCtx,
                $now,
            );
            self::fail('Expected 422 for short release reason.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
        }

        // 6. Release by same actor (actor === placed_by_user_id) -> SoD rejection (403)
        $selfReleaseReason = 'Attempting self-release violates 4-eyes SoD.';
        $selfReleaseDigest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'hold_id' => $placed->legalHoldId,
            'dual_control_approver_id' => self::APPROVER_ID,
            'release_reason' => $selfReleaseReason,
        ]))->value;
        $selfReleaseTicket = 'at1:self-rel-0001';
        $repo->issueTicket(self::ACCOUNT_ID, self::PLACER_ID, 'files.legal_hold.release', $selfReleaseDigest, $selfReleaseTicket, $now->modify('+5 minutes'));
        try {
            $_ = $releaseAction->execute(
                new ReleaseLegalHoldInput($placed->legalHoldId, self::APPROVER_ID, $selfReleaseReason, confirmationToken: $selfReleaseTicket),
                $this->makeContext(self::PLACER_ID, 'idem-self-release'),
                $now,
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

    /**
     * @param list<string> $licensedSlots
     */
    private function makeContext(
        string $actorId,
        string $idempotencyKey,
        array $licensedSlots = ['plan:base', 'addon:compliance_archive'],
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000099'),
            orgScopeLtree: null,
            licensedAppSlots: $licensedSlots,
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000200'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    /** @param array<string, mixed> $payload */
    private function makeEnvelope(
        string $eventId,
        string $eventType,
        string $originScopeType,
        string $originScopeId,
        string $actorId,
        array $payload,
        DateTimeImmutable $occurredAt,
    ): EventEnvelope {
        $jcs = new JcsCanonicalizer();

        return new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            schemaVersion: 1,
            occurredAt: $occurredAt,
            producerCell: 'files',
            routingScope: 'intra_account',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: $originScopeType,
            originScopeId: $originScopeId,
            actorType: 'human',
            actorId: $actorId,
            activeRoleId: '01950000-0000-7000-8000-000000000099',
            orderingKey: $originScopeType.':'.$originScopeId,
            orderingSeq: 1,
            revision: 1,
            payloadSha256: JcsDigest::ofCanonical($jcs->canonicalizeValue($payload))->value,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            causationId: null,
            correlationId: null,
            payload: $payload,
        );
    }

    private function makeDelivery(string $deliveryId, EventEnvelope $envelope): ConsumedDelivery
    {
        $ts = $envelope->occurredAt->format(DATE_ATOM);

        return new ConsumedDelivery(
            deliveryId: $deliveryId,
            deliveryCreatedAtRaw: $ts,
            eventId: $envelope->eventId,
            eventCreatedAtRaw: $ts,
            leaseToken: 'lease-'.$deliveryId,
            workerFencingToken: 1,
            attempts: 1,
            outOfOrderDeferrals: 0,
            envelope: $envelope,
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

    /** @var array<string, array{actor_user_id: string, operation_id: string, payload_digest: string, expires_at: DateTimeImmutable, consumed: bool}> */
    public array $tickets = [];

    /** @var array<string, array{digest: string, response: array<string, mixed>, expires_at: DateTimeImmutable}> */
    public array $idempotency = [];

    /** @var list<string> */
    public array $outboxEvents = [];

    private int $seq = 0;

    public function issueTicket(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $token,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->tickets[$accountId.'|'.hash('sha256', $token)] = [
            'actor_user_id' => strtolower($actorUserId),
            'operation_id' => $operationId,
            'payload_digest' => $payloadDigest,
            'expires_at' => $expiresAt,
            'consumed' => false,
        ];
    }

    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        $key = $accountId.'|'.hash('sha256', $confirmationToken);
        $ticket = $this->tickets[$key] ?? null;
        if ($ticket === null
            || $ticket['consumed']
            || $ticket['actor_user_id'] !== strtolower($actorUserId)
            || $ticket['operation_id'] !== $operationId
            || ! hash_equals($ticket['payload_digest'], $payloadDigest)
            || $ticket['expires_at'] <= $now) {
            return false;
        }

        $this->tickets[$key]['consumed'] = true;

        return true;
    }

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
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $refNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $idemKey = 'place|'.$accountId.'|'.$idempotencyKey;
            $existing = $this->idempotency[$idemKey] ?? null;
            if ($existing !== null && $existing['expires_at'] > $refNow) {
                if (! hash_equals($existing['digest'], $jcsDigest)) {
                    throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409);
                }

                return $existing['response'];
            }
        }

        if ($confirmationToken !== null
            && ! $this->verifyAndConsumeConfirmation(
                $accountId,
                $placedByUserId,
                'files.legal_hold.place',
                (string) $jcsDigest,
                $confirmationToken,
                $refNow,
            )) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428);
        }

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
        $this->outboxEvents[] = 'files.legal_hold.placed.v1';

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->idempotency['place|'.$accountId.'|'.$idempotencyKey] = [
                'digest' => $jcsDigest,
                'response' => $this->holds[$id],
                'expires_at' => $refNow->modify('+7 days'),
            ];
        }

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
                if ($hold['status'] === 'active'
                    && $hold['account_id'] === $accountId
                    && $hold['company_id'] === $companyId
                    && $hold['scope_id'] === $target['target_id']) {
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
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $refNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $idemKey = 'release|'.$accountId.'|'.$idempotencyKey;
            $existing = $this->idempotency[$idemKey] ?? null;
            if ($existing !== null && $existing['expires_at'] > $refNow) {
                if (! hash_equals($existing['digest'], $jcsDigest)) {
                    throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409);
                }

                return $existing['response'];
            }
        }

        if ($confirmationToken !== null
            && ! $this->verifyAndConsumeConfirmation(
                $accountId,
                $releasedByUserId,
                'files.legal_hold.release',
                (string) $jcsDigest,
                $confirmationToken,
                $refNow,
            )) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428);
        }

        $hold = $this->holds[$holdId] ?? throw DocumentVaultProblems::fromCode('legal_hold_not_found', 404);
        if (strcasecmp((string) $hold['placed_by_user_id'], $releasedByUserId) === 0
            || strcasecmp($dualControlApproverId, $releasedByUserId) === 0) {
            throw DocumentVaultProblems::fromCode('sod_violation', 403);
        }

        $this->holds[$holdId]['status'] = 'released';
        $this->holds[$holdId]['released_by_user_id'] = $releasedByUserId;
        $this->holds[$holdId]['dual_control_approver_id'] = $dualControlApproverId;
        $this->holds[$holdId]['release_reason'] = $releaseReason;
        $this->holds[$holdId]['released_at'] = '2026-12-04T07:05:00+00:00';
        $this->outboxEvents[] = 'files.legal_hold.released.v1';

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->idempotency['release|'.$accountId.'|'.$idempotencyKey] = [
                'digest' => $jcsDigest,
                'response' => $this->holds[$holdId],
                'expires_at' => $refNow->modify('+24 hours'),
            ];
        }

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
    public function executePhase1Atomically(string $accountId, string $defaultCompanyId, string $actorUserId, string $orchestratorRunId, ?string $subjectPersonId, array $explicitNodeIds, string $legalBasis, DateTimeImmutable $statutoryDeadlineAt, int $pitrHorizonHours, string $jcsDigest, ?string $idempotencyKey, DateTimeImmutable $now, Closure $enumerateSubjectTargets, Closure $evaluateCompanyHolds): array { return []; }
    public function claimPitrReadyItems(DateTimeImmutable $now, string $pitrOldestRecoverableLsn, int $limit = 100, ?string $accountId = null): array { return []; }
    public function markItemS3Purged(string $accountId, string $itemId, DateTimeImmutable $purgedAt, ?string $claimLeaseToken = null): void {}
    public function releaseItemClaimLease(string $accountId, string $itemId, ?string $claimLeaseToken = null): void {}
    public function persistRkn179Act(string $accountId, array $signedActDocument, array $logExtractJsonb, ?string $erasureJobId = null): string { return '01950000-0000-7000-8000-000000000998'; }
    public function completeJobWithRkn179(string $accountId, string $erasureJobId, array $logExtractJsonb, string $actNodeId, DateTimeImmutable $completedAt): array { return []; }
}
