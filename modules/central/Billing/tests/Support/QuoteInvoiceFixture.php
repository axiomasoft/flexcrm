<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Support;

use DateTimeImmutable;
use Flex\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\QuoteInvoice;

/** @phpstan-import-type InvoiceRecord from InvoiceRepository */
final class QuoteInvoiceFixture
{
    public const array SCOPE = ['sellerRef' => 'seller-a', 'installationRef' => 'inst-test', 'environment' => 'test'];
    public const string TENANT = 'ten_01J00000000000000000000000';

    public static function draft(PgInvoiceRepository $invoices, TariffQuoteBreakdown $locked): string
    {
        $invoice = $invoices->createInvoice([
            'id' => UuidV7::generate(), 'account_id' => $locked->accountId,
            'quote_id' => $locked->quoteId, 'assignment_revision_id' => $locked->baseRevisionId,
            'status' => 'draft', 'environment' => 'test', 'seller_ref' => 'flexcrm',
            'total_net_minor' => $locked->totalNet->toInt(), 'total_vat_minor' => $locked->totalVat->toInt(),
            'total_gross_minor' => $locked->totalGross->toInt(), 'currency' => $locked->currency,
            'lines_json' => array_map(static fn (TariffQuoteLine $line): array => $line->toCanonicalArray(), array_values($locked->lines)),
        ]);

        return $invoice['id'];
    }

    /** Local PG transition fixture. Signed response validation is exercised separately. */
    public static function verified(ConnectionInterface $db, PgInvoiceRepository $invoices, string $account, string $invoiceId): void
    {
        $binding = QuoteInvoice::digest(['fixture', $invoiceId]);
        $db->update(<<<'SQL'
            UPDATE billing.billium_ar_invoices
               SET billium_binding_digest = ?, billium_intent_ref = ?
             WHERE id = ? AND status = 'pending'
            SQL, [$binding, 'intent-'.$invoiceId, $invoiceId]);
        $invoices->markIssued($account, $invoiceId, $binding, 'receipt-'.$invoiceId);
        $db->update(<<<'SQL'
            UPDATE billing.billium_ar_invoices
               SET billium_payment_key = ?, billium_payment_digest = ?
             WHERE id = ? AND status = 'unpaid'
            SQL, [QuoteInvoice::digest(['payment', $invoiceId]), QuoteInvoice::digest(['distribution', $invoiceId]), $invoiceId]);
    }

    public static function make(string $authority = 'embedded-commerz', string $intent = 'intent-flexcrm'): QuoteInvoice
    {
        $quote = (new HamiltonTariffPriceCalculator())->calculate(new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000020',
            catalogVersionId: '01940000-0000-7000-8000-000000000021',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-12-01T00:00:00Z'),
            items: [[
                'slot_key' => 'plan:base', 'seller_ref' => 'seller-a', 'quantity' => 1,
                'tier_mode' => 'flat_unit', 'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 12000]],
                'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
            ]],
            softwareRegistryExempt: true, lockQuote: false,
        ));

