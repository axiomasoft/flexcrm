<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;
use FlexCrm\Verticals\Construction\Domain\Policies\Ks3CumulativeCalculator;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;

final readonly class GenerateKs2ActInput
{
    /**
     * @param list<string> $progressIds
     */
    public function __construct(
        public string $siteId,
        public string $estimateId,
        public string $actNumber,
        public string $accountingDirection,
        public string $counterpartyCompanyId,
        public string $periodStart,
        public string $periodEnd,
        public string $actDate,
        public array $progressIds,
        public ?string $supersedesKs2Id = null,
        public ?string $approvalTicket = null,
    ) {}
}

final readonly class GenerateKs2ActOutput
{
    public function __construct(
        public string $ks2ActId,
        public string $actNumber,
        public string $status,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $linesCount,
    ) {}
}

#[Operation(
    id: 'construction.ks2.generate',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 10000,
    summary: 'Generate a KS-2 act from accepted progress under FOR UPDATE estimate volume guard (requires at1: HITL ticket).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/ks2-acts/generate', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/construction/ks2-acts/generate', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'construction_generate_ks2_ks3',
    description: 'Generate KS-2 act from accepted progress under estimate ceiling guard (requires mandatory two-phase ConfirmationGate at1: ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.generate')]
final readonly class GenerateKs2ActAction
{
    /**
     * @param ?Closure(OperationContext, string, ?string): bool $confirmationGateVerifier
     *        Verifies `(ctx, payloadJcsSha256, approvalTicket)` against `ConfirmationGate` and `AppSeat` (`CF-19`).
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private WorkOrderRepository $workOrders,
        private Ks2ActRepository $ks2Acts,
        private EstimateVolumeGuard $volumeGuard = new EstimateVolumeGuard(),
        private Ks3CumulativeCalculator $calculator = new Ks3CumulativeCalculator(),
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $confirmationGateVerifier = null,
        private ?Closure $clock = null,
    ) {}

    /**
     * Computes deterministic RFC 8785 JCS SHA-256 digest of the KS-2 payload for `at1:<sha256>` binding.
     */
    #[\NoDiscard]
    public static function computeConfirmationPayloadSha256(
        GenerateKs2ActInput $input,
        ?JcsCanonicalizer $canonicalizer = null,
    ): string {
        $jcs = $canonicalizer ?? new JcsCanonicalizer();
        $canonical = $jcs->canonicalizeValue([
            'site_id' => $input->siteId,
            'estimate_id' => $input->estimateId,
            'act_number' => trim($input->actNumber),
            'accounting_direction' => $input->accountingDirection,
            'counterparty_company_id' => $input->counterpartyCompanyId,
            'period_start' => $input->periodStart,
            'period_end' => $input->periodEnd,
            'act_date' => $input->actDate,
            'progress_ids' => array_values($input->progressIds),
            'supersedes_ks2_id' => $input->supersedesKs2Id,
        ], zeroFloat: true);

        return hash('sha256', $canonical);
    }

    #[\NoDiscard]
    public function execute(GenerateKs2ActInput $input, OperationContext $ctx): GenerateKs2ActOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Generating KS-2 acts requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        // Fail closed unless a real ConfirmationGate ticket (`at1:<jcs_sha256>`) + AppSeat passes (`CF-19`).
        // Never conflate `$ctx->idempotencyKey` with the approval ticket.
        $payloadJcsSha256 = self::computeConfirmationPayloadSha256($input, $this->canonicalizer);
        $this->assertConfirmationTicketValid($ctx, $payloadJcsSha256, $input->approvalTicket);

        $periodStart = new DateTimeImmutable($input->periodStart, new DateTimeZone('UTC'));
        $periodEnd = new DateTimeImmutable($input->periodEnd, new DateTimeZone('UTC'));
        if ($periodEnd < $periodStart) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_ks2_period',
                detail: 'periodEnd must not precede periodStart.',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if (! in_array($input->accountingDirection, ['receivable_sale', 'payable_purchase'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_accounting_direction',
                detail: 'accountingDirection must be receivable_sale or payable_purchase.',
            );
        }

        if ($input->progressIds === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.empty_progress_selection',
                detail: 'At least one accepted work order progress row is required to generate a KS-2 act.',
            );
        }

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $input->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $input->siteId),
            );
        }

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $input->estimateId);
        if ($estimate === null || $estimate->siteId !== $site->id) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: sprintf('Estimate "%s" was not found on site "%s".', $input->estimateId, $site->id),
            );
        }

        if ($estimate->status !== 'approved') {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.estimate_not_approved',
                detail: sprintf('Estimate "%s" must be approved before generating KS-2 acts (current status: %s).', $estimate->id, $estimate->status),
                context: ['estimate_id' => $estimate->id, 'status' => $estimate->status],
            );
        }

        $progressRows = $this->workOrders->listProgressByIds($ctx->accountId->value, $companyId, $input->progressIds, forUpdate: true);
        if (count($progressRows) !== count(array_unique($input->progressIds))) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.progress_not_found',
                detail: 'One or more work order progress entries were not found.',
            );
        }

        /** @var array<string, BigDecimal> $qtyByEstimateItem */
        $qtyByEstimateItem = [];
        foreach ($progressRows as $row) {
            if ($row->siteId !== $site->id) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'construction.progress_site_mismatch',
                    detail: sprintf('Progress "%s" does not belong to site "%s".', $row->id, $site->id),
                );
            }
            if (! in_array($row->acceptanceStatus, ['accepted', 'partially_accepted'], true)
                || $row->acceptedQuantityFixed6 === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'construction.progress_not_accepted',
                    detail: sprintf('Progress "%s" must be accepted before KS-2 inclusion.', $row->id),
                );
            }
            if ($row->includedInKs2Id !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'construction.progress_already_in_ks2',
                    detail: sprintf('Progress "%s" is already included in KS-2 act "%s".', $row->id, $row->includedInKs2Id),
                );
            }

            $qty = BigDecimal::of($row->acceptedQuantityFixed6)->toScale(6, RoundingMode::Unnecessary);
            if ($qty->isNegativeOrZero()) {
                continue;
            }
            $prev = $qtyByEstimateItem[$row->estimateItemId] ?? BigDecimal::zero()->toScale(6, RoundingMode::Unnecessary);
            $qtyByEstimateItem[$row->estimateItemId] = $prev->plus($qty)->toScale(6, RoundingMode::Unnecessary);
        }

        if ($qtyByEstimateItem === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.zero_accepted_quantity',
                detail: 'Accepted quantities sum to zero; cannot generate an empty KS-2 act.',
            );
        }

        // S01: Lock affected cns_estimate_items rows with SELECT ... FOR UPDATE before volume check.
        $lockedItems = $this->estimates->lockItemsForUpdate($ctx->accountId->value, $companyId, array_keys($qtyByEstimateItem));

        $lineSpecs = [];
        $lineNets = [];
        $updatedClosedByItem = [];

        foreach ($qtyByEstimateItem as $itemId => $qtyDecimal) {
            $estItem = $lockedItems[$itemId] ?? null;
            if ($estItem === null || $estItem->estimateId !== $estimate->id) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'construction.estimate_item_not_found',
                    detail: sprintf('Estimate item "%s" not found in estimate "%s".', $itemId, $estimate->id),
                );
            }

            $qtyFixed6 = (string) $qtyDecimal;
            $newClosedCumul = $this->volumeGuard->addClosedQuantity($estItem, $qtyFixed6);
            $updatedClosedByItem[$itemId] = $newClosedCumul;

            $lineNet = $this->calculator->computeLineNetMinor($qtyFixed6, $estItem->unitPriceNetMinor);
            $lineNets[] = $lineNet;
            $lineSpecs[] = [
                'estimate_item' => $estItem,
                'quantity_fixed6' => $qtyFixed6,
                'line_net_minor' => $lineNet,
            ];
        }

        $vatBps = Ks3CumulativeCalculator::vatRateBps($estimate->vatRateCode);
        $allocated = $this->calculator->allocateVatHamilton($lineNets, $vatBps);

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ks2Id = UuidV7::generate();

        $ks2Lines = [];
        foreach ($lineSpecs as $idx => $spec) {
            $estItem = $spec['estimate_item'];
            $ks2Lines[] = new Ks2Line(
                id: UuidV7::generate(),
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                ks2ActId: $ks2Id,
                estimateItemId: $estItem->id,
                lineNo: $idx + 1,
                normativeCode: $estItem->normativeCode,
                workName: $estItem->name,
                okeiUnitCode: $estItem->okeiUnitCode,
                quantityFixed6: $spec['quantity_fixed6'],
                unitPriceNetMinor: $estItem->unitPriceNetMinor,
                lineNetMinor: $spec['line_net_minor'],
                lineVatMinor: $allocated['line_vat_minors'][$idx],
                lineGrossMinor: $allocated['line_gross_minors'][$idx],
            );
        }

        $act = new Ks2Act(
            id: $ks2Id,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $site->id,
            estimateId: $estimate->id,
            actNumber: trim($input->actNumber),
            revisionNo: 1,
            supersedesKs2Id: $input->supersedesKs2Id,
            accountingDirection: $input->accountingDirection,
            counterpartyCompanyId: $input->counterpartyCompanyId,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            actDate: new DateTimeImmutable($input->actDate, new DateTimeZone('UTC')),
            status: KsDocumentStatus::InApproval,
            totalNetMinor: $allocated['total_net_minor'],
            vatRateCode: $estimate->vatRateCode,
            totalVatMinor: $allocated['total_vat_minor'],
            totalGrossMinor: $allocated['total_gross_minor'],
            currency: $estimate->currency,
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: null,
            documentJcsSha256: null,
            financeOperationId: null,
            statutoryHoldUntil: null,
            createdBy: $ctx->actorUserId->value,
            finalizedBy: null,
            finalizedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        foreach ($updatedClosedByItem as $itemId => $closedCumul) {
            $this->estimates->updateItemClosedQuantity($ctx->accountId->value, $companyId, $itemId, $closedCumul);
        }

        $this->ks2Acts->saveWithLines($act, $ks2Lines);

        foreach ($progressRows as $row) {
            $this->workOrders->saveProgress($row->linkToKs2($ks2Id));
        }

        return new GenerateKs2ActOutput(
            ks2ActId: $act->id,
            actNumber: $act->actNumber,
            status: $act->status->value,
            totalNetMinor: $act->totalNetMinor,
            totalVatMinor: $act->totalVatMinor,
            totalGrossMinor: $act->totalGrossMinor,
            linesCount: count($ks2Lines),
        );
    }

    private function assertConfirmationTicketValid(
        OperationContext $ctx,
        string $payloadJcsSha256,
        ?string $approvalTicket,
    ): void {
        if ($this->confirmationGateVerifier !== null) {
            $verified = ($this->confirmationGateVerifier)($ctx, $payloadJcsSha256, $approvalTicket);
            if ($verified === true) {
                return;
            }

            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'construction.confirmation_required',
                detail: 'Generating a KS-2 act requires a verified ConfirmationGate ticket (at1:<jcs_sha256>) bound to AppSeat.',
                httpStatusOverride: 428,
            );
        }

        $expectedTicket = 'at1:'.$payloadJcsSha256;
        if ($approvalTicket === null || ! str_starts_with($approvalTicket, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'construction.confirmation_required',
                detail: 'Generating a KS-2 act requires a valid two-phase ConfirmationGate ticket (at1:<jcs_sha256>).',
                httpStatusOverride: 428,
            );
        }

        // Accept exact `at1:<sha256>` or `at1:<sha256>:<seat_binding>` bound to the canonical payload digest.
        $ticketBody = substr($approvalTicket, 4);
        $ticketDigest = explode(':', $ticketBody, 2)[0];
        if (strlen($ticketDigest) !== 64 || ! hash_equals($payloadJcsSha256, $ticketDigest)) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'construction.confirmation_required',
                detail: 'ConfirmationGate ticket JCS payload digest mismatch (at1:).',
                context: ['expected_prefix' => substr($expectedTicket, 0, 12)],
                httpStatusOverride: 428,
            );
        }
    }
}
