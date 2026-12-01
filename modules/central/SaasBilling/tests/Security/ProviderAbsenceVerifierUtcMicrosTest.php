<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Security;

use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Data\{AbsenceCertificate, CapabilityDetails, CapabilitySnapshot, DispatchDecision, DriverRequest, ExecutionScope, FrozenBinding};
use Billium\Execution\Data\{LookupRequest, MerchantRevision, MerchantRevisionPolicy, ProviderEvidence, ResolvedCredentials, SecretRef};
use Billium\Execution\Data\Fiscal\{FiscalCallbackEnvelope, FiscalIntentRecord, FiscalLookupRequest, FiscalRegisterRequest};
use Billium\Execution\Enums\{CaptureMode, EffectKind, ProviderEvidenceMode, ProviderLookupState, QualificationMode};
use Billium\Execution\Enums\Fiscal\{FiscalCallbackTrustStrategy, FiscalIntentState, FiscalReceiptKind, FiscalRoute};
use DateTimeImmutable;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Signing\{KeyRingInterface, WireHeaderConfig};
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\{FinancialAdmissionPort, RlsContextScopePort};
use FlexCrm\Modules\SaasBilling\Domain\{BillingAdmissionDeniedException, FinancialAdmissionGuard};
use FlexCrm\Modules\SaasBilling\Domain\Tax\{Ffd12VatTagMapper, RuVatCalculator};
use FlexCrm\Modules\SaasBilling\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal\{Ffd12CloudKktFiscalDriver, Ffd12ReceiptPayloadBuilder};
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\{FileSecretsMerchantCredentialsAdapter, RuB2bBankWirePaymentDriver, RuPspPaymentDriver};
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\{UtcMicrosProviderAbsenceVerifier, VaulterCallbackPayloadArchiveAdapter};
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\SellerTaxProfileRepository;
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
        $binding = self::binding();
        $path = sys_get_temp_dir().'/p83-proof-'.bin2hex(random_bytes(8));
        mkdir($path.'/proof', 0700, recursive: true);
        $filename = $path.'/proof/'.hash('sha256', json_encode(
            ['installation', 'seller', 'test', 'namespace', 'revision', 'merchant'], JSON_THROW_ON_ERROR,
        )).'.json';
        file_put_contents($filename, json_encode(['absence' => base64_encode(self::KEY)], JSON_THROW_ON_ERROR));
        try {
            [$credentials, $clock] = $this->admission(true, $path);
            $verifier = new UtcMicrosProviderAbsenceVerifier($credentials, $clock);
            $from = new DateTimeImmutable('2025-12-31T23:59:59.999999+03:00');
            $through = new DateTimeImmutable('2026-01-01T00:00:00.000001+03:00');
            $expires = new DateTimeImmutable('2025-12-31T21:03:00.000000Z');
            $shape = new AbsenceCertificate('certificate', $binding, 'reference', 'provider-namespace', 'complete',
                $from, $through, 'manifest', 'retired', 'fence', 'qualification', 'provider', 'unsigned', $expires);
            $canonical = UtcMicrosProviderAbsenceVerifier::canonicalProof($shape);
            self::assertStringContainsString('"coverageFrom":"2025-12-31T20:59:59.999999Z"', $canonical);
            self::assertStringContainsString('"coverageThrough":"2025-12-31T21:00:00.000001Z"', $canonical);
            $lookup = json_decode($canonical, true, flags: JSON_THROW_ON_ERROR);
            $lookup['signatureDigest'] = hash_hmac('sha256', $canonical, self::KEY);
            self::assertNull($verifier->fromLookup(404, $lookup, $binding, 'reference'));
            self::assertNull($verifier->fromLookup(0, null, $binding, 'reference'));
            self::assertNull($verifier->fromLookup(200, array_replace($lookup, ['status' => 'canceled']), $binding, 'reference'));
            $certificate = $verifier->fromLookup(200, $lookup, $binding, 'reference');
            self::assertInstanceOf(AbsenceCertificate::class, $certificate);
            self::assertSame('2025-12-31T21:00:00.000001Z', UtcMicrosProviderAbsenceVerifier::formatUtcMicros($certificate->coverageThrough));

            $lookup['coverageThrough'] = '2025-12-31T21:00:00.000002Z';
            $this->expectException(BillingAdmissionDeniedException::class);
            $verifier->fromLookup(200, $lookup, $binding, 'reference');
        } finally {
            unlink($filename);
            rmdir($path.'/proof');
            rmdir($path);
        }
    }

    public function test_payment_lookup_preserves_unknown_outcomes_on_404_timeout_and_cancellation(): void
    {
        $path = sys_get_temp_dir().'/p83-lookup-'.bin2hex(random_bytes(8));
        mkdir($path.'/psp', 0700, recursive: true);
        $file = $path.'/psp/'.hash('sha256', 'merchant').'.json';
        $binding = self::binding();
        file_put_contents($file, json_encode([...get_object_vars($binding->scope), 'merchantRevisionRef' => 'revision',
            'merchantAccountRef' => 'merchant', 'credentialVersionRef' => 'version', 'purposes' => ['lookup'],
            'continuityProofRef' => 'continuity', 'endpoints' => [RuPspPaymentDriver::DRIVER => [
                'url' => 'https://psp.test/rpc', 'token' => 'lookup-token', 'responseHmacKey' => base64_encode(self::KEY),
            ]]], JSON_THROW_ON_ERROR));
        try {
            [$credentials, $clock, , , $container] = $this->admission(true, $path);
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
            $driver = new RuPspPaymentDriver($credentials, $http, new UtcMicrosProviderAbsenceVerifier($credentials, $clock),
                $clock, $this->createStub(MerchantRegistry::class), $container);
            $resolved = new ResolvedCredentials('merchant', 'version', new SecretRef('secret://psp/merchant'),
                'lookup', $clock->now()->modify('+120 seconds'), 'continuity');
            $request = new LookupRequest($binding, 'operation', 'reference', null, $resolved);
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $result = $driver->lookup($request);
                self::assertSame(ProviderLookupState::Unavailable, $result->state);
                self::assertNull($result->absence);
            }
            self::assertSame(3, $calls);
        } finally {
            unlink($file);
            rmdir($path.'/psp');
            rmdir($path);
        }
    }

    public function test_stale_admission_blocks_every_driver_method_before_outbound_calls(): void
    {
        [$credentials, $clock, $db, $callers, $container] = $this->admission(false);
        $http = new Factory();
        $http->preventStrayRequests();
        $transport = $this->createMock(WireTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $wire = new WireClient(new WireProtocol(new WireHeaderConfig('FlexCrm', 'central'),
            $this->createStub(KeyRingInterface::class)), $transport, static fn (): array => []);
        $files = new VaulterBillingDocumentStoreAdapter($db, $callers, $clock, $wire,
            static fn () => throw new \LogicException('Denied calls must not construct a Wire request.'));
        $merchants = $this->createMock(MerchantRegistry::class);
        $merchants->expects(self::never())->method('capabilities');
        $absence = new UtcMicrosProviderAbsenceVerifier($credentials, $clock);
        $payment = new RuPspPaymentDriver($credentials, $http, $absence, $clock, $merchants, $container);
        $bank = new RuB2bBankWirePaymentDriver($credentials, $http, $absence, $clock, $merchants, $container);
        $fiscal = new Ffd12CloudKktFiscalDriver($credentials, $payment, new Ffd12ReceiptPayloadBuilder(new Ffd12VatTagMapper(), new RuVatCalculator()),
            new SellerTaxProfileRepository($this->createStub(RlsContextScopePort::class), $callers),
            new VaulterCallbackPayloadArchiveAdapter($files, $credentials), $clock);
        $binding = self::binding();
        $scope = $binding->scope;
        $now = $clock->now();
        $money = new Money(122, Currency::of('RUB'));
        $secret = new SecretRef('secret://psp/merchant');
        $resolved = new ResolvedCredentials('merchant', 'credential-version', $secret, 'new', $now->modify('+60 seconds'), 'continuity');
        $capabilities = new CapabilitySnapshot('capability', RuPspPaymentDriver::DRIVER, '1', '1', 'merchant',
            [EffectKind::Charge], ['RUB'], ProviderEvidenceMode::CumulativeSnapshot, false, false, false, false, true, false,
            false, null, QualificationMode::ProviderVerified, 'qualification', 'capability-digest',
            new CapabilityDetails('1', false, true, null, null, false, 'eventual', null, CaptureMode::None, false, false,
                false, false, false, true, false, false, false, false, false, false, 'namespace', 'reference', 'manifest'));
        $merchant = new MerchantRevision('revision', $scope, 'merchant', 'provider', RuPspPaymentDriver::DRIVER, '1',
            'capability', 'capability-digest', $secret, 'credential-version', ['RUB'], 'digest', $now, new MerchantRevisionPolicy($now, null, null, '1', 'webhook', 'continuity', 'settlement', 'mandates'));
        $dispatch = new DriverRequest(new DispatchDecision('operation', 'attempt', 1, 1, 'ticket', 'fence', null, 'request-digest'),
            $binding, $capabilities, $money, 'reference', $resolved);
        $lookup = new LookupRequest($binding, 'operation', 'reference', null, $resolved);
        $evidence = new ProviderEvidence('evidence', $scope, 'provider', 'merchant', null, 'digest', 'unknown', '1', $now, [], null);
        $route = FiscalRoute::FiscalDriver;
        $trust = FiscalCallbackTrustStrategy::HmacSignature;
        $intent = new FiscalIntentRecord(1, 'intent', $scope, 'standalone-billium', 'effect', 'operation', 'operation',
            FiscalReceiptKind::Sale, 0, null, 'external', $route, Ffd12CloudKktFiscalDriver::DRIVER, '1', $trust,
            'revision', 'merchant', 'evidence', 1, 'policy', $money, false, [], [], 'payload', FiscalIntentState::Prepared,
            null, null, null, 0, null, $now, $now);

        foreach ([$payment, $bank] as $driver) {
            $this->assertDenied([
                $driver->contractVersion(...), fn () => $driver->execute($dispatch), fn () => $driver->authorize($dispatch),
                fn () => $driver->capture($dispatch), fn () => $driver->voidAuthorization($dispatch), fn () => $driver->refund($dispatch),
                fn () => $driver->lookup($lookup), fn () => $driver->inventory($merchant, $resolved, $now, null),
                fn () => $driver->normalize($evidence, $capabilities),
            ]);
        }
        $this->assertDenied([
            $fiscal->driverId(...), $fiscal->contractVersion(...), $fiscal->capabilities(...),
            fn () => $fiscal->registerReceipt(new FiscalRegisterRequest($intent, $merchant, $resolved, 'external', $route, $money, [])),
            fn () => $fiscal->findReceipt(new FiscalLookupRequest($intent, $merchant, $resolved, 'external', null, $route)),
            fn () => $fiscal->verifyCallback(new FiscalCallbackEnvelope($scope, 'external',
                Ffd12CloudKktFiscalDriver::DRIVER, '1', 'event', $trust, 'signature', [], $now), $intent),
        ]);
        $http->assertNothingSent();
    }

    private function assertDenied(array $operations): void
    {
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Driver accepted an invalid financial admission token.');
            } catch (BillingAdmissionDeniedException $error) {
                self::assertStringContainsString('generation', $error->getMessage());
            }
        }
    }

    private static function binding(): FrozenBinding
    {
        return new FrozenBinding(new ExecutionScope('installation', 'seller', 'test', 'namespace'), 'standalone-billium',
            'business-intent', 'operation', 'revision', 'merchant', RuPspPaymentDriver::DRIVER, '1', 'capability-digest',
            'semantic-digest', '1', null, 'test-context');
    }

    private function admission(bool $valid, string $mount = '/unconfigured'): array
    {
        $callers = $this->createStub(CallerContext::class);
        $callers->method('current')->willReturn(new Caller('seller', 'test', 'installation', 'actor', intentOwnerNamespaces: ['namespace']));
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2025-12-31T21:01:00.000000Z'));
        $token = $this->createStub(FinancialAdmissionPort::class);
        $anchor = ['installationRef' => 'installation', 'ownerSessionRef' => 'session',
            'deploymentGeneration' => 1, 'attachmentGeneration' => 1, 'authorityEpoch' => 1];
        $token->method('currentAnchor')->willReturn($anchor + ['state' => 'active']);
        $token->method('readClaims')->willReturn(array_replace($anchor, ['authorityEpoch' => $valid ? 1 : 2,
            'processRef' => 'process', 'nonce' => 'nonce', 'expiresAt' => '2025-12-31T21:04:00.000000Z', 'permittedModes' => ['active']]));
        $container = new Container();
        $db = new DatabaseManager($container, new ConnectionFactory($container));
        $admission = new VerifyAdmissionTokenHandler($token, new FinancialAdmissionGuard(), $clock, 'process');

        return [new FileSecretsMerchantCredentialsAdapter($db, $callers, $admission, $clock, $mount), $clock, $db, $callers, $container];
    }
}
