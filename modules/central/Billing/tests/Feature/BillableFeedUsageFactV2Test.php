<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use Accredify\JsonCanonicalize\JCS;
use Billium\Laravel\LedgerClient;
use Billium\Laravel\UsageFact;
use Billium\Laravel\UsageSourceClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableLine;

final class BillableFeedUsageFactV2Test extends TestCase
{
    public const string SPACE = '01940000-0000-7000-8000-000000000071';
    public const string WINDOW = '01940000-0000-7000-8000-000000000072';
    public const string OUTBOX = '01940000-0000-7000-8000-000000000073';
    public const string SOURCE = 'tariffler';

    public function test_v2027_credit_contract_is_exact_and_validates_through_laravel_bridge(): void
    {
        $scope = self::scope();
        $line = self::line(self::metricDigest());
        $values = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $jcs = new JcsCanonicalizer();
        $body = (new UsageFactV2Mapper())->map($values, $scope->sellerRef, self::SOURCE, $line->outboxId, $line->digest, null);
        $body['digest'] = 'sha256:'.hash('sha256', $jcs->canonicalizeValue($body, zeroFloat: true));
        $wire = $jcs->canonicalizeValue($body, zeroFloat: true);
        $fact = UsageFact::fromCanonicalJson($wire);

        self::assertSame($scope->sellerRef, $fact->sellerRef);
        self::assertSame(self::SOURCE, $fact->source);
        self::assertSame('one-overage', $fact->factId);
        self::assertSame(1, $fact->revision);
        self::assertSame('1.2525', $body['value']['quantity']);
        self::assertSame(251, self::kopeks($body['value']['quantity']));

        $this->expectException(UnexpectedValueException::class);
        UsageFact::fromCanonicalJson($jcs->canonicalizeValue(array_replace($body, ['schema' => 'usage.fact.v1']), zeroFloat: true));
    }

    public function test_storage_and_seat_overages_use_pinned_credit_conversion(): void
    {
        $scope = self::scope();
        $line = self::line(self::metricDigest());
        $values = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $mapper = new UsageFactV2Mapper();
        foreach (['storage.active_bytes' => 'byte', 'org.seats' => 'seat'] as $meter => $nativeUnit) {
            $fact = $mapper->map(
                array_replace($values, ['meter' => $meter, 'unit' => $nativeUnit]),
                $scope->sellerRef, self::SOURCE, $line->outboxId, $line->digest, null,
            );
            self::assertSame($meter, $fact['metricRef']);
            self::assertSame('credit', $fact['unit']);
            self::assertSame('1.2525', $fact['value']['quantity']);
        }
    }

    public function test_scale_overflow_never_rounds_away_a_fraction_of_credit(): void
    {
        $mapper = new UsageFactV2Mapper();
        self::assertSame('999999999999999999999999.999999999',
            $mapper->creditQuantity('999999999999999999999999.999999999', '1'));
        $this->expectException(InvalidArgumentException::class);
        $mapper->creditQuantity('0.000000001', '0.1');
    }

    public function test_ingester_submits_signed_usage_fact_and_verifies_receipt_digest(): void
    {
        $scope = self::scope();
        $line = self::line(self::metricDigest());
        $requests = [];
        [$ingester] = self::ingester($scope, $requests);

        $receiptRef = $ingester->ingest($scope, $line, self::SOURCE);
        self::assertSame('rcpt-usage-1', $receiptRef);
        self::assertCount(1, $requests);
        self::assertStringEndsWith('/billium/v1/sellers/'.$scope->sellerRef.'/usage/facts/v2', $requests[0]['path']);
        self::assertSame(self::SOURCE.':one-overage:1', $requests[0]['idempotencyKey']);
        self::assertSame('1.2525', $requests[0]['body']['value']['quantity']);
        self::assertSame('credit', $requests[0]['body']['unit']);

        $this->expectException(LogicException::class);
        $ingester->ingest($scope, $line, 'unauthorized-source');
    }

    public static function scope(): BillingScope
    {
        $suffix = bin2hex(random_bytes(8));

        return new BillingScope('tenant', 'install-'.$suffix, 'seller-'.$suffix, 'test', 'p84', [self::SOURCE], ['saas-billing']);
    }

    public static function metricDigest(): string
    {
        return 'sha256:'.hash('sha256', 'ai.credits:metric:v1');
    }

