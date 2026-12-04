<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Queries;

use Closure;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListInvoicesInput
{
    public function __construct(
        public ?string $invoiceId = null,
        public ?string $statusFilter = null,
        public int $limit = 50,
    ) {}
}

final readonly class InvoiceSummaryItem
{
    public function __construct(
        public string $invoiceId,
        public string $sellerRef,
        public ?string $quoteId,
        public ?string $slotKey,
        public string $currency,
        public string $status,
        public string $buyerKind,
        public string $paymentMethod,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public ?string $dueAt,
        public ?string $settledAt,
        public string $createdAt,
    ) {}
}

final readonly class ListInvoicesOutput
{
    /**
     * @param list<InvoiceSummaryItem> $invoices
     */
    public function __construct(
        public array $invoices,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'billing.invoices.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List billing invoices and settlement status summaries for the current account.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/billing/invoices')]
#[ExposeMcp(
    name: 'billing_list_invoices',
    description: 'List account billing invoices, minor-unit net/VAT/gross totals, and settlement status.',
    readOnlyHint: true,
)]
#[RequiresPermission('billing.invoices.read')]
final readonly class ListInvoicesQuery
{
    /**
     * @param ?Closure(string, ?string, int): list<array<string, mixed>> $accountInvoiceLister Optional paginated reader `(accountId, statusFilter, limit)`
     */
    public function __construct(
        private InvoiceRepository $invoices,
        private ?Closure $accountInvoiceLister = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListInvoicesInput $in, OperationContext $ctx): ListInvoicesOutput
    {
        $accountId = $ctx->accountId->value;
        $limit = max(1, min(200, $in->limit));
        $records = [];

        if ($in->invoiceId !== null && $in->invoiceId !== '') {
            $single = $this->invoices->findInvoice($accountId, $in->invoiceId);
            if ($single !== null) {
                $records[] = $single;
            }
        } elseif ($this->accountInvoiceLister !== null) {
            $records = ($this->accountInvoiceLister)($accountId, $in->statusFilter, $limit);
        }

        $items = [];
        foreach ($records as $row) {
            $status = (string) ($row['status'] ?? 'draft');
            if ($in->statusFilter !== null && $in->statusFilter !== '' && $status !== $in->statusFilter) {
                continue;
            }
            $items[] = new InvoiceSummaryItem(
                invoiceId: (string) $row['id'],
                sellerRef: (string) ($row['seller_ref'] ?? 'flexcrm'),
                quoteId: isset($row['quote_id']) ? (string) $row['quote_id'] : null,
                slotKey: isset($row['slot_key']) ? (string) $row['slot_key'] : null,
                currency: (string) ($row['currency'] ?? 'RUB'),
                status: $status,
                buyerKind: (string) ($row['buyer_kind'] ?? 'b2b'),
                paymentMethod: (string) ($row['payment_method'] ?? 'bank_wire'),
                totalNetMinor: (int) ($row['total_net_minor'] ?? 0),
                totalVatMinor: (int) ($row['total_vat_minor'] ?? 0),
                totalGrossMinor: (int) ($row['total_gross_minor'] ?? 0),
                dueAt: isset($row['due_at']) ? (string) $row['due_at'] : null,
                settledAt: isset($row['settled_at']) ? (string) $row['settled_at'] : null,
                createdAt: (string) ($row['created_at'] ?? ''),
            );
            if (count($items) >= $limit) {
                break;
            }
        }

        return new ListInvoicesOutput(
            invoices: $items,
            totalCount: count($items),
        );
    }
}
