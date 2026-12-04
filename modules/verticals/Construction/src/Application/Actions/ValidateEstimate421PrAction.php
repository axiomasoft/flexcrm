<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SmetaValidatorRunner;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;
use Illuminate\Database\ConnectionInterface;

final readonly class ValidateEstimate421PrInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $estimateId,
        public bool $strictMode = true,
    ) {}
}

final readonly class ValidateEstimate421PrOutput
{
    /**
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    public function __construct(
        public string $estimateId,
        public string $validation421PrStatus,
        public string $estimateStatus,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $itemsCount,
        public array $warnings,
        public array $errors,
    ) {}
}

#[Operation(
    id: 'construction.estimates.validate_421pr',
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 15000,
    summary: 'Validate an estimate against Minstroy Order 421/pr in bwrap (Tx0) and persist totals atomically (Tx1).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/estimates/{id}/validate-421pr', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/construction/estimates/validate-421pr', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'construction_validate_estimate_421pr',
    description: 'Run isolated 421/pr estimate validation (BIM/RIM) in bwrap outside DB transactions and persist validation results.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.estimates.validate', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class ValidateEstimate421PrAction
{
    /**
     * @param ?Closure(Closure(): mixed): mixed $txRunner Optional Tx1 wrapper
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private EstimateRepository $estimates,
        private SmetaValidatorRunner $validatorRunner,
        private ?ConnectionInterface $db = null,
        private ?Closure $txRunner = null,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(ValidateEstimate421PrInput $input, OperationContext $ctx): ValidateEstimate421PrOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: '421/pr estimate validation requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        // S04: Strict guarantee that no DB transaction is open during Tx0 Vaulter read + bwrap SmetaValidator call.
        if ($this->db !== null) {
            ExternalIoGuard::assertOutsideTransaction($this->db, 'construction.validate_421pr.tx0');
        }

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $input->estimateId);
        if ($estimate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: sprintf('Estimate "%s" was not found.', $input->estimateId),
            );
        }

        // Tx0: Run Rust AgentHub::SmetaValidator inside bwrap outside any DB transaction.
        $report = $this->validatorRunner->validate421Pr(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            estimateId: $estimate->id,
            sourceFileId: $estimate->sourceFileId,
            methodology: $estimate->methodology,
            priceLevelQuarter: $estimate->priceLevelQuarter,
            options: ['strict_mode' => $input->strictMode],
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $persistFn = function () use ($ctx, $companyId, $estimate, $report, $now): array {
            $locked = $this->estimates->findById($ctx->accountId->value, $companyId, $estimate->id, forUpdate: true)
                ?? $estimate;

            $updated = $locked->withValidationResult($report, $now);

            $items = [];
            foreach ($report->normalizedItems as $rawItem) {
                $items[] = new EstimateItem(
                    id: UuidV7::generate(),
                    accountId: $ctx->accountId->value,
                    companyId: $companyId,
                    estimateId: $updated->id,
                    sectionCode: $rawItem['section_code'],
                    lineNo: $rawItem['line_no'],
                    normativeCode: $rawItem['normative_code'],
                    itemKind: $rawItem['item_kind'],
                    name: $rawItem['name'],
                    okeiUnitCode: $rawItem['okei_unit_code'],
                    unitLabel: $rawItem['unit_label'],
                    quantityFixed6: $rawItem['quantity'],
                    unitPriceNetMinor: $rawItem['unit_price_net_minor'],
                    overheadBps: $rawItem['overhead_bps'],
                    profitBps: $rawItem['profit_bps'],
                    lineNetMinor: $rawItem['line_net_minor'],
                    internalUnitCostMinor: $rawItem['internal_unit_cost_minor'],
                    closedQuantityCumulFixed6: '0.000000',
                );
            }

            if ($items !== []) {
                $this->estimates->saveEstimateWithItems($updated, $items);
            } else {
                $this->estimates->saveEstimate($updated);
            }

            return [$updated, count($items)];
        };

        // Tx1: Atomic persistence of validation report, normalized items, and exact minor totals.
        /** @var array{0: \FlexCrm\Verticals\Construction\Domain\Entities\Estimate, 1: int} $persisted */
        $persisted = $this->txRunner !== null
            ? ($this->txRunner)($persistFn)
            : $persistFn();

        [$savedEstimate, $itemsCount] = $persisted;

        return new ValidateEstimate421PrOutput(
            estimateId: $savedEstimate->id,
            validation421PrStatus: $savedEstimate->validation421PrStatus,
            estimateStatus: $savedEstimate->status,
            totalNetMinor: $savedEstimate->totalNetMinor,
            totalVatMinor: $savedEstimate->totalVatMinor,
            totalGrossMinor: $savedEstimate->totalGrossMinor,
            itemsCount: $itemsCount,
            warnings: $report->warnings,
            errors: $report->errors,
        );
    }
}