        return new QuoteInvoice(self::row($quote), $quote, self::SCOPE, self::TENANT, 'account-1', 'buyer-1', $authority, $intent);
    }

    /** @return InvoiceRecord */
    public static function row(TariffQuoteBreakdown $quote): array
    {
        return [
            'id' => '01940000-0000-7000-8000-000000000023', 'quote_id' => '01940000-0000-7000-8000-000000000022',
            'account_id' => $quote->accountId, 'environment' => 'test', 'seller_ref' => 'seller-a', 'slot_key' => 'plan:base',
            'status' => 'pending', 'buyer_kind' => 'b2b', 'payment_method' => 'bank_wire', 'assignment_revision_id' => null,
            'currency' => 'RUB', 'total_net_minor' => 12000, 'total_gross_minor' => 12000, 'total_vat_minor' => 0,
            'lines_json' => [array_values($quote->lines)[0]->toCanonicalArray()], 'due_at' => null, 'voided_at' => null,
            'settled_at' => null, 'created_at' => '2026-12-01T00:00:00Z',
        ];
    }

    /** @return array<string,mixed> */
    public static function snapshot(QuoteInvoice $invoice): array
    {
        $money = static fn (string $minor): array => ['minor' => $minor, 'currency' => $invoice->currency];

        return [
            'billingAccountRef' => $invoice->account, 'invoiceRef' => $invoice->id, 'revision' => 2, 'status' => 'issued',
            'snapshot' => ['quoteRef' => $invoice->quoteId, 'bindingDigest' => $invoice->binding],
            'total' => $money($invoice->total), 'open' => $money($invoice->total),
            'tax' => $money((string) $invoice->quote->totalVat->toInt()), 'subtotal' => $money((string) $invoice->quote->totalNet->toInt()),
            'lines' => array_map(static fn (array $line): array => [
                'obligationRef' => $line['obligationRef'], 'amount' => $money($line['minor']), 'tax' => $money($line['taxMinor']),
            ], $invoice->lines),
        ];
    }

    /** @return array<string,mixed> */
    public static function view(QuoteInvoice $invoice, string $case): array
    {
        $full = ['minor' => $invoice->total, 'currency' => 'RUB'];
        $zero = ['minor' => '0', 'currency' => 'RUB'];
        $line = $invoice->lines[0];
        $view = [
            'schema' => 'billium.allocation_distribution.v1', 'contractVersion' => 'v1',
            'invoiceRevision' => 3, 'distributionRevision' => '2', 'distributionVersion' => 'v1:3:1:2',
            'invoiceStatus' => 'paid', 'invoiceRef' => $invoice->id, 'billingAccountRef' => $invoice->account,
            'invoiceTotal' => $full, 'invoiceRemaining' => $zero, 'currency' => 'RUB', 'splitPolicy' => 'require_full_invoice',
            'conservationOk' => true, 'issuanceAllowed' => true, 'reconciliationStatus' => 'clear',
            'reconciliationReasons' => [], 'eligibleLines' => [$line['obligationRef']], 'waitingLines' => [],
            'payment' => [
                'sourceAuthority' => $invoice->authority, 'operationRef' => 'op-flexcrm', 'businessIntentRef' => $invoice->intent,
                'appliedRevision' => 1, 'held' => false, 'pending' => false, 'refundMismatch' => false,
                'quarantinedCount' => 0, 'discrepancyReason' => null,
                'captured' => $full, 'allocated' => $full, 'refunded' => $zero, 'unallocated' => $zero,
            ],
            'lines' => [[
                'obligationRef' => $line['obligationRef'], 'basisRef' => $line['basisRef'], 'position' => 0, 'eligible' => true,
                'total' => $full, 'allocated' => $full, 'totalAllocated' => $full, 'credited' => $zero,
                'refunded' => $zero, 'remaining' => $zero,
            ]],
        ];
        match ($case) {
            'invoice revision' => $view['invoiceRevision'] = 4,
            'payment revision' => $view['payment']['appliedRevision'] = 2,
            'allocation revision' => $view['distributionRevision'] = '3',
            'overflow' => [$view['distributionRevision'], $view['distributionVersion']] = ['9223372036854775808', 'v1:3:1:9223372036854775808'],
            'account' => $view['billingAccountRef'] = 'foreign',
            'invoice' => $view['invoiceRef'] = 'another',
            'authority' => $view['payment']['sourceAuthority'] = 'other-processor',
            'operation' => $view['payment']['operationRef'] = 'other-operation',
            'intent' => $view['payment']['businessIntentRef'] = 'intent-other',
            'customer' => $view['lines'][0]['basisRef'] = QuoteInvoice::digest(['different-customer']),
            'quote' => $view['lines'][0]['basisRef'] = QuoteInvoice::digest(['stale-quote']),
            'amount' => $view['payment']['captured']['minor'] = '11999',
            'currency' => $view['lines'][0]['allocated']['currency'] = 'USD',
            'unpaid' => $view['invoiceStatus'] = 'issued',
            'no payment' => $view['payment'] = null,
            'pending' => $view['payment']['pending'] = true,
            'refunded' => $view['payment']['refunded'] = $full,
            'partial' => $view['lines'][0]['allocated']['minor'] = '5',
            'held' => $view['payment']['held'] = true,
            'quarantined' => $view['payment']['quarantinedCount'] = 1,
            'credit' => $view['lines'][0]['credited'] = $full,
            'unallocated' => $view['payment']['unallocated'] = $full,
            'other line' => $view['lines'][0]['obligationRef'] = 'another-line',
            'reconciliation' => $view['reconciliationStatus'] = 'discrepancy',
            default => null,
        };
        $view['digest'] = QuoteInvoice::digest($case === 'result digest' ? ['wrong'] : $view);

        return $view;
    }
}