    public static function line(string $metricDigest): BillableLine
    {
        $ref = new Ref('flexcrm', 'usage', self::SOURCE);
        $values = [
            'schema' => 'tariffler.billable-line.v1', 'space' => self::SPACE, 'window_id' => self::WINDOW,
            'out_seq' => '1', 'line_key' => 'one-overage', 'fact_id' => 'one-overage',
            'export_revision' => '1', 'unit' => 'credit', 'meter' => 'ai.credits', 'quantity' => '12525',
            'mapping_ref' => 'mapping', 'predecessor_digest' => null, 'commercial_basis' => 'basis',
            'from' => '2026-10-01T00:00:00Z', 'until' => '2026-11-01T00:00:00Z',
            'commercial_mapping' => [
                'metricVersion' => '1', 'metricDigest' => $metricDigest, 'customerRef' => 'customer', 'billingAccountRef' => 'payer',
                'subjectRef' => 'subject', 'componentRef' => 'component', 'agreementRef' => 'agreement', 'agreementRevision' => 1,
                'periodRef' => 'october', 'periodStart' => '2026-10-01T00:00:00Z', 'periodEnd' => '2026-11-01T00:00:00Z',
                'normalizationRef' => 'mapping', 'creditsPerUnit' => '0.0001',
            ],
        ];
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode($values, JSON_THROW_ON_ERROR), zeroFloat: true);

        return new BillableLine(self::SPACE, self::OUTBOX, self::WINDOW, '1', 'one-overage', $ref, 'one-overage',
            '1', 'mapping', '12525', $payload, hash('sha256', $payload));
    }

    /**
     * @param list<array{path: string, idempotencyKey: string|null, body: array<string, mixed>}> $requests
     * @return array{BilliumUsageFactV2Ingester, LedgerClient, UsageSourceClient}
     */
    public static function ingester(BillingScope $scope, array &$requests): array
    {
        $clientSeed = str_repeat('22', 32);
        $serverPair = sodium_crypto_sign_keypair();
        $serverSeed = bin2hex(substr(sodium_crypto_sign_secretkey($serverPair), 0, 32));
        $serverPub = bin2hex(sodium_crypto_sign_publickey($serverPair));
        $seedBytes = hex2bin($clientSeed);
        assert(is_string($seedBytes) && $seedBytes !== '');
        $clientPub = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seedBytes)));
        $serverKeys = new SignatureKeys('server-1', $serverSeed, 'client-1', $clientPub, 'request');

        $http = new Factory();
        $http->fake(static function (Request $request) use (&$requests, $serverKeys, $scope) {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $requests[] = [
                'path' => $path,
                'idempotencyKey' => $request->header('Idempotency-Key')[0] ?? null,
                'body' => $body,
            ];
            if (str_ends_with($path, '/usage/facts/v2')) {
                $response = (new JCS)->canonicalizeValue([
                    'schema' => 'usage.receipt.v2',
                    'result' => 'accepted',
                    'sellerRef' => $scope->sellerRef,
                    'source' => $body['source'],
                    'factId' => $body['factId'],
                    'revision' => $body['revision'],
                    'factDigest' => $body['digest'],
                    'receiptRef' => 'rcpt-usage-'.count($requests),
                    'digest' => 'sha256:'.hash('sha256', $request->body()),
                ]);
            } else {
                $window = $body['record']['window'];
                $result = [
                    'receiptClass' => 'usage.window_observed',
                    'receiptRef' => 'rcpt-window-'.count($requests),
                    'sourceRef' => $window['sourceRef'],
                    'manifestDigest' => $window['manifestDigest'],
                    'generation' => $window['generation'],
                    'evidenceSeq' => '1',
                    'importedThrough' => $window['importedThrough'],
                ];
                $envelopeFields = [
                    'schema' => 'usage.source.receipt.v1',
                    'installationRef' => $scope->installationRef,
                    'sellerRef' => $scope->sellerRef,
                    'environment' => $scope->environment,
                    'result' => $result,
                ];
                $response = (new JCS)->canonicalizeValue($envelopeFields + [
                    'digest' => 'sha256:'.hash('sha256', (new JCS)->canonicalizeValue($envelopeFields)),
                ]);
            }

            return Factory::response($response, 200, [
                'Content-Type' => 'application/json',
                SignatureKeys::HEADER => $serverKeys->sign($response),
            ]);
        });
        $transport = new SignedTransport($http, 'https://billium.test', 'client-1', $clientSeed, 'server-1', $serverPub, [
            'tenant' => 'tenant',
            'installation_ref' => $scope->installationRef,
            'seller_ref' => $scope->sellerRef,
            'environment' => $scope->environment,
        ]);
        $ledger = new LedgerClient($transport, $scope->installationRef, $scope->environment, $scope->sellerRef);
        $sources = new UsageSourceClient($ledger);
        $db = new class extends DatabaseManager {
            public function __construct() {}
            public function getConnections(): array
            {
                return [];
            }
        };

        return [new BilliumUsageFactV2Ingester($db, $ledger, $sources, new JcsCanonicalizer(), new UsageFactV2Mapper()), $ledger, $sources];
    }

    public static function kopeks(string $quantity): int
    {
        return BigDecimal::of($quantity)->multipliedBy('200')->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
