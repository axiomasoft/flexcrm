<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialQuoteSyncedEvent;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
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

final readonly class SubmitQuoteForApprovalInput
{
    public function __construct(
        #[FromRoute]
        public string $quoteId,
        public int $expectedVersion,
        public ?string $comment = null,
    ) {}
}

final readonly class SubmitQuoteForApprovalOutput
{
    public function __construct(
        public string $quoteId,
        public string $status,
        public int $newVersion,
        public string $emittedEventType,
    ) {}
}

#[Operation(
    id: 'commerce.quotes.submit_for_approval',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Submit a commercial B2B quote for approval under HITL ConfirmationGate (<=300s).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/quotes/{quoteId}/submit-approval')]
#[ExposeWire(path: '/internal/v1/commerce/quotes/submit-for-approval', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_submit_quote_for_approval',
    description: 'Submit a B2B commercial quote for approval (requires HITL ConfirmationGate).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.quote.submit', resourceParam: 'quoteId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class SubmitQuoteForApprovalAction
{
    public function __construct(
        private QuoteRepository $quotes,
        private ?CommerceOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(SubmitQuoteForApprovalInput $input, OperationContext $ctx): SubmitQuoteForApprovalOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Submitting a quote requires an active company scope.',
        );

        $quote = $this->quotes->findForUpdate($companyId, $input->quoteId)
            ?? throw CommerceProblems::missing(sprintf('Commercial quote "%s" was not found.', $input->quoteId));

        if ($quote->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.version_conflict',
                detail: sprintf('Quote "%s" expected version %d, found %d.', $quote->id, $input->expectedVersion, $quote->version),
            );
        }

        $submitted = $quote->markSubmitted();
        $saved = $this->quotes->saveWithVersion($submitted, $input->expectedVersion);

        if ($this->outbox !== null) {
            $_receipt = $this->outbox->publishDomainEvent(
                event: new CommercialQuoteSyncedEvent(
                    accountId: $ctx->accountId->value,
                    companyId: $companyId,
                    dealId: $saved->dealId ?? '',
                    commerceQuoteId: $saved->id,
                    quoteVersion: $saved->version,
                    shipmentTaxDate: $saved->shipmentTaxDate,
                    totalNetMinor: $saved->totals->netMinor,
                    totalVatMinor: $saved->totals->vatMinor,
                    totalGrossMinor: $saved->totals->grossMinor,
                    currency: $saved->currency,
                ),
                ctx: $ctx,
                eventTypeOverride: 'commerce.quote.submitted.v1',
                revision: $saved->version,
            );
        }

        return new SubmitQuoteForApprovalOutput(
            quoteId: $saved->id,
            status: $saved->status,
            newVersion: $saved->version,
            emittedEventType: 'commerce.quote.submitted.v1',
        );
    }
}
