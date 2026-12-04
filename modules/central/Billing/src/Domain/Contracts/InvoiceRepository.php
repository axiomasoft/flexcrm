<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Contracts;

use DateTimeImmutable;

/**
 * Control Plane AR invoice persistence contract (`billing.billium_ar_invoices`, `ADR-N22`, `CF-04`).
 *
 * @phpstan-type InvoiceRecord array{
 *     id: string,
 *     account_id: string,
 *     seller_ref: string,
 *     environment: string,
 *     quote_id: ?string,
 *     slot_key: ?string,
 *     assignment_revision_id: ?string,
 *     currency: string,
 *     status: string,
 *     buyer_kind: string,
 *     payment_method: string,
 *     total_net_minor: int,
 *     total_vat_minor: int,
 *     total_gross_minor: int,
 *     lines_json: list<array<string, mixed>>,
 *     due_at: ?string,
 *     settled_at: ?string,
 *     voided_at: ?string,
 *     created_at: string
 * }
 */
interface InvoiceRepository
{
    /**
     * @param array<string, mixed> $invoice
     * @return InvoiceRecord
     */
    public function createInvoice(array $invoice): array;

    /**
     * @return InvoiceRecord|null
     */
    public function findInvoice(string $accountId, string $invoiceId): ?array;

    /**
     * @return InvoiceRecord
     */
    public function markSettled(string $accountId, string $invoiceId, DateTimeImmutable $settledAt): array;

    /**
     * Voids an unpaid/pending invoice (ensuring `0` proration credit on superseded unpaid invoices).
     */
    public function voidUnpaidInvoice(string $accountId, string $invoiceId, DateTimeImmutable $voidedAt): bool;

    /**
     * @return InvoiceRecord
     */
    public function markOverdue(string $accountId, string $invoiceId, DateTimeImmutable $overdueAt): array;
}
