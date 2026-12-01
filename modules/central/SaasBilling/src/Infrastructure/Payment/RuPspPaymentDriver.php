<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Payment;

use Billium\Contracts\Data\Money;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\PaymentDriver;
use Billium\Execution\Contracts\PaymentDrivers;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\InventoryPage;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;

class RuPspPaymentDriver implements PaymentDriver, PaymentDrivers
{
    public const string DRIVER = 'ru_psp';
    public const string VERSION = '1';

    public function __construct(
        protected readonly FileSecretsMerchantCredentialsAdapter $credentials,
        private readonly Factory $http,
        private readonly UtcMicrosProviderAbsenceVerifier $absence,
        private readonly ClockInterface $clock,
        private readonly MerchantRegistry $merchants,
        private readonly Container $container,
    ) {}

    public function resolve(string $driverId, string $contractVersion): PaymentDriver
    {
        if ($contractVersion !== self::VERSION) {
            throw new InvalidArgumentException('Unknown Russian payment driver contract version.');
        }

        return match ($driverId) {
            self::DRIVER => $this->container->make(self::class),
            RuB2bBankWirePaymentDriver::DRIVER => $this->container->make(RuB2bBankWirePaymentDriver::class),
            default => throw new InvalidArgumentException('Unknown Russian payment driver.'),
        };
    }

    public function capabilities(MerchantRevision $merchant): CapabilitySnapshot
    {
        $this->credentials->assertAdmitted($merchant->scope);
        $driver = $this->resolve($merchant->driverId, $merchant->driverContractVersion);
        $snapshot = $this->merchants->capabilities($merchant->capabilitySnapshotRef);
        if (($merchant->scope->environment === 'live' && $snapshot->qualificationMode !== \Billium\Execution\Enums\QualificationMode::ProviderVerified)
            || $snapshot->driverId !== $merchant->driverId || $snapshot->driverContractVersion !== $driver->contractVersion()
            || $snapshot->digest !== $merchant->capabilityDigest || $snapshot->merchantAccountRef !== $merchant->merchantAccountRef) {
            throw new RuntimeException('Payment capability does not match the immutable merchant revision.');
        }

        return $snapshot;
    }

    public function contractVersion(): string
    {
        $this->credentials->assertAdmitted();

        return self::VERSION;
    }

