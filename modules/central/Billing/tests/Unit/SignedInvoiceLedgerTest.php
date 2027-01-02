<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\QuoteInvoice;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Billium\SignedInvoiceLedger;
use FlexCrm\Modules\Billing\Tests\Support\QuoteInvoiceFixture;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

require_once dirname(__DIR__).'/Support/QuoteInvoiceFixture.php';

final class SignedInvoiceLedgerTest extends TestCase
{
    public function testFullyAllocatedSinglePaymentMatchesTheIssuedQuote(): void
    {
        $invoice = QuoteInvoiceFixture::make();
        $digest = $this->ledger($invoice, 'paid')->confirm($invoice, 'op-flexcrm');
        self::assertMatchesRegularExpression('/^sha256:[a-f0-9]{64}$/D', $digest);
    }

    /** @return iterable<string,array{string}> */
    public static function mismatches(): iterable
    {
        foreach (['signature', 'digest', 'result digest', 'seller', 'account', 'invoice', 'authority', 'operation',
            'invoice revision', 'payment revision', 'allocation revision', 'overflow',
            'intent', 'customer', 'quote', 'amount', 'currency', 'unpaid', 'no payment', 'pending', 'refunded',
            'partial', 'held', 'quarantined', 'credit', 'unallocated', 'other line', 'reconciliation'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('mismatches')]
    public function testUnverifiedOrUnrelatedPaymentNeverAuthorizesSettlement(string $case): void
    {
        $invoice = QuoteInvoiceFixture::make();
        $ledger = $this->ledger($invoice, $case);
        $this->expectException(UnexpectedValueException::class);
        $ledger->confirm($invoice, 'op-flexcrm');
    }

    public function testInspectionChecksTheFrozenInvoiceWithoutIssuingOrSettling(): void
    {
        $invoice = QuoteInvoiceFixture::make();
        $row = QuoteInvoiceFixture::row($invoice->quote);
        $ledger = $this->ledger($invoice, 'inspect');
        self::assertSame(['status' => 'issued', 'revision' => 2, 'openMinor' => '12000', 'currency' => 'RUB'],
            $ledger->inspect($invoice->scope, $invoice->account, $row, $invoice->binding));
    }

    /** @return iterable<string,array{string}> */
    public static function inspectionMismatches(): iterable
    {
        foreach (['binding', 'customer', 'invoice', 'line', 'tax', 'quote', 'total', 'environment'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('inspectionMismatches')]
    public function testInspectionRejectsAnotherBindingOrDifferentPostedTerms(string $case): void
    {
        $invoice = QuoteInvoiceFixture::make();
        $row = QuoteInvoiceFixture::row($invoice->quote);
        $account = $invoice->account;
        $binding = $invoice->binding;
        match ($case) {
            'binding' => $binding = QuoteInvoice::digest(['other']),
            'customer' => $account = 'other',
            'invoice' => $row['id'] = 'another',
            'line' => $row['lines_json'][0]['gross_minor'] = 1,
            'tax' => $row['lines_json'][0]['vat_minor'] = 1,
            'quote' => $row['quote_id'] = 'different',
            'total' => $row['total_net_minor'] = 1,
            'environment' => $row['environment'] = 'live',
            default => self::fail('Unknown invoice inspection scenario.'),
        };
        $this->expectException(UnexpectedValueException::class);
        $this->ledger($invoice, 'inspect')->inspect($invoice->scope, $account, $row, $binding);
    }

    private function ledger(QuoteInvoice $invoice, string $case): SignedInvoiceLedger
    {
        $server = random_bytes(32);
        $client = random_bytes(32);
        $public = static fn (string $seed): string => bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        $signer = new SignatureKeys('server', bin2hex($server), 'client', $public($client), 'request');
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake(static function (Request $request) use ($signer, $case, $invoice) {
            self::assertSame('https://ledger.test/billium/v1/sellers/seller-a/receivable-queries', $request->url());
            self::assertTrue($request->hasHeader(SignatureKeys::HEADER));
            $query = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($case === 'inspect') {
                self::assertSame('readInvoice', $query['query']['operation']);
                self::assertArrayNotHasKey('command', $query);
                $body = $invoice->scope + ['schema' => 'ledger.invoice.v1', 'result' => QuoteInvoiceFixture::snapshot($invoice)];
            } else {
                self::assertSame('readAllocationDistribution', $query['query']['operation']);
                self::assertSame('op-flexcrm', $query['query']['input']['operationRef']);
                self::assertSame('embedded-commerz', $query['query']['input']['sourceAuthority']);
                self::assertSame($invoice->id, $query['query']['input']['invoiceRef']);
                $body = $invoice->scope + ['schema' => 'billium.allocation_distribution.v1', 'result' => QuoteInvoiceFixture::view($invoice, $case)];
            }
            if ($case === 'seller') {
                $body['sellerRef'] = 'someone-else';
            }
            $body['digest'] = QuoteInvoice::digest($body);
            if ($case === 'digest') {
                $body['digest'] = QuoteInvoice::digest(['wrong']);
            }
            $bytes = (new JcsCanonicalizer())->canonicalizeValue($body, true);

            return Factory::response($bytes, 200, [
                SignatureKeys::HEADER => $signer->sign($case === 'signature' ? '{}' : $bytes),
                'Content-Type' => 'application/json',
            ]);
        });

        return new SignedInvoiceLedger(new SignedTransport(
            $http, 'https://ledger.test', 'client', bin2hex($client), 'server', $public($server),
            ['tenant' => $invoice->tenant, 'installation_ref' => 'inst-test', 'seller_ref' => 'seller-a', 'environment' => 'test'],
        ), new PostgresConnection(static fn () => throw new LogicException('Local SQL is forbidden in this test.')));
    }
}
