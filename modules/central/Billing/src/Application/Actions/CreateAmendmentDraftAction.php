<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Services\PublishedTariffQuotes;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AmendmentQuoteItemSpec
{
    public function __construct(
        public string $slotKey,
        public int $quantity,
        public int $unitPriceMinor,
        public int $flatFeeMinor = 0,
        public string $tierMode = 'flat_unit',
        public string $taxCategory = 'software_license',
        public string $revenueRecognition = 'ratable',
        public string $sellerRef = 'flexcrm',
        public string $trustTier = 'first_party_core',
        public int $revenueShareBps = 0,
    ) {}
}

final readonly class CreateAmendmentDraftInput
{
    /**
     * @param list<AmendmentQuoteItemSpec> $items
     */
    public function __construct(
        public array $items,
        public string $billingCycle = 'monthly',
        public string $currency = 'RUB',
        public string $sellerTaxRegime = 'osno_vat_22',
        public bool $softwareRegistryExempt = false,
        public string $buyerKind = 'b2b',
        public string $paymentMethod = 'bank_wire',
        public string $sellerRef = 'flexcrm',
        public ?string $catalogVersionId = null,
        public ?string $baseRevisionId = null,
    ) {}
}

final readonly class CreateAmendmentDraftOutput
{
    public function __construct(
        public string $invoiceId,
        public string $quoteId,
        public string $quoteJcsHash,
        public string $status,
        public bool $autoCharged,
        public string $checkoutUrl,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $quoteExpiresAt,
    ) {}
}

#[Operation(
    id: 'billing.amendment.create_draft',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Lock a 15-minute pricing quote, create a draft amendment invoice, and return checkout_url (strictly No Auto-Charge).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/billing/subscriptions/amendment-drafts', successStatus: 201)]
#[ExposeMcp(
    name: 'billing_create_amendment_draft',
    description: 'Create a subscription amendment draft with a 15-minute locked quote and hosted checkout_url (strictly No Auto-Charge).',
)]
#[RequiresPermission('billing.amendment.create_draft')]
final readonly class CreateAmendmentDraftAction
{
    public const string DEFAULT_CHECKOUT_BASE_URL = 'https://billing.flexcrm.local/checkout';

    public function __construct(
        private PublishedTariffQuotes $quotes,
        private InvoiceRepository $invoices,
        private string $checkoutBaseUrl = self::DEFAULT_CHECKOUT_BASE_URL,
        private string $environment = 'test',
    ) {}

    #[\NoDiscard]
    public function execute(CreateAmendmentDraftInput $in, OperationContext $ctx): CreateAmendmentDraftOutput
    {
        if ($in->items === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.empty_amendment_items',
                detail: 'Creating an amendment draft requires at least one billable item.',
            );
        }

        $breakdown = $this->quotes->calculate($in, $ctx->accountId->value);
        $expiresAt = $breakdown->expiresAt;
        $quoteId = $breakdown->quoteId;
        if ($quoteId === null || $expiresAt === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'billing.quote_not_locked',
                detail: 'A locked quote is required to create a draft.',
            );
        }
        $invoiceId = UuidV7::generate();

        $linesPayload = [];
        foreach ($breakdown->lines as $line) {
            $linesPayload[] = $line->toCanonicalArray();
        }

        // Strictly status = 'draft' and settled_at = null (No Auto-Charge invariant).
        $draftInvoice = $this->invoices->createInvoice([
            'id' => $invoiceId,
            'account_id' => $ctx->accountId->value,
            'seller_ref' => $in->sellerRef,
            'environment' => $this->environment,
            'quote_id' => $quoteId,
            'slot_key' => $in->items[0]->slotKey,
            'assignment_revision_id' => $in->baseRevisionId,
            'currency' => $breakdown->currency,
            'status' => 'draft',
            'buyer_kind' => $in->buyerKind,
            'payment_method' => $in->paymentMethod,
            'total_net_minor' => $breakdown->totalNet->toInt(),
            'total_vat_minor' => $breakdown->totalVat->toInt(),
            'total_gross_minor' => $breakdown->totalGross->toInt(),
            'lines_json' => $linesPayload,
            'due_at' => $expiresAt->format('Y-m-d\TH:i:s\Z'),
            'settled_at' => null,
            'voided_at' => null,
        ]);

        $resolvedInvoiceId = (string) ($draftInvoice['id'] ?? $invoiceId);
        $checkoutUrl = sprintf(
            '%s/%s?quote_id=%s&quote_jcs_hash=%s',
            rtrim($this->checkoutBaseUrl, '/'),
            rawurlencode($resolvedInvoiceId),
            rawurlencode($quoteId),
            rawurlencode($breakdown->quoteJcsHash),
        );

        return new CreateAmendmentDraftOutput(
            invoiceId: $resolvedInvoiceId,
            quoteId: $quoteId,
            quoteJcsHash: $breakdown->quoteJcsHash,
            status: 'draft',
            autoCharged: false,
            checkoutUrl: $checkoutUrl,
            currency: $breakdown->currency,
            totalNetMinor: $breakdown->totalNet->toInt(),
            totalVatMinor: $breakdown->totalVat->toInt(),
            totalGrossMinor: $breakdown->totalGross->toInt(),
            quoteExpiresAt: $expiresAt->format('Y-m-d\TH:i:s\Z'),
        );
    }
}
