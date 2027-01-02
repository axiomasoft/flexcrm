<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use Illuminate\Database\ConnectionInterface;
use LogicException;

/**
 * Command line boundary for an already-approved amendment. The account map is trusted
 * deployment configuration. External responses cannot supply identity or local price.
 */
final readonly class BilliumInvoiceWorkflow
{
    /**
     * @param array{sellerRef:string,installationRef:string,environment:string} $scope
     * @param array<string,array{billingAccountRef:string,customerRef:string,sourceAuthority:string}> $accounts
     */
    public function __construct(
        private ConnectionInterface $db,
        private PgInvoiceRepository $invoices,
        private PgPricingQuoteRepository $quotes,
        private HamiltonTariffPriceCalculator $calculator,
        private BillingOrchestrationService $orchestrator,
        private SignedInvoiceLedger $ledger,
        private array $scope,
        private string $tenant,
        private array $accounts,
    ) {}

    public function issue(string $accountId, string $invoiceId, string $quoteHash, ?string $revision, string $intent): void
    {
        $invoice = $this->transaction($accountId, function () use ($accountId, $invoiceId, $quoteHash, $revision, $intent): QuoteInvoice {
            $invoice = $this->load($accountId, $invoiceId, $quoteHash, $revision, $intent);
            $this->requireUpdate(<<<'SQL'
                UPDATE billing.billium_ar_invoices
                   SET billium_binding_digest = ?, billium_intent_ref = ?
                 WHERE account_id = ? AND id = ? AND status = 'pending'
                   AND (billium_binding_digest IS NULL OR billium_binding_digest = ?)
                SQL, [$invoice->binding, $intent, $accountId, $invoiceId, $invoice->binding]);

            return $invoice;
        });

        // A timeout leaves the committed binding intact. Retry the identical commands.
        $receipt = $this->ledger->issue($invoice);
        $this->transaction($accountId, function () use ($invoice, $accountId, $invoiceId, $receipt): void {
            $this->invoices->markIssued($accountId, $invoiceId, $invoice->binding, $receipt);
        });
    }

    /** @return array{status:string,revision:int,openMinor:string,currency:string} */
    public function inspect(string $accountId, string $invoiceId): array
    {
        [$row, $binding] = $this->transaction($accountId, fn () => $this->invoices->boundInvoice($accountId, $invoiceId));

        return $this->ledger->inspect($this->scope, $this->accounts[$accountId]['billingAccountRef'], $row, $binding);
    }

    public function settle(
        string $accountId, string $invoiceId, string $quoteHash, ?string $revision, string $intent, string $operation,
    ): void {
        $invoice = $this->transaction($accountId, function () use ($accountId, $invoiceId, $quoteHash, $revision, $intent): QuoteInvoice {
            $invoice = $this->load($accountId, $invoiceId, $quoteHash, $revision, $intent);
            $row = $this->db->selectOne(<<<'SQL'
                SELECT id FROM billing.billium_ar_invoices
                 WHERE account_id = ? AND id = ? AND status = 'unpaid'
                   AND billium_issue_receipt IS NOT NULL AND billium_binding_digest = ?
                SQL, [$accountId, $invoiceId, $invoice->binding], false);
            if ($row === null) {
                throw new LogicException('Invoice must be issued for the configured customer and intent first.');
            }

            return $invoice;
        });
        $digest = $this->ledger->confirm($invoice, $operation);
        $payment = QuoteInvoice::digest([$this->tenant, $this->scope, $invoice->authority, $operation]);
        $this->transaction($accountId, function () use ($accountId, $invoiceId, $invoice, $quoteHash, $revision, $digest, $payment): void {
            $this->requireUpdate(<<<'SQL'
                UPDATE billing.billium_ar_invoices
                   SET billium_payment_key = ?, billium_payment_digest = ?
                 WHERE account_id = ? AND id = ? AND status = 'unpaid' AND billium_binding_digest = ?
                   AND billium_issue_receipt IS NOT NULL AND billium_payment_key IS NULL
                SQL, [$payment, $digest, $accountId, $invoiceId, $invoice->binding]);
            $current = $this->load($accountId, $invoiceId, $quoteHash, $revision, $invoice->intent);
            if ($current->binding !== $invoice->binding) {
                throw new LogicException('Invoice changed during Billium verification.');
            }
            $settled = $this->orchestrator->checkoutAndSettleLockedQuote(
                $current->quote, $current->quoteId, $quoteHash, $revision, $payment, $invoiceId,
            );
            if ($settled['invoice']['id'] !== $invoiceId) {
                throw new LogicException('Settlement returned a different invoice.');
            }
        });
    }

    private function load(string $accountId, string $invoiceId, string $hash, ?string $revision, string $intent): QuoteInvoice
    {
        $customer = $this->accounts[$accountId] ?? throw new LogicException('Missing Billium customer binding.');
        $row = $this->invoices->findInvoice($accountId, $invoiceId);
        $quoteId = $row['quote_id'] ?? throw new LogicException('Missing scoped draft invoice.');
        $locked = $this->quotes->findById($accountId, $quoteId);
        if ($locked === null || $locked['status'] !== 'locked' || $locked['base_revision_id'] !== $revision
            || !hash_equals($locked['quote_jcs_hash'], $hash) || new DateTimeImmutable($locked['expires_at']) <= new DateTimeImmutable()) {
            throw new LogicException('The pricing quote is stale or no longer available.');
        }
        $input = $locked['request_payload'];
        $input['account_id'] = $accountId;
        $input['lock_quote'] = false;
        $breakdown = $this->calculator->calculate($input);
        if (!hash_equals($breakdown->quoteJcsHash, $hash)) {
            throw new LogicException('Quoted terms have changed.');
        }

        return new QuoteInvoice(
            $row, $breakdown, $this->scope, $this->tenant, $customer['billingAccountRef'],
            $customer['customerRef'], $customer['sourceAuthority'], $intent,
        );
    }

    /** @param list<string> $bindings */
    private function requireUpdate(string $sql, array $bindings): void
    {
        if ($this->db->update($sql, $bindings) !== 1) {
            throw new LogicException('Invoice was already processed or its binding changed.');
        }
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function transaction(string $accountId, Closure $callback): mixed
    {
        if ($this->db->transactionLevel() !== 0 || !isset($this->accounts[$accountId])) {
            throw new LogicException('Billium needs a mapped account and a separate transaction boundary.');
        }

        return $this->db->transaction(function () use ($accountId, $callback) {
            $this->db->selectOne("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId], false);

            return $callback();
        });
    }
}
