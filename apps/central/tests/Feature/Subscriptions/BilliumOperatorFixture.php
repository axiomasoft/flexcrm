<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Subscriptions;

use Billium\Laravel\Wire\SignatureKeys;
use DateTimeImmutable;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity\IdentityFeatureHarness;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\BilliumInvoiceWorkflow;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\QuoteInvoice;
use FlexCrm\Modules\Billing\Tests\Support\QuoteInvoiceFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use LogicException;
use PHPUnit\Framework\Assert;
use UnexpectedValueException;

final class BilliumOperatorFixture
{
    public static function exercise(IdentityFeatureHarness $fixture, string $account, string $catalog): void
    {
        $db = $fixture->db;
        $app = $fixture->app;
        $guard = $app->make(StateMachineSqlGuard::class);
        $invoices = new PgInvoiceRepository($db, $guard);
        $calculator = new HamiltonTariffPriceCalculator(new PgPricingQuoteRepository($db, $guard), $invoices);
        $scope = ['sellerRef' => 'flexcrm'] + QuoteInvoiceFixture::SCOPE;
        $invoice = $db->transaction(static function () use ($db, $account, $catalog, $calculator, $invoices, $scope): QuoteInvoice {
            $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$account]);
            $quote = $calculator->calculate(new TariffQuoteRequest(
                accountId: $account, catalogVersionId: $catalog, billingCycle: BillingCycle::Monthly,
                sellerTaxRegime: TaxRegime::Vat22, effectiveAt: new DateTimeImmutable(),
                items: [[
                    'slot_key' => 'pack:ai_credits_1m', 'quantity' => 2, 'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 5000]],
                    'tax_category' => TaxRegime::CATEGORY_USAGE_METERED_POOL, 'revenue_recognition' => 'upon_consumption',
                ]], lockQuote: true,
            ));
            $id = QuoteInvoiceFixture::draft($invoices, $quote);
            $row = $invoices->findInvoice($account, $id) ?? throw new LogicException('Draft missing.');

            return new QuoteInvoice($row, $quote, $scope, QuoteInvoiceFixture::TENANT, 'account-1', 'buyer-1', 'embedded-commerz', 'intent-flexcrm');
        });

        $seedFile = tmpfile();
        $bindings = tmpfile();
        $client = random_bytes(32);
        $server = random_bytes(32);
        $public = static fn (string $seed): string => bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        $signer = new SignatureKeys('server', bin2hex($server), 'client', $public($client), 'request');
        fwrite($seedFile, bin2hex($client));
        fwrite($bindings, json_encode([$account => [
            'billingAccountRef' => $invoice->account, 'customerRef' => $invoice->customer, 'sourceAuthority' => $invoice->authority,
        ]], JSON_THROW_ON_ERROR));
        $app['config']->set('billium_ledger', [
            'origin' => 'https://ledger.test', 'tenant' => $invoice->tenant, 'seller_ref' => 'flexcrm',
            'installation_ref' => 'inst-test', 'client_kid' => 'client', 'client_seed_file' => stream_get_meta_data($seedFile)['uri'],
            'server_kid' => 'server', 'server_key_hex' => $public($server), 'accounts_file' => stream_get_meta_data($bindings)['uri'],
        ]);
        $paid = false;
        $calls = [];
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static function (Request $request) use ($db, $invoice, $signer, &$calls, &$paid) {
            Assert::assertSame(0, $db->transactionLevel());
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? $body['query']['operation'];
            $calls[] = $op;
            if ($op === 'readAllocationDistribution') {
                $reply = ['schema' => 'billium.allocation_distribution.v1', 'result' => QuoteInvoiceFixture::view($invoice, $paid ? 'paid' : 'held')];
            } elseif ($op === 'readInvoice') {
                Assert::assertSame(['billingAccountRef' => $invoice->account, 'invoiceRef' => $invoice->id], $body['query']['input']);
                $reply = ['schema' => 'ledger.invoice.v1', 'result' => QuoteInvoiceFixture::snapshot($invoice)];
            } else {
                Assert::assertSame([$body['commandKey']], $request->header('Idempotency-Key'));
                $input = $body['command']['input'];
                Assert::assertSame($invoice->account, $input['billingAccountRef']);
                $doc = ['invoice_ref' => $invoice->id, 'total_minor' => $invoice->total];
                [$class, $result] = match ($op) {
                    'recordObligation' => ['ledger.obligation', ['obligation_ref' => $input['obligationRef']]],
                    'createInvoice' => ['ledger.invoice_create', $doc + ['status' => 'draft']],
                    'issueInvoice' => ['ledger.invoice_issue', $doc + ['status' => 'issued', 'billing_account_ref' => $invoice->account, 'currency' => $invoice->currency, 'revision' => 2]],
                    'declareSettlementIntent' => ['ledger.settlement_intent', ['business_intent_ref' => $input['businessIntentRef']]],
                };
                $reply = ['schema' => 'billium.host.receipt.v1', 'receiptClass' => $class,
                    'receiptRef' => 'receipt-'.$op, 'result' => $result + ['revision' => 1]];
            }
            $reply += $invoice->scope;
            $reply['digest'] = QuoteInvoice::digest($reply);
            $bytes = (new JcsCanonicalizer())->canonicalizeValue($reply, true);

            return Factory::response($bytes, 200, [SignatureKeys::HEADER => $signer->sign($bytes), 'Content-Type' => 'application/json']);
        });
        $app->instance(Factory::class, $http);
        $args = ['account' => $account, 'invoice' => $invoice->id, 'quoteHash' => $invoice->quote->quoteJcsHash, 'intent' => $invoice->intent];
        $console = $app->make(Kernel::class);
        Assert::assertSame(0, $console->call('billing:billium-invoice', $args + ['step' => 'issue']), $console->output());
        Assert::assertSame(0, $console->call('billing:billium-invoice', [
            'step' => 'inspect', 'account' => $account, 'invoice' => $invoice->id,
        ]));
        Assert::assertSame($invoice->total, json_decode($console->output(), true, flags: JSON_THROW_ON_ERROR)['openMinor']);
        self::assertProjection($fixture, $invoice, 'unpaid', 0);
        $workflow = $app->make(BilliumInvoiceWorkflow::class);
        $settle = static fn () => $workflow->settle($account, $invoice->id, $invoice->quote->quoteJcsHash, null, $invoice->intent, 'op-flexcrm');
        try {
            $settle();
            Assert::fail('Held payment was accepted.');
        } catch (UnexpectedValueException) {
            self::assertProjection($fixture, $invoice, 'unpaid', 0);
        }
        $paid = true;
        Assert::assertSame(0, $console->call('billing:billium-invoice', $args + ['step' => 'settle', '--payment-operation' => 'op-flexcrm']), $console->output());
        self::assertProjection($fixture, $invoice, 'settled', 2000000);
        try {
            $settle();
            Assert::fail('Replayed settlement was not refused.');
        } catch (LogicException) {
            self::assertProjection($fixture, $invoice, 'settled', 2000000);
        }
        Assert::assertSame(['recordObligation', 'createInvoice', 'issueInvoice', 'declareSettlementIntent',
            'readInvoice', 'readAllocationDistribution', 'readAllocationDistribution'], $calls);
        fclose($seedFile);
        fclose($bindings);
    }

    private static function assertProjection(IdentityFeatureHarness $fixture, QuoteInvoice $invoice, string $status, int $credits): void
    {
        $db = $fixture->db;
        $db->transaction(static function () use ($db, $invoice, $status, $credits): void {
            $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$invoice->quote->accountId]);
            Assert::assertSame($status, $db->scalar('SELECT status FROM billing.billium_ar_invoices WHERE id = ?', [$invoice->id]));
            Assert::assertSame($credits, (int) $db->scalar('SELECT granted_minor FROM ai_metering.ai_credit_accounts WHERE account_id = ?', [$invoice->quote->accountId]));
            Assert::assertSame($credits === 0 ? 0 : 1, (int) $db->scalar('SELECT COUNT(*) FROM billing.billium_subledger_outbox WHERE invoice_id = ?', [$invoice->id]));
        });
    }
}
