<?php

declare(strict_types=1);

use Billium\Laravel\ProblemException;
use Billium\Laravel\Wire\SignedTransport;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\SignedInvoiceLedger;
use FlexCrm\Modules\Billing\Tests\Support\QuoteInvoiceFixture;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Client\Factory;

$root = dirname(__DIR__, 2);
require $root.'/apps/central/vendor/autoload.php';
require $root.'/modules/central/Billing/tests/Support/QuoteInvoiceFixture.php';

// A disposable loopback seller with synthetic keys. Never use a deployment config.
$origin = (string) getenv('BILLIUM_ORIGIN');
if (preg_match('~\Ahttp://127\.0\.0\.1:[1-9]\d{0,4}\z~', $origin) !== 1
    || getenv('BILLIUM_TENANT_ID') !== QuoteInvoiceFixture::TENANT
    || getenv('BILLIUM_INSTALLATION_REF') !== 'inst-test'
    || getenv('BILLIUM_SELLER_REF') !== 'seller-a'
    || getenv('BILLIUM_ENVIRONMENT') !== 'test') {
    throw new LogicException('Expected disposable Billium seller.');
}
$transport = new SignedTransport(
    new Factory(), $origin, (string) getenv('BILLIUM_CLIENT_KID'), (string) getenv('BILLIUM_CLIENT_SEED'),
    (string) getenv('BILLIUM_SERVER_KID'), (string) getenv('BILLIUM_SERVER_PUBLIC_KEY'),
    ['tenant' => QuoteInvoiceFixture::TENANT, 'installation_ref' => 'inst-test', 'seller_ref' => 'seller-a', 'environment' => 'test'],
);
$ledger = new SignedInvoiceLedger($transport, new PostgresConnection(static fn () => throw new LogicException('No local SQL in HTTP smoke.')));
$invoice = QuoteInvoiceFixture::make(getenv('BILLIUM_SOURCE_AUTHORITY') ?: 'embedded-commerz', getenv('BILLIUM_INTENT_REF') ?: 'intent-flexcrm');
$operation = getenv('BILLIUM_OPERATION_REF') ?: 'op-flexcrm';
$step = $argv[1] ?? '';
if ($step === 'issue') {
    $ledger->issue($invoice);
    echo 'issued'.PHP_EOL;
} elseif ($step === 'inspect') {
    $view = $ledger->inspect($invoice->scope, $invoice->account, QuoteInvoiceFixture::row($invoice->quote), $invoice->binding);
    echo json_encode($view, JSON_THROW_ON_ERROR).PHP_EOL;
} elseif ($step === 'unpaid' || $step === 'unallocated') {
    $input = ['billingAccountRef' => $invoice->account, 'invoiceRef' => $invoice->id, 'contractVersion' => 'v1'];
    [, $reply] = $transport->post('/billium/v1/sellers/seller-a/receivable-queries', (new JcsCanonicalizer())->canonicalizeValue(
        $invoice->scope + ['schema' => 'ledger.receivable.query.v1',
            'query' => ['operation' => 'readAllocationDistribution', 'input' => $input]], true,
    ));
    $view = $reply->object('result');
    $view->expect('invoiceRef', $invoice->id);
    $view->expect('invoiceStatus', 'issued');
    $view->expect('reconciliationStatus', 'pending_allocation');
    $view->object('invoiceRemaining')->expect('minor', '12000');
    if ($view->boolean('issuanceAllowed')) {
        throw new LogicException('Unpaid invoice must not allow issuance.');
    }
    $payment = $view->optionalObject('payment');
    if (($payment === null) !== ($step === 'unpaid')) {
        throw new LogicException('Payment observation in unexpected state.');
    }
    $payment?->object('allocated')->expect('minor', '0');
    $payment?->object('captured')->expect('minor', '12000');
    try {
        $ledger->confirm($invoice, $operation);
        throw new LogicException('Unpaid invoice settled.');
    } catch (ProblemException $problem) {
        // Single-seller sign_outcome masks unknown operation references on the HTTP boundary.
        // This is admissible only after a signed, scoped read proved no payment exists.
        if ($payment !== null || $problem->status !== 403 || $problem->problemCode !== 'billium.auth.denied') {
            throw $problem;
        }
    } catch (UnexpectedValueException $problem) {
        if ($payment === null || $problem->getMessage() !== 'Unexpected Billium field invoiceStatus.') {
            throw $problem;
        }
    }
    echo $step.PHP_EOL;
} elseif ($step === 'settle') {
    echo $ledger->confirm($invoice, $operation).PHP_EOL;
} else {
    throw new InvalidArgumentException('Expected issue, inspect, unpaid, unallocated or settle.');
}
