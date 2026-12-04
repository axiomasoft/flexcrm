<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks3CertificateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks3Certificate;
use FlexCrm\Verticals\Construction\Domain\Policies\Ks3CumulativeCalculator;

final readonly class GenerateKs3CertificateInput
{
    /**
     * @param list<string> $ks2ActIds
     */
    public function __construct(
        public string $siteId,
        public string $certificateNumber,
        public string $accountingDirection,
        public string $counterpartyCompanyId,
        public string $periodStart,
        public string $periodEnd,
        public string $certificateDate,
        public array $ks2ActIds,
    ) {}
}

final readonly class GenerateKs3CertificateOutput
{
    public function __construct(
        public string $certificateId,
        public string $certificateNumber,
        public int $cumulativeSinceStartMinor,
        public int $cumulativeYtdMinor,
        public int $periodNetMinor,
        public int $periodVatMinor,
        public int $periodGrossMinor,
    ) {}
}

#[Operation(
    id: 'construction.ks3.generate',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 6000,
    summary: 'Generate a cumulative KS-3 cost certificate from site KS-2 acts.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/ks3-certificates/generate', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.generate')]
final readonly class GenerateKs3CertificateAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private Ks2ActRepository $ks2Acts,
        private Ks3CertificateRepository $ks3Certificates,
        private Ks3CumulativeCalculator $calculator = new Ks3CumulativeCalculator(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(GenerateKs3CertificateInput $input, OperationContext $ctx): GenerateKs3CertificateOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Generating KS-3 certificates requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($input->ks2ActIds === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.empty_ks2_selection',
                detail: 'At least one KS-2 act ID is required for KS-3 generation.',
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

        $includedActs = $this->ks2Acts->listByIds($ctx->accountId->value, $companyId, $input->ks2ActIds);
        if (count($includedActs) !== count(array_unique($input->ks2ActIds))) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.ks2_not_found',
                detail: 'One or more KS-2 acts were not found.',
            );
        }

        $periodNets = [];
        $vatRateBps = 2200;
        $currency = $site->currency;

        foreach ($includedActs as $act) {
            if ($act->siteId !== $site->id) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'construction.ks2_site_mismatch',
                    detail: sprintf('KS-2 act "%s" does not belong to site "%s".', $act->id, $site->id),
                );
            }
            $periodNets[] = $act->totalNetMinor;
            $vatRateBps = Ks3CumulativeCalculator::vatRateBps($act->vatRateCode);
            $currency = $act->currency;
        }

        $certDate = new DateTimeImmutable($input->certificateDate, new DateTimeZone('UTC'));
        $certYear = $certDate->format('Y');

        $previousActs = $this->ks2Acts->listBySite($ctx->accountId->value, $companyId, $site->id);
        $includedSet = array_fill_keys($input->ks2ActIds, true);
        $prevSinceStart = 0;
        $prevYtd = 0;

        foreach ($previousActs as $prevAct) {
            if (isset($includedSet[$prevAct->id]) || $prevAct->accountingDirection !== $input->accountingDirection) {
                continue;
            }
            if ($prevAct->status->value === 'voided' || $prevAct->status->value === 'superseded') {
                continue;
            }
            if ($prevAct->actDate <= $certDate) {
                $prevSinceStart += $prevAct->totalNetMinor;
                if ($prevAct->actDate->format('Y') === $certYear) {
                    $prevYtd += $prevAct->totalNetMinor;
                }
            }
        }

        $calc = $this->calculator->calculate(
            periodLineNetMinors: $periodNets,
            previousSinceStartNetMinor: $prevSinceStart,
            previousYtdNetMinor: $prevYtd,
            vatRateBps: $vatRateBps,
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $cert = new Ks3Certificate(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $site->id,
            certificateNumber: trim($input->certificateNumber),
            accountingDirection: $input->accountingDirection,
            counterpartyCompanyId: $input->counterpartyCompanyId,
            periodStart: new DateTimeImmutable($input->periodStart, new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable($input->periodEnd, new DateTimeZone('UTC')),
            certificateDate: $certDate,
            status: 'draft',
            includedKs2Ids: array_values(array_unique($input->ks2ActIds)),
            cumulativeSinceStartMinor: $calc['cumulative_since_start_minor'],
            cumulativeYtdMinor: $calc['cumulative_ytd_minor'],
            periodNetMinor: $calc['period_net_minor'],
            periodVatMinor: $calc['period_vat_minor'],
            periodGrossMinor: $calc['period_gross_minor'],
            currency: $currency,
            pdfFileId: null,
            statutoryHoldUntil: $certDate->modify('+5 years'),
            createdBy: $ctx->actorUserId->value,
            createdAt: $now,
        );

        $this->ks3Certificates->save($cert);

        return new GenerateKs3CertificateOutput(
            certificateId: $cert->id,
            certificateNumber: $cert->certificateNumber,
            cumulativeSinceStartMinor: $cert->cumulativeSinceStartMinor,
            cumulativeYtdMinor: $cert->cumulativeYtdMinor,
            periodNetMinor: $cert->periodNetMinor,
            periodVatMinor: $cert->periodVatMinor,
            periodGrossMinor: $cert->periodGrossMinor,
        );
    }
}
