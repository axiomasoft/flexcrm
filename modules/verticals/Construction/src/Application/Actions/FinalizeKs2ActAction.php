<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
use FlexCrm\Verticals\Construction\Application\Services\ConstructionFinanceDocumentMapper;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use FlexCrm\Verticals\Construction\Presentation\KsTypstContextBuilder;
use Illuminate\Database\ConnectionInterface;

final readonly class FinalizeKs2ActInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $ks2ActId,
        public string $counterpartyInn,
        public ?string $counterpartyKpp = null,
        public string $counterpartyName = 'Counterparty',
    ) {}
}

final readonly class FinalizeKs2ActOutput
{
    public function __construct(
        public string $ks2ActId,
        public string $status,
        public string $documentJcsSha256,
        public string $statutoryHoldUntil,
        public string $financeOperationId,
        public ?string $pdfFileId,
        public string $outboxEventId,
    ) {}
}

#[Operation(
    id: 'construction.ks2.finalize',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 12000,
    summary: 'Finalize KS-2 act (402-FZ 5-year hold, Typst PDF, RFC 8785 JCS SHA-256, core.finance.document_ready.v1).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/ks2-acts/{id}/finalize', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.finalize', resourceParam: 'ks2ActId', entityType: 'construction.ks2_act')]
final readonly class FinalizeKs2ActAction
{
    /**
     * @param Closure(EventEnvelope): void $outboxWriter Transactional Tx1 Outbox writer callback
     * @param ?Closure(string, array<string, mixed>, DateTimeImmutable): string $typstPdfAndHoldRenderer
     *        Tx0 callback returning `pdf_file_id` after rendering Typst PDF and setting 402-FZ Vaulter legal hold
     * @param ?Closure(Closure(): mixed): mixed $txRunner Optional Tx1 wrapper
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private Ks2ActRepository $ks2Acts,
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private Closure $outboxWriter,
        private ConstructionFinanceDocumentMapper $mapper = new ConstructionFinanceDocumentMapper(),
        private KsTypstContextBuilder $typstBuilder = new KsTypstContextBuilder(),
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?ConnectionInterface $db = null,
        private ?Closure $typstPdfAndHoldRenderer = null,
        private ?Closure $txRunner = null,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(FinalizeKs2ActInput $input, OperationContext $ctx): FinalizeKs2ActOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Finalizing a KS-2 act requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        // S04: Ensure Typst rendering + Vaulter legal hold occur strictly in Tx0 outside DB transactions.
        if ($this->db !== null) {
            ExternalIoGuard::assertOutsideTransaction($this->db, 'construction.finalize_ks2.tx0');
        }

        $act = $this->ks2Acts->findById($ctx->accountId->value, $companyId, $input->ks2ActId);
        if ($act === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.ks2_not_found',
                detail: sprintf('KS-2 act "%s" was not found.', $input->ks2ActId),
            );
        }

        if ($act->status === KsDocumentStatus::AcceptedFinal) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.ks2_already_finalized',
                detail: sprintf('KS-2 act "%s" is already finalized under 402-FZ.', $act->id),
            );
        }

        if (! $act->status->canTransitionTo(KsDocumentStatus::AcceptedFinal)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.ks2_invalid_transition',
                detail: sprintf('Cannot finalize KS-2 act from status "%s".', $act->status->value),
            );
        }

        $lines = $this->ks2Acts->listLines($ctx->accountId->value, $companyId, $act->id);
        $site = $this->sites->findById($ctx->accountId->value, $companyId, $act->siteId);
        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $act->estimateId);
        if ($site === null || $estimate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_or_estimate_not_found',
                detail: 'Site or estimate linked to KS-2 act was not found.',
            );
        }

        $statutoryHoldUntil = $act->actDate->modify('+5 years');
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $idempotencyKey = $ctx->idempotencyKey ?? ('ks2-finalize:'.$act->id.':rev'.$act->revisionNo);
        $financeDoc = $this->mapper->mapKs2Act(
            act: $act,
            lines: $lines,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            counterpartyInn: $input->counterpartyInn,
            counterpartyKpp: $input->counterpartyKpp,
            signedXmlVaultFileRef: $act->signedXmlFileId !== null ? 'vaulter:file:'.$act->signedXmlFileId : null,
        );

        $unsignedJson = $this->canonicalizer->canonicalizeValue($financeDoc->toUnsignedDocumentArray(), true);
        $documentJcsSha256 = hash('sha256', $unsignedJson);

        // Tx0: Render Typst PDF and place 402-FZ legal hold in Vaulter outside DB tx.
        $pdfFileId = $act->pdfFileId;
        if ($this->typstPdfAndHoldRenderer !== null) {
            $previewAct = $act->finalize(
                documentJcsSha256: $documentJcsSha256,
                financeOperationId: $ctx->operationId->value,
                pdfFileId: $pdfFileId,
                statutoryHoldUntil: $statutoryHoldUntil,
                finalizedBy: $ctx->actorUserId->value,
                finalizedAt: $now,
            );
            $typstContext = $this->typstBuilder->buildKs2Context(
                act: $previewAct,
                lines: $lines,
                site: $site,
                estimateNumber: $estimate->estimateNumber,
                counterpartyName: $input->counterpartyName,
                counterpartyInn: $input->counterpartyInn,
            );
            $pdfFileId = ($this->typstPdfAndHoldRenderer)($act->id, $typstContext, $statutoryHoldUntil);
        }

        $persistFn = function () use (
            $ctx,
            $companyId,
            $act,
            $documentJcsSha256,
            $pdfFileId,
            $statutoryHoldUntil,
            $now,
            $financeDoc,
        ): array {
            $locked = $this->ks2Acts->findById($ctx->accountId->value, $companyId, $act->id, forUpdate: true)
                ?? $act;
            if ($locked->status === KsDocumentStatus::AcceptedFinal) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'construction.ks2_already_finalized',
                    detail: sprintf('KS-2 act "%s" is already finalized under 402-FZ.', $locked->id),
                );
            }
            if (! $locked->status->canTransitionTo(KsDocumentStatus::AcceptedFinal)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'construction.ks2_invalid_transition',
                    detail: sprintf('Cannot finalize KS-2 act from status "%s".', $locked->status->value),
                );
            }
            $finalized = $locked->finalize(
                documentJcsSha256: $documentJcsSha256,
                financeOperationId: $ctx->operationId->value,
                pdfFileId: $pdfFileId,
                statutoryHoldUntil: $statutoryHoldUntil,
                finalizedBy: $ctx->actorUserId->value,
                finalizedAt: $now,
            );

            $this->ks2Acts->save($finalized);

            $signedDoc = $financeDoc->withDocumentJcsSha256($documentJcsSha256);
            $payload = $signedDoc->toPayloadArray();
            $canonicalPayloadJson = $this->canonicalizer->canonicalizeValue($payload, true);
            $payloadJcsDigest = JcsDigest::ofCanonical($canonicalPayloadJson)->value;

            $envelope = new EventEnvelope(
                eventId: UuidV7::generate(),
                eventType: FinanceDocumentReadyV1::EVENT_TYPE,
                schemaVersion: 1,
                occurredAt: $now,
                producerCell: 'crm',
                routingScope: 'intra_account',
                accountId: $signedDoc->accountId,
                scopeId: $signedDoc->companyId,
                originScopeType: 'company',
                originScopeId: $signedDoc->companyId,
                actorType: 'human',
                actorId: $ctx->actorUserId->value,
                activeRoleId: $ctx->activeRoleId?->value ?? $ctx->actorUserId->value,
                orderingKey: $signedDoc->sourceEntityRef->toUrn(),
                orderingSeq: $signedDoc->documentRevision,
                revision: $signedDoc->documentRevision,
                payloadSha256: $payloadJcsDigest,
                traceparent: $ctx->traceparent,
                causationId: $signedDoc->operationId,
                correlationId: $signedDoc->operationId,
                payload: $payload,
            );

            ($this->outboxWriter)($envelope);

            return [$finalized, $envelope];
        };

        /** @var array{0: \FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act, 1: EventEnvelope} $txResult */
        $txResult = $this->txRunner !== null
            ? ($this->txRunner)($persistFn)
            : $persistFn();

        [$savedAct, $envelope] = $txResult;

        return new FinalizeKs2ActOutput(
            ks2ActId: $savedAct->id,
            status: $savedAct->status->value,
            documentJcsSha256: $documentJcsSha256,
            statutoryHoldUntil: $statutoryHoldUntil->format(DateTimeImmutable::ATOM),
            financeOperationId: $ctx->operationId->value,
            pdfFileId: $savedAct->pdfFileId,
            outboxEventId: $envelope->eventId,
        );
    }
}
