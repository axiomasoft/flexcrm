<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use Billium\Laravel\Host\Driver;
use Billium\Laravel\Wire\JsonObject;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Host SPI driver for Russian PSP execution (`payment.perform`, `payment.find`).
 */
class RuPspPaymentDriver implements Driver
{
    public const string DRIVER = 'ru_psp';
    public const string VERSION = '1';

    public function __construct(
        protected readonly FileSecretsMerchantCredentialsAdapter $credentials,
        private readonly Factory $http,
        private readonly UtcMicrosProviderAbsenceVerifier $absence,
        private readonly ClockInterface $clock,
    ) {}

    public function invoke(string $operation, JsonObject $input, ?string $idempotencyKey): stdClass|string|null
    {
        $payload = json_decode(json_encode($input->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid payment SPI payload.');
        }
        $scope = $this->credentials->assertScope();

        return match ($operation) {
            'payment.perform' => (object) $this->dispatch($scope, $payload, $idempotencyKey),
            'payment.find' => (object) $this->lookup($scope, $payload),
            default => throw new InvalidArgumentException("Unsupported payment SPI operation: {$operation}"),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function dispatch(BillingScope $scope, array $payload, ?string $idempotencyKey): array
    {
        $action = (string) ($payload['action'] ?? 'charge');
        if ($idempotencyKey === null || $idempotencyKey === '') {
            throw new InvalidArgumentException('Funds-moving payment dispatch requires an idempotency key.');
        }
        $response = $this->request(
            $scope,
            (string) $payload['credentialLocator'],
            (string) $payload['merchantRevisionRef'],
            (string) $payload['merchantAccountRef'],
            (string) $payload['credentialVersionRef'],
            $action === 'charge' ? 'new' : $action,
            $action,
            $payload,
            $idempotencyKey,
        );

        return $this->normalizeResponse($response, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function lookup(BillingScope $scope, array $payload): array
    {
        $this->credentials->assertScope($scope);
        $data = $this->request(
            $scope,
            (string) $payload['credentialLocator'],
            (string) $payload['merchantRevisionRef'],
            (string) $payload['merchantAccountRef'],
            (string) $payload['credentialVersionRef'],
            'lookup',
            'lookup',
            [
                'operationRef' => $payload['operationRef'] ?? null,
                'providerReference' => $payload['providerReference'] ?? null,
                'lookupThrough' => UtcMicrosProviderAbsenceVerifier::formatUtcMicros($this->clock->now()),
            ],
        );
        if (($data['status'] ?? null) === 'certified_absent' && is_array($payload['binding'] ?? null)) {
            $absence = $this->absence->fromLookup($scope, 200, $data, $payload['binding'], (string) $payload['providerReference']);
            if ($absence !== null) {
                return ['state' => 'certified_absent', 'absence' => $absence];
            }

            return ['state' => 'unavailable', 'reason' => 'provider_absence_unconfirmed'];
        }

        return $this->normalizeResponse($data, $payload);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    public function request(
        BillingScope $scope,
        string $locator,
        string $revision,
        string $account,
        string $credentialVersion,
        string $purpose,
        string $action,
        array $body,
        ?string $idempotency = null,
        ?string $channel = null,
    ): ?array {
        $effect = !in_array($action, ['lookup', 'inventory', 'find_receipt'], true);
        $channel ??= static::DRIVER;
        $fiscal = in_array($action, ['register_receipt', 'find_receipt'], true);
        if (($effect !== ($idempotency !== null))
            || ($fiscal ? $channel !== Ffd12CloudKktFiscalDriver::DRIVER : $channel !== static::DRIVER)
            || ($effect && $channel === RuB2bBankWirePaymentDriver::DRIVER)) {
            throw new InvalidArgumentException('Provider action lacks its original channel or idempotency binding.');
        }
        $this->credentials->assertScope($scope);
        $endpoint = $this->credentials->endpoint($scope, $locator, $revision, $account, $credentialVersion, $purpose, $channel);
        $headers = $idempotency === null ? [] : [
            'Idempotency-Key' => hash('sha256', self::canonical([$scope->installationRef, $scope->sellerRef, $scope->environment, $revision, $account, $action, $idempotency])),
        ];
        $payload = self::canonical([
            'action' => $action,
            'scope' => ['installationRef' => $scope->installationRef, 'sellerRef' => $scope->sellerRef, 'environment' => $scope->environment],
            'merchantRevisionRef' => $revision,
            'merchantAccountRef' => $account,
            'data' => $body,
        ]);
        try {
            $response = $this->http->withToken($endpoint['token'])->withHeaders($headers)->withoutRedirecting()
                ->connectTimeout(1)->timeout(5)->acceptJson()->withBody($payload, 'application/json')->post($endpoint['url']);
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

    /**
     * @param array<string, mixed>|null $data
     * @param array<string, mixed> $expected
     * @return array<string, mixed>
     */
    private function normalizeResponse(?array $data, array $expected): array
    {
        if (!is_array($data['material'] ?? null)) {
            return ['state' => 'unavailable', 'reason' => 'provider_outcome_unconfirmed'];
        }
        $material = $data['material'];
        $status = (string) ($material['status'] ?? 'unknown');
        if ($status === 'canceled') {
            $status = 'unknown';
        }
        if (!in_array($status, ['succeeded', 'declined', 'failed', 'no_effect', 'pending', 'unknown'], true)) {
            throw new RuntimeException('Unknown provider material status.');
        }
        if (($material['operationRef'] ?? null) !== ($expected['operationRef'] ?? null)) {
            throw new RuntimeException('Provider material does not match the requested operation.');
        }

        return [
            'state' => in_array($status, ['pending', 'unknown'], true) ? 'pending' : 'found',
            'status' => $status,
            'material' => $material,
            'signature' => self::field($data, 'signature'),
        ];
    }

    public static function canonical(mixed $payload): string
    {
        return (new JcsCanonicalizer())->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), zeroFloat: true);
    }

    /** @param array<string, mixed> $map */
    private static function field(#[SensitiveParameter] array $map, string $field): string
    {
        $value = $map[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new RuntimeException('Provider field '.$field.' is invalid.');
    }
}