    public function execute(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Charge);
    }

    public function authorize(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Authorize);
    }

    public function capture(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Capture);
    }

    public function voidAuthorization(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::VoidAuthorization);
    }

    public function refund(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->dispatch($driverRequest, EffectKind::Refund);
    }

    public function lookup(LookupRequest $lookupRequest): ProviderLookupResult
    {
        $binding = $lookupRequest->binding;
        $this->credentials->assertAdmitted($binding->scope);
        $this->checkBinding($binding);
        if (!in_array($lookupRequest->credentials->purpose, ['lookup', 'reconciliation'], true)) {
            throw new RuntimeException('Credential purpose does not permit a payment lookup.');
        }
        $selectors = $this->selectors($binding, $lookupRequest->operationRef, $lookupRequest->providerReference);
        $data = $this->request($binding->scope, $binding->merchantRevisionRef, $binding->merchantAccountRef,
            $lookupRequest->credentials, 'lookup', [...$selectors, 'providerOperationId' => $lookupRequest->providerOperationId,
                'lookupThrough' => UtcMicrosProviderAbsenceVerifier::formatUtcMicros($this->clock->now())]);
        if (($data['status'] ?? null) === 'certified_absent') {
            $capability = $this->capabilities($this->originalMerchant($binding));
            if ($capability->absenceCertification && $capability->digest === $binding->capabilityDigest
                && ($data['providerNamespace'] ?? null) === $capability->details->lookupNamespace
                && ($data['qualificationEvidenceRef'] ?? null) === $capability->qualificationEvidenceRef) {
                $absence = $this->absence->fromLookup(200, $data, $binding, $lookupRequest->providerReference);
                if ($absence !== null) {
                    return new ProviderLookupResult(ProviderLookupState::CertifiedAbsent, null, null, $absence, null, null);
                }
            }

            return new ProviderLookupResult(ProviderLookupState::Unavailable, null, null, null, 'provider_absence_unconfirmed', null);
        }

        return $this->result($data, $binding, $selectors, knownId: $lookupRequest->providerOperationId);
    }

    public function inventory(MerchantRevision $merchantRevision, ResolvedCredentials $resolvedCredentials, DateTimeImmutable $from, ?string $cursor): InventoryPage
    {
        $this->credentials->assertAdmitted($merchantRevision->scope);
        $capability = $this->capabilities($merchantRevision);
        if ($merchantRevision->driverId !== static::DRIVER || !$capability->details->settlementListing
            || !in_array($resolvedCredentials->purpose, ['lookup', 'reconciliation'], true)) {
            throw new RuntimeException('The authenticated merchant cannot read provider inventory.');
        }
        $page = $this->request($merchantRevision->scope, $merchantRevision->revisionRef, $merchantRevision->merchantAccountRef,
            $resolvedCredentials, 'inventory', ['from' => UtcMicrosProviderAbsenceVerifier::formatUtcMicros($from), 'cursor' => $cursor]);
        if (!is_array($page['items'] ?? null) || !array_is_list($page['items'])
            || ($page['capabilityDigest'] ?? null) !== $capability->digest) {
            throw new RuntimeException('Provider inventory is unavailable or does not match the qualified account.');
        }
        $evidence = [];
        foreach ($page['items'] as $item) {
            $frame = $this->evidence($item, $merchantRevision->scope);
            if (($frame->sanitizedPayload['material']['merchantRevisionRef'] ?? null) !== $merchantRevision->revisionRef
                || $frame->providerId !== $merchantRevision->providerId) {
                throw new RuntimeException('Inventory item differs from the original merchant revision.');
            }
            $this->normalize($frame, $capability);
            $evidence[] = $frame;
        }
        $complete = ($page['complete'] ?? false) === true && $capability->inventoryComplete;

        return new InventoryPage($evidence, $page['nextCursor'] ?? null, $complete ? self::field($page, 'watermark') : null,
            $complete, $merchantRevision->merchantAccountRef, $capability->qualificationEvidenceRef);
    }

    public function normalize(ProviderEvidence $providerEvidence, CapabilitySnapshot $capabilitySnapshot): MaterialSnapshot
    {
        $this->credentials->assertAdmitted($providerEvidence->scope);
        $material = $providerEvidence->sanitizedPayload['material'] ?? null;
        $signature = $providerEvidence->sanitizedPayload['signature'] ?? null;
        if (!is_array($material) || !is_string($signature) || $providerEvidence->handlerContractVersion !== self::VERSION
            || $capabilitySnapshot->driverId !== static::DRIVER || $capabilitySnapshot->driverContractVersion !== self::VERSION
            || ($material['schema'] ?? null) !== 'flexcrm.ru.payment-material.v1' || ($material['driverId'] ?? null) !== static::DRIVER
            || ($material['capabilityDigest'] ?? null) !== $capabilitySnapshot->digest
            || ($material['merchantAccountRef'] ?? null) !== $capabilitySnapshot->merchantAccountRef
            || ($material['merchantAccountRef'] ?? null) !== $providerEvidence->merchantAccountRef
            || ($material['providerId'] ?? null) !== $providerEvidence->providerId
            || ($material['providerEventId'] ?? null) !== $providerEvidence->providerEventId
            || self::canonical($material['scope'] ?? null) !== self::canonical($providerEvidence->scope)) {
            throw new RuntimeException('Payment evidence differs from the qualified account or scope.');
        }

        $canonical = self::canonical($material);
        $digest = hash('sha256', $canonical);
        $key = $this->credentials->proofKey($providerEvidence->scope, self::field($material, 'merchantRevisionRef'),
            $providerEvidence->merchantAccountRef, 'payment_material');
        if (!hash_equals($digest, $providerEvidence->payloadDigest) || !hash_equals(hash_hmac('sha256', $canonical, $key), $signature)) {
            throw new RuntimeException('Payment evidence HMAC or digest does not verify.');
        }
        $currency = self::field($material, 'currency');
        $kind = EffectKind::from(self::field($material, 'kind'));
        if ($currency !== 'RUB' || !in_array($currency, $capabilitySnapshot->currencies, true)
            || !in_array($kind, $capabilitySnapshot->supportedEffects, true)) {
            throw new RuntimeException('Payment evidence uses an unqualified currency or effect.');
        }
        $status = self::field($material, 'status');
        $status = $status === 'canceled' ? 'unknown' : $status;
        if (!in_array($status, ['succeeded', 'declined', 'failed', 'no_effect', 'pending', 'unknown'], true)) {
            throw new RuntimeException('Unknown provider material status.');
        }

        return new MaterialSnapshot(self::field($material, 'operationRef'), $kind, $providerEvidence->merchantAccountRef, $currency,
            Money::fromWire($material['authorized'] ?? null), Money::fromWire($material['captured'] ?? null),
            Money::fromWire($material['refunded'] ?? null), Money::fromWire($material['voided'] ?? null), $status,
            $material['providerRevision'] ?? null, $material['stableEffectId'] ?? null, $digest, [$providerEvidence->evidenceRef],
            UtcMicrosProviderAbsenceVerifier::parseUtcMicros(self::field($material, 'observedAt')),
            $material['providerOperationId'] ?? null, self::field($material, 'bindingDigest'), self::field($material, 'providerReference'),
            isset($material['operationAmount']) ? Money::fromWire($material['operationAmount']) : null,
            isset($material['authorizationExpiresAt']) ? UtcMicrosProviderAbsenceVerifier::parseUtcMicros(self::field($material, 'authorizationExpiresAt')) : null);
    }

    protected function dispatch(DriverRequest $request, EffectKind $kind): ProviderLookupResult
    {
        $binding = $request->binding;
        $expires = $this->credentials->assertAdmitted($binding->scope, effect: true);
        $this->checkBinding($binding);
        $capability = $request->capabilities;
        $purpose = in_array($kind, [EffectKind::Charge, EffectKind::Authorize], true) ? 'new' : $kind->value;
        if ($capability->driverId !== static::DRIVER || $capability->driverContractVersion !== self::VERSION
            || $capability->merchantAccountRef !== $binding->merchantAccountRef || $capability->digest !== $binding->capabilityDigest
            || $request->amount->minor <= 0 || $request->amount->currency->code !== 'RUB' || $request->credentials->purpose !== $purpose
            || !in_array('RUB', $capability->currencies, true) || !in_array($kind, $capability->supportedEffects, true)) {
            throw new RuntimeException('Frozen payment attempt lacks a qualified RUB effect or credential.');
        }
        $capability->requireEffect($kind, 'RUB', production: $binding->scope->environment === 'live');
        $deadline = min($expires, $request->permit->requestDeadlineAt ?? $expires, $request->credentials->expiresAt);
        $selectors = $this->selectors($binding, $request->permit->operationRef, $request->providerReference);
        $data = $this->request($binding->scope, $binding->merchantRevisionRef, $binding->merchantAccountRef, $request->credentials,
            $kind->value, [...$selectors, 'amount' => $request->amount->toWire(), 'attemptRef' => $request->permit->attemptRef,
                'immutableRequestDigest' => $request->permit->immutableRequestDigest, 'leaseFence' => (string) $request->permit->leaseFence,
                'egressFenceRef' => $request->permit->egressFenceRef, 'deadline' => UtcMicrosProviderAbsenceVerifier::formatUtcMicros($deadline)],
            $request->providerReference, $deadline);

        return $this->result($data, $binding, $selectors, $capability, $kind, expectedAmount: $request->amount);
    }

    /** @return array<string, mixed>|null */
    public function request(ExecutionScope $scope, string $revision, string $account, ResolvedCredentials $credentials,
        string $action, array $body, ?string $idempotency = null, ?DateTimeImmutable $deadline = null, ?string $channel = null): ?array
    {
        $purposes = match ($action) {
            'charge', 'authorize' => ['new'],
            'capture', 'void_authorization', 'refund' => [$action],
            'lookup', 'inventory' => ['lookup', 'reconciliation'],
            'register_receipt' => ['new', 'refund'],
            'find_receipt' => ['lookup'],
            default => throw new InvalidArgumentException('Unsupported billing provider action.'),
        };
        $effect = !in_array($action, ['lookup', 'inventory', 'find_receipt'], true);
        $channel ??= static::DRIVER;
        $fiscal = in_array($action, ['register_receipt', 'find_receipt'], true);
        if (($effect !== ($idempotency !== null)) || !in_array($credentials->purpose, $purposes, true)
            || ($fiscal ? $channel !== Ffd12CloudKktFiscalDriver::DRIVER : $channel !== static::DRIVER)
            || ($effect && $channel === RuB2bBankWirePaymentDriver::DRIVER)) {
            throw new InvalidArgumentException('Provider action lacks its original channel, credential purpose or idempotency binding.');
        }
        $expires = $this->credentials->assertAdmitted($scope, effect: $effect);
        $endpoint = $this->credentials->endpoint($scope, $revision, $account, $credentials, $channel);
        $deadline = min($expires, $deadline ?? $expires, $credentials->expiresAt);
        $timeout = min(5, $deadline->getTimestamp() - $this->clock->now()->getTimestamp() - 1);
        if ($timeout < 1) {
            return null;
        }
        $headers = $idempotency === null ? [] : ['Idempotency-Key' => hash('sha256', self::canonical([$scope, $revision, $account, $action, $idempotency]))];
        $payload = self::canonical(['action' => $action, 'scope' => $scope, 'merchantRevisionRef' => $revision,
            'merchantAccountRef' => $account, 'data' => $body]);
        try {
            $response = $this->http->withToken($endpoint['token'])->withHeaders($headers)->withoutRedirecting()
                ->connectTimeout(1)->timeout($timeout)->acceptJson()->withBody($payload, 'application/json')->post($endpoint['url']);
        } catch (ConnectionException) {
            return null;
        }
        if ($response->status() !== 200 || strlen($response->body()) > 1_048_576
            || !hash_equals(hash_hmac('sha256', $response->body(), $endpoint['responseKey']), $response->header('X-Flex-Billing-Signature'))) {
            return null;
        }
        $data = json_decode((new JcsCanonicalizer())->canonicalize($response->body(), zeroFloat: true), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['requestDigest'] ?? null) !== hash('sha256', $payload)) {
            return null;
        }

        return $data;
    }

    private function result(?array $data, FrozenBinding $binding, array $selectors, ?CapabilitySnapshot $capability = null,
        ?EffectKind $expectedKind = null, ?string $knownId = null, ?Money $expectedAmount = null): ProviderLookupResult
    {
        if (!is_array($data['material'] ?? null)) {
            return new ProviderLookupResult(ProviderLookupState::Unavailable, null, null, null, 'provider_outcome_unconfirmed', null);
        }
        $evidence = $this->evidence($data, $binding->scope);
        if ($capability === null) {
            $merchant = $this->originalMerchant($binding);
            if ($evidence->providerId !== $merchant->providerId) {
                throw new RuntimeException('Provider evidence differs from the historical merchant route.');
            }
            $capability = $this->capabilities($merchant);
        }
        $snapshot = $this->normalize($evidence, $capability);
        if ($snapshot->operationRef !== $selectors['operationRef'] || $snapshot->providerReference !== $selectors['providerReference']
            || $snapshot->bindingDigest !== $selectors['bindingDigest'] || $capability->digest !== $binding->capabilityDigest
            || ($evidence->sanitizedPayload['material']['merchantRevisionRef'] ?? null) !== $binding->merchantRevisionRef
            || ($expectedKind !== null && $snapshot->kind !== $expectedKind) || ($knownId !== null && $snapshot->providerOperationId !== $knownId)
            || ($expectedAmount !== null && $snapshot->operationAmount != $expectedAmount)) {
            throw new RuntimeException('Signed payment material does not identify the immutable attempt.');
        }
        $state = in_array($snapshot->normalizedStatus, ['pending', 'unknown'], true) ? ProviderLookupState::Pending : ProviderLookupState::Found;

        return new ProviderLookupResult($state, $evidence, $snapshot, null, null, null);
    }

    private function evidence(array $frame, ExecutionScope $scope): ProviderEvidence
    {
        $material = $frame['material'];
        $digest = hash('sha256', self::canonical($material));

        return new ProviderEvidence('evidence:'.$digest, $scope, self::field($material, 'providerId'),
            self::field($material, 'merchantAccountRef'), $material['providerEventId'] ?? null, $digest, 'provider_hmac',
            self::VERSION, $this->clock->now(), ['material' => $material, 'signature' => self::field($frame, 'signature')], null);
    }

    private function originalMerchant(FrozenBinding $binding): MerchantRevision
    {
        $merchant = $this->merchants->historical($binding->scope, $binding->rootOperationRef);
        if ($merchant->scope != $binding->scope || $merchant->revisionRef !== $binding->merchantRevisionRef
            || $merchant->merchantAccountRef !== $binding->merchantAccountRef || $merchant->driverId !== $binding->driverId
            || $merchant->driverContractVersion !== $binding->driverContractVersion) {
            throw new RuntimeException('Merchant route does not match the original payment binding.');
        }

        return $merchant;
    }

    private function checkBinding(FrozenBinding $binding): void
    {
        if ($binding->driverId !== static::DRIVER || $binding->driverContractVersion !== self::VERSION) {
            throw new RuntimeException('Frozen payment binding identifies a different driver.');
        }
    }

    private function selectors(FrozenBinding $binding, string $operationRef, string $providerReference): array
    {
        return ['operationRef' => $operationRef, 'providerReference' => $providerReference,
            'bindingDigest' => AuthorityClaims::bindingDigest($binding), 'capabilityDigest' => $binding->capabilityDigest];
    }

    public static function canonical(mixed $payload): string
    {
        return (new JcsCanonicalizer())->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), zeroFloat: true);
    }

    private static function field(#[SensitiveParameter] array $map, string $field): string
    {
        $value = $map[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new RuntimeException('Provider field '.$field.' is invalid.');
    }
}
