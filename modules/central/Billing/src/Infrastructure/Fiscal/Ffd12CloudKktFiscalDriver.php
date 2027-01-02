<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Fiscal;

use Billium\Laravel\Host\Driver;
use Billium\Laravel\Wire\JsonObject;
use DateTimeImmutable;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Fiscal\Ffd12ReceiptKind;
use FlexCrm\Modules\Billing\Infrastructure\Payment\FileSecretsMerchantCredentialsAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Payment\RuPspPaymentDriver;
use FlexCrm\Modules\Billing\Infrastructure\Payment\UtcMicrosProviderAbsenceVerifier;
use FlexCrm\Modules\Billing\Infrastructure\Payment\VaulterCallbackPayloadArchiveAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Tax\SellerTaxProfileRepository;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Host SPI driver for 54-FZ FFD 1.2 cloud KKT receipt registration, lookup and callback verification.
 */
final readonly class Ffd12CloudKktFiscalDriver implements Driver
{
    public const string DRIVER = 'ru_ffd12_cloud_kkt';
    public const string VERSION = '1';

    public function __construct(
        private FileSecretsMerchantCredentialsAdapter $credentials,
        private RuPspPaymentDriver $transport,
        private Ffd12ReceiptPayloadBuilder $payloads,
        private SellerTaxProfileRepository $taxProfiles,
        private VaulterCallbackPayloadArchiveAdapter $archive,
        private ClockInterface $clock,
    ) {}

    public function invoke(string $operation, JsonObject $input, ?string $idempotencyKey): stdClass|string|null
    {
        $payload = json_decode(json_encode($input->fields(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Invalid fiscal SPI payload.');
        }
        $scope = $this->credentials->assertScope();

        return match ($operation) {
            'fiscal.register' => (object) $this->registerReceipt($scope, $payload),
            'fiscal.lookup' => (object) $this->findReceipt($scope, $payload),
            'fiscal.verifyCallback' => (object) $this->verifyCallback($scope, $payload),
            default => throw new InvalidArgumentException("Unsupported fiscal SPI operation: {$operation}"),
        };
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function registerReceipt(BillingScope $scope, array $request): array
    {
        $this->credentials->assertScope($scope);
        $kind = Ffd12ReceiptKind::from((string) ($request['receiptKind'] ?? 'sale'));
        $basis = is_array($request['receiptPayload'] ?? null) ? $request['receiptPayload'] : [];
        $amountMinor = (int) ($request['amountMinor'] ?? 0);
        $currency = (string) ($request['currency'] ?? '');
        if ($currency !== 'RUB' || !in_array($kind, [Ffd12ReceiptKind::Sale, Ffd12ReceiptKind::Refund], true)) {
            throw new InvalidArgumentException('Cloud KKT registration requires a sale or refund with an immutable RUB fiscal basis.');
        }
        $createdAt = new DateTimeImmutable((string) ($request['createdAt'] ?? 'now'));
        $profile = $this->taxProfiles->at($scope->sellerRef, $scope->environment, $createdAt);
        $receipt = $this->payloads->build($basis, $kind, $amountMinor, $this->clock->now(), $profile->fiscalize_b2b_sbp === true);
        if ($receipt === null) {
            return ['state' => 'rejected_terminal', 'errorCode' => 'fiscal_exempt'];
        }
        $externalId = (string) $request['externalId'];
        $data = $this->transport->request(
            $scope,
            (string) $request['credentialLocator'],
            (string) $request['merchantRevisionRef'],
            (string) $request['merchantAccountRef'],
            (string) $request['credentialVersionRef'],
            $kind === Ffd12ReceiptKind::Refund ? 'refund' : 'new',
            'register_receipt',
            ['externalId' => $externalId, 'payloadDigest' => (string) $request['payloadDigest'], 'receipt' => $receipt],
            $externalId,
            channel: self::DRIVER,
        );

        return $this->result($data, $externalId);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function findReceipt(BillingScope $scope, array $request): array
    {
        $this->credentials->assertScope($scope);
        $externalId = (string) $request['externalId'];
        $providerReceiptId = (string) $request['providerReceiptId'];
        $data = $this->transport->request(
            $scope,
            (string) $request['credentialLocator'],
            (string) $request['merchantRevisionRef'],
            (string) $request['merchantAccountRef'],
            (string) $request['credentialVersionRef'],
            'lookup',
            'find_receipt',
            ['externalId' => $externalId, 'providerReceiptId' => $providerReceiptId],
            channel: self::DRIVER,
        );

        return $this->result($data, $externalId, $providerReceiptId);
    }

    /**
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    public function verifyCallback(BillingScope $scope, array $envelope): array
    {
        $this->credentials->assertScope($scope);
        $encoded = $envelope['rawBodyBase64'] ?? null;
        $raw = is_string($encoded) && strlen($encoded) <= 131_072 ? base64_decode($encoded, true) : false;
        $externalId = (string) ($envelope['externalId'] ?? '');
        $merchantRevisionRef = (string) ($envelope['merchantRevisionRef'] ?? '');
        $merchantAccountRef = (string) ($envelope['merchantAccountRef'] ?? '');
        $signature = (string) ($envelope['signature'] ?? '');
        if ($raw === false || $externalId === '' || $merchantRevisionRef === '' || $merchantAccountRef === '' || $signature === '') {
            return ['verified' => false, 'rejectionReason' => 'callback_binding_invalid'];
        }
        $key = $this->credentials->proofKey($scope, $merchantRevisionRef, $merchantAccountRef, 'fiscal_callback');
        if (!hash_equals(hash_hmac('sha256', $raw, $key), $signature)) {
            return ['verified' => false, 'rejectionReason' => 'callback_signature_invalid'];
        }
        $data = json_decode((new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true), true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($data)
            || ($data['externalId'] ?? null) !== $externalId
            || ($data['merchantAccountRef'] ?? null) !== $merchantAccountRef
            || ($data['merchantRevisionRef'] ?? null) !== $merchantRevisionRef
            || ($data['eventId'] ?? null) !== ($envelope['externalEventId'] ?? null)) {
            return ['verified' => false, 'rejectionReason' => 'callback_evidence_invalid'];
        }
        $archiveRef = $this->archive->retain($scope, $merchantRevisionRef, [
            'sellerRef' => $scope->sellerRef,
            'environment' => $scope->environment,
            'providerId' => self::DRIVER,
            'merchantAccountRef' => $merchantAccountRef,
            'sanitizedPayload' => ['rawBodyBase64' => $encoded, 'signature' => $signature],
        ]);
        $result = $this->result($data, $externalId, isset($envelope['providerReceiptId']) ? (string) $envelope['providerReceiptId'] : null);

        return ['verified' => true, 'result' => $result + ['callbackArchiveRef' => $archiveRef]];
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>
     */
    private function result(?array $data, string $externalId, ?string $knownId = null): array
    {
        if (($data['externalId'] ?? null) !== $externalId || ($knownId !== null && ($data['providerReceiptId'] ?? null) !== $knownId)) {
            return ['state' => 'unknown', 'errorCode' => 'fiscal_outcome_unconfirmed'];
        }
        $state = match ($data['status'] ?? null) {
            'registered' => 'registered',
            'submitted' => 'submitted',
            'rejected' => 'rejected_terminal',
            default => 'unknown',
        };
        $id = $data['providerReceiptId'] ?? null;
        $number = $data['fiscalDocumentNumber'] ?? null;
        if ($state === 'registered' && (!is_string($id) || $id === '' || !is_string($number) || $number === '')) {
            return ['state' => 'unknown', 'errorCode' => 'missing_fiscal_identity'];
        }

        return [
            'state' => $state,
            'providerReceiptId' => is_string($id) ? $id : null,
            'fiscalDocumentNumber' => is_string($number) ? $number : null,
            'errorCode' => $state === 'rejected_terminal' ? 'provider_rejected' : null,
            'occurredAt' => isset($data['occurredAt']) && is_string($data['occurredAt'])
                ? UtcMicrosProviderAbsenceVerifier::formatUtcMicros(UtcMicrosProviderAbsenceVerifier::parseUtcMicros($data['occurredAt']))
                : null,
        ];
    }
}
