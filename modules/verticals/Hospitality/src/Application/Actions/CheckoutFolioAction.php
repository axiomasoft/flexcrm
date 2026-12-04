<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Application\Services\HospitalityFinanceDocumentMapper;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use JsonException;

final readonly class CheckoutFolioInput
{
    public function __construct(
        #[FromRoute('folioId')]
        public string $folioId,
        public ?int $paidMinor = null,
        public string $counterpartyInn = HospitalityFinanceDocumentMapper::DEFAULT_INDIVIDUAL_GUEST_INN,
        public ?string $counterpartyKpp = null,
    ) {}
}

final readonly class CheckoutFolioOutput
{
    public function __construct(
        public string $folioId,
        public string $reservationId,
        public string $folioStatus,
        public string $reservationStatus,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $financeOperationId,
        public string $financeEventId,
        public string $financeEventType,
    ) {}
}

#[Operation(
    id: 'hospitality.folios.checkout',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Close guest folio, check out reservation, mark room dirty, and emit core.finance.document_ready.v1',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/hospitality/folios/{folioId}/checkout')]
#[ExposeMcp(
    name: 'hospitality_checkout_folio',
    description: 'Check out guest folio and publish core.finance.document_ready.v1 (requires ConfirmationGate at1: ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: false,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.folios.checkout', resourceParam: 'folioId', entityType: 'hospitality.folio')]
final readonly class CheckoutFolioAction
{
    /**
     * @param ?Closure(EventEnvelope): void $outboxWriter Transactional Tx1 Outbox writer
     * @param ?Closure(FinanceDocumentReadyV1, DateTimeImmutable, string, string, string): EventEnvelope $financePublisher
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private FolioRepository $folios,
        private ReservationRepository $reservations,
        private HospitalityFinanceDocumentMapper $mapper = new HospitalityFinanceDocumentMapper(),
        private ?Closure $outboxWriter = null,
        private ?Closure $financePublisher = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(CheckoutFolioInput $in, OperationContext $ctx): CheckoutFolioOutput
    {
        if ($this->financePublisher === null && $this->outboxWriter === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.finance_outbox_unconfigured',
                detail: 'CheckoutFolioAction requires a finance publisher or transactional outbox writer to emit core.finance.document_ready.v1.',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Checking out a folio requires an active company context.',
        );

        $folio = $this->folios->findById($companyId, $in->folioId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.folio_not_found',
                detail: sprintf('Folio "%s" was not found.', $in->folioId),
            );

        if ($folio->status !== 'open') {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.folio_not_open',
                detail: sprintf('Folio "%s" is already in status "%s".', $folio->folioNumber, $folio->status),
                httpStatusOverride: 409,
            );
        }

        $reservation = $this->reservations->findById($companyId, $folio->reservationId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.reservation_not_found',
                detail: sprintf('Reservation "%s" for folio "%s" was not found.', $folio->reservationId, $folio->folioNumber),
            );

        if (! $reservation->status->canCheckOut() && $reservation->status !== ReservationStatus::Confirmed) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.invalid_reservation_state',
                detail: sprintf('Cannot check out reservation in status "%s".', $reservation->status->value),
                httpStatusOverride: 409,
            );
        }

        $charges = $this->folios->listCharges($companyId, $folio->id);
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $financeOperationId = $ctx->operationId->value;
        $idempotencyKey = $ctx->idempotencyKey ?? ('checkout:'.$folio->id.':'.$financeOperationId);

        $closedFolio = $this->folios->saveFolio($folio->close($financeOperationId, $now, $in->paidMinor));
        $checkedOutReservation = $this->reservations->save($reservation->withStatus(ReservationStatus::CheckedOut, $now));

        if ($checkedOutReservation->roomId !== null) {
            $this->reservations->updateRoomHousekeeping($companyId, $checkedOutReservation->roomId, HousekeepingStatus::Dirty);
        }

        $document = $this->mapper->mapToFinanceDocumentReadyV1(
            folio: $closedFolio,
            reservation: $checkedOutReservation,
            charges: $charges,
            operationId: $financeOperationId,
            idempotencyKey: $idempotencyKey,
            documentDate: $now,
            counterpartyInn: $in->counterpartyInn,
            counterpartyKpp: $in->counterpartyKpp,
        );

        $activeRoleId = $ctx->activeRoleId?->value ?? $ctx->actorUserId->value;
        $envelope = $this->publishFinanceDocument(
            document: $document,
            occurredAt: $now,
            actorId: $ctx->actorUserId->value,
            activeRoleId: $activeRoleId,
            traceparent: $ctx->traceparent,
        );

        return new CheckoutFolioOutput(
            folioId: $closedFolio->id,
            reservationId: $checkedOutReservation->id,
            folioStatus: $closedFolio->status,
            reservationStatus: $checkedOutReservation->status->value,
            totalNetMinor: $closedFolio->totalNetMinor,
            totalVatMinor: $closedFolio->totalVatMinor,
            totalGrossMinor: $closedFolio->totalGrossMinor,
            financeOperationId: $financeOperationId,
            financeEventId: $envelope->eventId,
            financeEventType: $envelope->eventType,
        );
    }

    private function publishFinanceDocument(
        FinanceDocumentReadyV1 $document,
        DateTimeImmutable $occurredAt,
        string $actorId,
        string $activeRoleId,
        string $traceparent,
    ): EventEnvelope {
        if ($this->financePublisher !== null) {
            return ($this->financePublisher)($document, $occurredAt, $actorId, $activeRoleId, $traceparent);
        }

        try {
            $unsignedJson = $this->canonicalizer->canonicalizeValue($document->toUnsignedDocumentArray(), true);
            $docSha256 = hash('sha256', $unsignedJson);
            $signedDoc = $document->withDocumentJcsSha256($docSha256);
            $payload = $signedDoc->toPayloadArray();
            $canonicalPayloadJson = $this->canonicalizer->canonicalizeValue($payload, true);
        } catch (JsonException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_canonical_json',
                detail: 'Failed RFC 8785 JCS canonicalization for finance document: '.$e->getMessage(),
                previous: $e,
            );
        }

        $envelope = new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: FinanceDocumentReadyV1::EVENT_TYPE,
            schemaVersion: 1,
            occurredAt: $occurredAt,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $signedDoc->accountId,
            scopeId: $signedDoc->companyId,
            originScopeType: 'company',
            originScopeId: $signedDoc->companyId,
            actorType: 'human',
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            orderingKey: $signedDoc->sourceEntityRef->toUrn(),
            orderingSeq: $signedDoc->documentRevision,
            revision: $signedDoc->documentRevision,
            payloadSha256: JcsDigest::ofCanonical($canonicalPayloadJson)->value,
            traceparent: $traceparent,
            causationId: $signedDoc->operationId,
            correlationId: $signedDoc->operationId,
            payload: $payload,
        );

        if ($this->outboxWriter === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.finance_outbox_unconfigured',
                detail: 'CheckoutFolioAction requires a finance publisher or transactional outbox writer to emit core.finance.document_ready.v1.',
            );
        }

        ($this->outboxWriter)($envelope);

        return $envelope;
    }
}
