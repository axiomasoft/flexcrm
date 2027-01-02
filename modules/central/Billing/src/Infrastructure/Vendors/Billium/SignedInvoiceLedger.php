<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium;

use Billium\Laravel\Wire\JsonObject;
use Billium\Laravel\Wire\SignedTransport;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use Illuminate\Database\ConnectionInterface;
use UnexpectedValueException;

/** @phpstan-import-type InvoiceRecord from InvoiceRepository */
final readonly class SignedInvoiceLedger
{
    private const string VIEW = 'billium.allocation_distribution.v1';

    public function __construct(
        private SignedTransport $transport,
        private ConnectionInterface $connection,
    ) {}

    /** @return non-empty-string Signed invoice issue receipt, after the settlement target is bound. */
    public function issue(QuoteInvoice $invoice): string
    {
        $account = ['billingAccountRef' => $invoice->account];
        $document = $account + ['invoiceRef' => $invoice->id];
        $lines = [];
        $commands = [];
        foreach ($invoice->lines as $line) {
            $lines[] = ['obligationRef' => $line['obligationRef'], 'taxMinor' => $line['taxMinor']];
            $commands[] = $this->command($invoice, 'recordObligation', $account + [
                'obligationRef' => $line['obligationRef'], 'basisRef' => $line['basisRef'],
                'componentRef' => $line['componentRef'], 'customerRef' => $invoice->customer,
                'termsDigest' => 'sha256:'.$invoice->quote->quoteJcsHash,
                'money' => ['currency' => $invoice->currency, 'minor' => $line['minor']],
            ]);
        }
        $draft = $this->command($invoice, 'createInvoice', $document + [
            'customerRef' => $invoice->customer, 'lines' => $lines, 'snapshot' => [
                'quoteRef' => $invoice->quoteId, 'bindingDigest' => $invoice->binding,
            ],
        ]);
        $issue = $this->command($invoice, 'issueInvoice', $document + ['expectedRevision' => 1]);
        $intent = $this->command($invoice, 'declareSettlementIntent', $account + [
            'businessIntentRef' => $invoice->intent, 'currency' => $invoice->currency,
            'obligationRefs' => array_column($lines, 'obligationRef'), 'policyVersion' => 'pro_rata_open/1',
        ]);

        foreach ($commands as $position => $command) {
            $result = $this->receipt($invoice, $command, 'ledger.obligation')->object('result');
            $result->expect('obligation_ref', $invoice->lines[$position]['obligationRef']);
            self::check($result->integer('revision') === 1);
        }
        $created = $this->receipt($invoice, $draft, 'ledger.invoice_create')->object('result');
        $created->expect('invoice_ref', $invoice->id);
        $created->expect('status', 'draft');
        $created->expect('total_minor', $invoice->total);
        self::check($created->integer('revision') === 1);

        $issued = $this->receipt($invoice, $issue, 'ledger.invoice_issue');
        $result = $issued->object('result');
        $result->expect('invoice_ref', $invoice->id);
        $result->expect('billing_account_ref', $invoice->account);
        $result->expect('total_minor', $invoice->total);
        $result->expect('currency', $invoice->currency);
        self::check($result->integer('revision') === 2 && in_array($result->string('status'), ['issued', 'partially_paid', 'paid'], true));
        $target = $this->receipt($invoice, $intent, 'ledger.settlement_intent')->object('result');
        $target->expect('business_intent_ref', $invoice->intent);
        self::check($target->integer('revision') === 1);

        $receipt = $issued->string('receiptRef');

        return $receipt !== '' ? $receipt : throw new UnexpectedValueException('Missing Billium issue receipt.');
    }

    /**
     * Compare the frozen invoice, even if its quote has expired. A balance is never payment evidence.
     *
     * @param array{sellerRef:string,installationRef:string,environment:string} $scope
     * @param InvoiceRecord $row
     * @return array{status:string,revision:int,openMinor:string,currency:string}
     */
    public function inspect(array $scope, string $account, array $row, string $binding): array
    {
        $quote = $row['quote_id'] ?? throw new UnexpectedValueException('Missing invoice quote.');
        self::check($row['seller_ref'] === $scope['sellerRef'] && $row['environment'] === $scope['environment']
            && $row['lines_json'] !== [] && preg_match('/^sha256:[a-f0-9]{64}$/D', $binding) === 1);
        $input = ['billingAccountRef' => $account, 'invoiceRef' => $row['id']];
        $body = $this->post($scope, 'receivable-queries', 'ledger.invoice.v1', (new JcsCanonicalizer())->canonicalizeValue(
            $scope + ['schema' => 'ledger.receivable.query.v1', 'query' => ['operation' => 'readInvoice', 'input' => $input]], true,
        ));
        $view = $body->object('result');
        $view->expect('billingAccountRef', $account);
        $view->expect('invoiceRef', $row['id']);
        $snapshot = $view->object('snapshot');
        $snapshot->expect('quoteRef', $quote);
        $snapshot->expect('bindingDigest', $binding);
        $currency = $row['currency'];
        self::money($view, $currency, [
            'total' => (string) $row['total_gross_minor'], 'tax' => (string) $row['total_vat_minor'],
            'subtotal' => (string) $row['total_net_minor'],
        ]);
        $lines = $view->objectList('lines');
        self::check(count($lines) === count($row['lines_json']));
        foreach ($lines as $index => $line) {
            $expected = $row['lines_json'][$index];
            self::check(is_int($expected['gross_minor'] ?? null) && is_int($expected['vat_minor'] ?? null));
            $line->expect('obligationRef', QuoteInvoice::obligationRef($quote, $index));
            self::money($line, $currency, ['amount' => (string) $expected['gross_minor'], 'tax' => (string) $expected['vat_minor']]);
        }
        $status = $view->string('status');
        $revision = $view->integer('revision');
        $open = $view->object('open');
        $open->expect('currency', $currency);
        $minor = $open->string('minor');
        self::check($revision > 0 && in_array($status, ['draft', 'issued', 'partially_paid', 'paid', 'uncollectible'], true)
            && preg_match('/^(0|[1-9][0-9]*)$/D', $minor) === 1 && (string) (int) $minor === $minor);

        return ['status' => $status, 'revision' => $revision, 'openMinor' => $minor, 'currency' => $currency];
    }

    /** Exact, fully paid single-payment settlement. Never treat a credit note or a zero balance as payment. */
    public function confirm(QuoteInvoice $invoice, string $operation): string
    {
        QuoteInvoice::reference($operation);
        $input = [
            'contractVersion' => 'v1', 'billingAccountRef' => $invoice->account, 'invoiceRef' => $invoice->id,
            'sourceAuthority' => $invoice->authority, 'operationRef' => $operation, 'splitPolicy' => 'require_full_invoice',
        ];
        $body = $this->post($invoice->scope, 'receivable-queries', self::VIEW, (new JcsCanonicalizer())->canonicalizeValue(
            $invoice->scope + ['schema' => 'ledger.receivable.query.v1',
                'query' => ['operation' => 'readAllocationDistribution', 'input' => $input]], true,
        ));
        $view = $body->object('result');
        $view->expect('schema', self::VIEW);
        self::digest($view);
        $view->expect('contractVersion', 'v1');
        $view->expect('billingAccountRef', $invoice->account);
        $view->expect('invoiceRef', $invoice->id);
        $view->expect('currency', $invoice->currency);
        $view->expect('splitPolicy', 'require_full_invoice');
        $view->expect('invoiceStatus', 'paid');
        $view->expect('reconciliationStatus', 'clear');
        $fields = $view->fields();
        self::check($view->boolean('conservationOk') && $view->boolean('issuanceAllowed')
            && ($fields['waitingLines'] ?? null) === [] && ($fields['reconciliationReasons'] ?? null) === []
            && ($fields['eligibleLines'] ?? null) === array_column($invoice->lines, 'obligationRef'));
        self::money($view, $invoice->currency, ['invoiceTotal' => $invoice->total, 'invoiceRemaining' => '0']);

        $payment = $view->object('payment');
        $payment->expect('sourceAuthority', $invoice->authority);
        $payment->expect('operationRef', $operation);
        $payment->expect('businessIntentRef', $invoice->intent);
        $invoiceRevision = $view->integer('invoiceRevision');
        $paymentRevision = $payment->integer('appliedRevision');
        $sequence = $view->string('distributionRevision');
        self::check($invoiceRevision > 0 && $paymentRevision > 0 && (int) $sequence > 0 && (string) (int) $sequence === $sequence);
        $view->expect('distributionVersion', "v1:$invoiceRevision:$paymentRevision:$sequence");
        self::check(!$payment->boolean('held')
            && !$payment->boolean('pending') && !$payment->boolean('refundMismatch')
            && $payment->integer('quarantinedCount') === 0 && $payment->optionalString('discrepancyReason') === null);
        self::money($payment, $invoice->currency, [
            'captured' => $invoice->total, 'allocated' => $invoice->total, 'refunded' => '0', 'unallocated' => '0',
        ]);
        $lines = $view->objectList('lines');
        self::check(count($lines) === count($invoice->lines));
        foreach ($lines as $position => $line) {
            $expected = $invoice->lines[$position];
            $line->expect('obligationRef', $expected['obligationRef']);
            $line->expect('basisRef', $expected['basisRef']);
            self::check($line->integer('position') === $position && $line->boolean('eligible'));
            self::money($line, $invoice->currency, [
                'total' => $expected['minor'], 'allocated' => $expected['minor'], 'totalAllocated' => $expected['minor'],
                'credited' => '0', 'refunded' => '0', 'remaining' => '0',
            ]);
        }

        return $view->string('digest');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{string,string}
     */
    private function command(QuoteInvoice $invoice, string $operation, array $input): array
    {
        $key = 'invoice:'.$invoice->id.':'.$operation.':'.($input['obligationRef'] ?? '');
        $body = (new JcsCanonicalizer())->canonicalizeValue($invoice->scope + [
            'schema' => 'ledger.receivable.command.v1', 'commandKey' => $key,
            'command' => ['operation' => $operation, 'input' => $input],
        ], true);
        self::check(strlen($body) <= 65536);

        return [$key, $body];
    }

    /** @param array{string,string} $command */
    private function receipt(QuoteInvoice $invoice, array $command, string $class): JsonObject
    {
        [$key, $body] = $command;
        $receipt = $this->post($invoice->scope, 'receivable-commands', 'billium.host.receipt.v1', $body, $key);
        $receipt->expect('receiptClass', $class);

        return $receipt;
    }

    /** @param array{sellerRef:string,installationRef:string,environment:string} $scope */
    private function post(array $scope, string $action, string $schema, string $body, ?string $key = null): JsonObject
    {
        self::check($this->connection->transactionLevel() === 0);
        $path = '/billium/v1/sellers/'.rawurlencode($scope['sellerRef']).'/'.$action;
        [$status, $response] = $this->transport->post($path, $body, $key);
        self::check($status === 200);
        $response->expect('schema', $schema);
        foreach ($scope as $field => $value) {
            $response->expect($field, $value);
        }
        self::digest($response);

        return $response;
    }

    private static function digest(JsonObject $body): void
    {
        $fields = $body->fields();
        unset($fields['digest']);
        $body->expect('digest', QuoteInvoice::digest($fields));
    }

    /** @param array<string,string> $amounts */
    private static function money(JsonObject $body, string $currency, array $amounts): void
    {
        foreach ($amounts as $field => $amount) {
            $value = $body->object($field);
            $value->expect('currency', $currency);
            $value->expect('minor', $amount);
        }
    }

    private static function check(bool $valid): void
    {
        if (!$valid) {
            throw new UnexpectedValueException('Billium invoice or payment evidence is incomplete or inconsistent.');
        }
    }
}
