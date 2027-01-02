<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Security;

use DateTimeImmutable;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Wire\Client\{WireClient, WireTransportInterface};
use Flex\Wire\Signing\{KeyRingInterface, WireHeaderConfig};
use Flex\Wire\WireProtocol;
use FlexCrm\Modules\Billing\Contracts\{BillingScopeContext, RlsContextScope};
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Tax\{Ffd12VatTagMapper, RuVatCalculator};
use FlexCrm\Modules\Billing\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\{Ffd12CloudKktFiscalDriver, Ffd12ReceiptPayloadBuilder};
use FlexCrm\Modules\Billing\Infrastructure\Payment\{FileSecretsMerchantCredentialsAdapter, RuB2bBankWirePaymentDriver, RuPspPaymentDriver};
use FlexCrm\Modules\Billing\Infrastructure\Payment\{UtcMicrosProviderAbsenceVerifier, VaulterCallbackPayloadArchiveAdapter};
use FlexCrm\Modules\Billing\Infrastructure\Tax\SellerTaxProfileRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class ProviderAbsenceVerifierUtcMicrosTest extends TestCase
{
    private const string KEY = '01234567890123456789012345678901';

    public function test_absence_proof_crosses_msk_midnight_with_exact_utc_microseconds(): void
    {
        $scope = self::scope();
        $binding = self::binding($scope);
        $bindingDigest = UtcMicrosProviderAbsenceVerifier::bindingDigest($binding);
        $path = sys_get_temp_dir().'/p83-proof-'.bin2hex(random_bytes(8));
        mkdir($path.'/proof', 0700, recursive: true);
        $filename = $path.'/proof/'.hash('sha256', json_encode(
            ['installation', 'seller', 'test', 'namespace', 'revision', 'merchant'], JSON_THROW_ON_ERROR,
        )).'.json';
        file_put_contents($filename, json_encode(['absence' => base64_encode(self::KEY)], JSON_THROW_ON_ERROR));
        try {
            [$credentials, $clock] = $this->context($scope, $path);
            $verifier = new UtcMicrosProviderAbsenceVerifier($credentials, $clock);
            $from = new DateTimeImmutable('2025-12-31T23:59:59.999999+03:00');
            $through = new DateTimeImmutable('2026-01-01T00:00:00.000001+03:00');
            $expires = new DateTimeImmutable('2025-12-31T21:03:00.000000Z');
            $shape = [
                'certificateRef' => 'certificate',
                'providerReference' => 'reference',
                'providerNamespace' => 'provider-namespace',
                'providerCompletenessWatermark' => 'complete',
                'coverageFrom' => $from,
                'coverageThrough' => $through,
                'closedDispatchManifestDigest' => 'manifest',
                'retirementProofDigest' => 'retired',
                'egressFenceRef' => 'fence',
                'qualificationEvidenceRef' => 'qualification',
                'issuerRef' => 'provider',
                'signatureDigest' => 'unsigned',
                'expiresAt' => $expires,
            ];
            $canonical = UtcMicrosProviderAbsenceVerifier::canonicalProof($shape, $bindingDigest);
            self::assertStringContainsString('"coverageFrom":"2025-12-31T20:59:59.999999Z"', $canonical);
            self::assertStringContainsString('"coverageThrough":"2025-12-31T21:00:00.000001Z"', $canonical);
            $lookup = json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
            $lookup['signatureDigest'] = hash_hmac('sha256', $canonical, self::KEY);
            self::assertNull($verifier->fromLookup($scope, 404, $lookup, $binding, 'reference'));
            self::assertNull($verifier->fromLookup($scope, 0, null, $binding, 'reference'));
            self::assertNull($verifier->fromLookup($scope, 200, array_replace($lookup, ['status' => 'canceled']), $binding, 'reference'));
            $certificate = $verifier->fromLookup($scope, 200, $lookup, $binding, 'reference');
            self::assertIsArray($certificate);
            self::assertSame('2025-12-31T21:00:00.000001Z', $certificate['coverageThrough']);

            $lookup['coverageThrough'] = '2025-12-31T21:00:00.000002Z';
            $this->expectException(DomainProblem::class);
            $verifier->fromLookup($scope, 200, $lookup, $binding, 'reference');
        } finally {
            unlink($filename);
            rmdir($path.'/proof');
            rmdir($path);
        }
    }

    public function test_payment_lookup_preserves_unknown_outcomes_on_404_timeout_and_cancellation(): void
    {
        $scope = self::scope();
        $path = sys_get_temp_dir().'/p83-lookup-'.bin2hex(random_bytes(8));
        mkdir($path.'/psp', 0700, recursive: true);
        $file = $path.'/psp/'.hash('sha256', 'merchant').'.json';
        $binding = self::binding($scope);
        file_put_contents($file, json_encode([
            'installationRef' => $scope->installationRef,
            'sellerRef' => $scope->sellerRef,
            'environment' => $scope->environment,
            'merchantRevisionRef' => 'revision',
            'merchantAccountRef' => 'merchant',
            'credentialVersionRef' => 'version',
            'purposes' => ['lookup'],
            'continuityProofRef' => 'continuity',
            'endpoints' => [RuPspPaymentDriver::DRIVER => [
                'url' => 'https://psp.test/rpc', 'token' => 'lookup-token', 'responseHmacKey' => base64_encode(self::KEY),
            ]],
        ], JSON_THROW_ON_ERROR));
        try {
            [$credentials, $clock] = $this->context($scope, $path);
            $http = new Factory();
            $calls = 0;
            $http->fake(static function (Request $request) use (&$calls) {
                $calls++;
                self::assertSame('https://psp.test/rpc', $request->url());
                self::assertSame(['Bearer lookup-token'], $request->header('Authorization'));
                $input = $request->data();
                self::assertSame('2025-12-31T21:01:00.000000Z', $input['data']['lookupThrough']);
                $response = json_encode(['status' => 'canceled', 'requestDigest' => hash('sha256', $request->body())], JSON_THROW_ON_ERROR);
                $signature = ['X-Flex-Billing-Signature' => hash_hmac('sha256', $response, self::KEY)];

                return match ($calls) {
                    1 => Factory::response($response, 404, $signature),
                    2 => Factory::failedConnection('timed out'),
                    3 => Factory::response($response, 200, $signature),
                };
            });
            $driver = new RuPspPaymentDriver($credentials, $http, new UtcMicrosProviderAbsenceVerifier($credentials, $clock), $clock);
            $request = [
                'credentialLocator' => 'secret://psp/merchant',
                'merchantRevisionRef' => 'revision',
                'merchantAccountRef' => 'merchant',
                'credentialVersionRef' => 'version',
                'operationRef' => 'operation',
                'providerReference' => 'reference',
                'binding' => $binding,
            ];
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $result = $driver->lookup($scope, $request);
                self::assertSame('unavailable', $result['state']);
                self::assertArrayNotHasKey('absence', $result);
            }
            self::assertSame(3, $calls);
        } finally {
            unlink($file);
            rmdir($path.'/psp');
            rmdir($path);
        }
    }

    public function test_scope_mismatch_blocks_every_driver_method_before_outbound_calls(): void
    {
        $activeScope = self::scope();
        $foreignScope = new BillingScope('tenant', 'installation', 'other-seller', 'test', 'actor', intentOwnerNamespaces: ['namespace']);
        [$credentials, $clock, $db, $scopes] = $this->context($activeScope);
        $http = new Factory();
        $http->preventStrayRequests();
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $wire = new WireClient(new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $this->createStub(KeyRingInterface::class)), $transport, static fn (): array => []);
        $files = new VaulterBillingDocumentStoreAdapter($db, $scopes, $clock, $wire,
            static fn () => throw new \LogicException('Denied calls must not construct a Wire request.'));
        $absence = new UtcMicrosProviderAbsenceVerifier($credentials, $clock);
        $payment = new RuPspPaymentDriver($credentials, $http, $absence, $clock);
        $bank = new RuB2bBankWirePaymentDriver($credentials, $http, $absence, $clock);
        $fiscal = new Ffd12CloudKktFiscalDriver(
            $credentials,
            $payment,
            new Ffd12ReceiptPayloadBuilder(new Ffd12VatTagMapper(), new RuVatCalculator()),
            new SellerTaxProfileRepository($this->createStub(RlsContextScope::class), $scopes),
            new VaulterCallbackPayloadArchiveAdapter($files, $credentials),
            $clock,
        );

        foreach ([$payment, $bank] as $driver) {
            $this->assertDenied([
                fn () => $driver->lookup($foreignScope, []),
                fn () => $driver->request($foreignScope, 'secret://psp/merchant', 'revision', 'merchant', 'version', 'lookup', 'lookup', []),
            ]);
        }
        $this->assertDenied([
            fn () => $fiscal->registerReceipt($foreignScope, ['receiptKind' => 'sale', 'currency' => 'RUB']),
            fn () => $fiscal->findReceipt($foreignScope, ['externalId' => 'ext', 'providerReceiptId' => 'rcpt']),
            fn () => $fiscal->verifyCallback($foreignScope, []),
        ]);
        $http->assertNothingSent();
    }

    /** @param list<callable(): mixed> $operations */
    private function assertDenied(array $operations): void
    {
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Driver accepted a mismatched billing scope.');
            } catch (DomainProblem $error) {
                self::assertStringContainsString('scope', strtolower($error->getMessage()));
            }
        }
    }

    private static function scope(): BillingScope
    {
        return new BillingScope('tenant', 'installation', 'seller', 'test', 'actor', intentOwnerNamespaces: ['namespace']);
    }

    /** @return array<string, mixed> */
    private static function binding(BillingScope $scope): array
    {
        return [
            'installationRef' => $scope->installationRef,
            'sellerRef' => $scope->sellerRef,
            'environment' => $scope->environment,
            'namespace' => $scope->intentOwnerNamespaces[0],
            'merchantRevisionRef' => 'revision',
            'merchantAccountRef' => 'merchant',
            'driverId' => RuPspPaymentDriver::DRIVER,
            'driverVersion' => RuPspPaymentDriver::VERSION,
        ];
    }

    /** @return array{FileSecretsMerchantCredentialsAdapter, ClockInterface, DatabaseManager, BillingScopeContext} */
    private function context(BillingScope $scope, string $mount = '/unconfigured'): array
    {
        $scopes = $this->createStub(BillingScopeContext::class);
        $scopes->method('current')->willReturn($scope);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2025-12-31T21:01:00.000000Z'));
        $container = new Container();
        $db = new DatabaseManager($container, new ConnectionFactory($container));

        return [new FileSecretsMerchantCredentialsAdapter($db, $scopes, $mount), $clock, $db, $scopes];
    }
}
