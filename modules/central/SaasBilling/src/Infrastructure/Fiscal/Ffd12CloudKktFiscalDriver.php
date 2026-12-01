<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal;

use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\Fiscal\FiscalDrivers;
use Billium\Execution\Data\Fiscal\FiscalCallbackEnvelope;
use Billium\Execution\Data\Fiscal\FiscalCallbackVerification;
use Billium\Execution\Data\Fiscal\FiscalDriverCapabilities;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\FileSecretsMerchantCredentialsAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\RuPspPaymentDriver;
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\UtcMicrosProviderAbsenceVerifier;
use FlexCrm\Modules\SaasBilling\Infrastructure\Payment\VaulterCallbackPayloadArchiveAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\SellerTaxProfileRepository;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class Ffd12CloudKktFiscalDriver implements FiscalDriver, FiscalDrivers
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

    public function resolve(string $driverId, string $contractVersion): FiscalDriver
    {
        if (!$this->supports($driverId, $contractVersion)) {
            throw new InvalidArgumentException('Unknown cloud KKT driver or contract version.');
        }

        return $this;
    }

    public function supports(string $driverId, string $contractVersion): bool
    {
        return $driverId === self::DRIVER && $contractVersion === self::VERSION;
    }

    public function driverId(): string
    {
        $this->credentials->assertAdmitted();

        return self::DRIVER;
    }

    public function contractVersion(): string
    {
        $this->credentials->assertAdmitted();

        return self::VERSION;
    }

    public function capabilities(): FiscalDriverCapabilities
    {
        $this->credentials->assertAdmitted();

        return new FiscalDriverCapabilities(self::DRIVER, self::VERSION, [FiscalRoute::FiscalDriver],
            [FiscalCallbackTrustStrategy::HmacSignature], supportsCorrection: false);
    }

    public function registerReceipt(FiscalRegisterRequest $request): FiscalDriverResult
    {
        $intent = $request->intent;
        $this->credentials->assertAdmitted($intent->scope, effect: true);
        $this->assertRoute($intent, $request->merchantRevision, $request->externalId, $request->route);
        $basis = $request->payloadSnapshot['receiptPayload'] ?? null;
        $refund = $intent->receiptKind === FiscalReceiptKind::Refund;
        if (!is_array($basis) || $request->payloadSnapshot !== $intent->payloadSnapshot || $request->amount != $intent->amount
            || $request->amount->currency->code !== 'RUB' || $request->credentials->purpose !== ($refund ? 'refund' : 'new')
            || !in_array($intent->receiptKind, [FiscalReceiptKind::Sale, FiscalReceiptKind::Refund], true)) {
            throw new InvalidArgumentException('Cloud KKT registration requires a sale or refund with an immutable RUB fiscal basis.');
        }
        $profile = $this->taxProfiles->at($intent->scope->sellerRef, $intent->scope->environment, $intent->createdAt);
        $receipt = $this->payloads->build($basis, $intent->receiptKind, $request->amount->minor, $this->clock->now(),
            $profile->fiscalize_b2b_sbp === true);
        if ($receipt === null) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::RejectedTerminal, errorCode: 'fiscal_exempt');
        }
        $data = $this->transport->request($intent->scope, $intent->merchantRevisionRef, $intent->merchantAccountRef,
            $request->credentials, 'register_receipt', ['externalId' => $intent->externalId, 'payloadDigest' => $intent->payloadDigest,
                'receipt' => $receipt], $intent->externalId, channel: self::DRIVER);

        return $this->result($data, $intent->externalId);
    }

    public function findReceipt(FiscalLookupRequest $request): FiscalDriverResult
    {
        $intent = $request->intent;
        $this->credentials->assertAdmitted($intent->scope);
        $this->assertRoute($intent, $request->merchantRevision, $request->externalId, $request->route);
        if ($request->credentials->purpose !== 'lookup' || $request->providerReceiptId !== $intent->providerReceiptId) {
            throw new InvalidArgumentException('Cloud KKT lookup differs from the frozen fiscal identity.');
        }
        $data = $this->transport->request($intent->scope, $intent->merchantRevisionRef, $intent->merchantAccountRef,
            $request->credentials, 'find_receipt', ['externalId' => $intent->externalId, 'providerReceiptId' => $request->providerReceiptId],
            channel: self::DRIVER);

        return $this->result($data, $intent->externalId, $request->providerReceiptId);
    }

    public function verifyCallback(FiscalCallbackEnvelope $envelope, FiscalIntentRecord $intent): FiscalCallbackVerification
    {
        $this->credentials->assertAdmitted($intent->scope);
        $encoded = $envelope->payload['rawBodyBase64'] ?? null;
        $raw = is_string($encoded) && strlen($encoded) <= 131_072 ? base64_decode($encoded, true) : false;
        if ($envelope->scope != $intent->scope || $envelope->externalId !== $intent->externalId
            || !$this->supports($envelope->driverId, $envelope->driverContractVersion)
            || !$this->supports($intent->driverId, $intent->driverContractVersion)
            || $envelope->trustStrategy !== FiscalCallbackTrustStrategy::HmacSignature
            || $intent->callbackTrustStrategy !== $envelope->trustStrategy || $raw === false) {
            return new FiscalCallbackVerification(false, rejectionReason: 'callback_binding_invalid');
        }
        $key = $this->credentials->proofKey($intent->scope, $intent->merchantRevisionRef, $intent->merchantAccountRef, 'fiscal_callback');
        if (!hash_equals(hash_hmac('sha256', $raw, $key), $envelope->signature)) {
            return new FiscalCallbackVerification(false, rejectionReason: 'callback_signature_invalid');
        }
        $data = json_decode((new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true), true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['externalId'] ?? null) !== $intent->externalId
            || ($data['merchantAccountRef'] ?? null) !== $intent->merchantAccountRef
            || ($data['merchantRevisionRef'] ?? null) !== $intent->merchantRevisionRef
            || ($data['eventId'] ?? null) !== $envelope->externalEventId) {
            return new FiscalCallbackVerification(false, rejectionReason: 'callback_evidence_invalid');
        }
        $digest = hash('sha256', $raw);
        $evidence = new ProviderEvidence('kkt:'.$digest, $intent->scope, self::DRIVER, $intent->merchantAccountRef,
            $envelope->externalEventId, $digest, 'provider_hmac', self::VERSION, $envelope->receivedAt,
            ['rawBodyBase64' => $encoded, 'signature' => $envelope->signature], null);
        $archiveRef = $this->archive->retain($intent->scope, $intent->merchantRevisionRef, $evidence);
        $result = $this->result($data, $intent->externalId, $intent->providerReceiptId);

        return new FiscalCallbackVerification(true, new FiscalDriverResult($result->state, $result->providerReceiptId,
            $result->fiscalDocumentNumber, $result->errorCode, ['callbackArchiveRef' => $archiveRef], $result->occurredAt));
    }

    private function assertRoute(FiscalIntentRecord $intent, MerchantRevision $revision, string $externalId, FiscalRoute $route): void
    {
        if (!$this->supports($intent->driverId, $intent->driverContractVersion) || $route !== FiscalRoute::FiscalDriver
            || $intent->fiscalRoute !== $route || $intent->externalId !== $externalId
            || $revision->scope != $intent->scope || $revision->revisionRef !== $intent->merchantRevisionRef
            || $revision->merchantAccountRef !== $intent->merchantAccountRef) {
            throw new InvalidArgumentException('Cloud KKT request differs from the original fiscal intent.');
        }
    }

    private function result(?array $data, string $externalId, ?string $knownId = null): FiscalDriverResult
    {
        if (($data['externalId'] ?? null) !== $externalId || ($knownId !== null && ($data['providerReceiptId'] ?? null) !== $knownId)) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown, errorCode: 'fiscal_outcome_unconfirmed');
        }
        $state = match ($data['status'] ?? null) {
            'registered' => FiscalDriverOutcomeState::Registered,
            'submitted' => FiscalDriverOutcomeState::Submitted,
            'rejected' => FiscalDriverOutcomeState::RejectedTerminal,
            default => FiscalDriverOutcomeState::Unknown,
        };
        $id = $data['providerReceiptId'] ?? null;
        $number = $data['fiscalDocumentNumber'] ?? null;
        if ($state === FiscalDriverOutcomeState::Registered && (!is_string($id) || $id === '' || !is_string($number) || $number === '')) {
            return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown, errorCode: 'missing_fiscal_identity');
        }

        return new FiscalDriverResult($state, $id, $number,
            $state === FiscalDriverOutcomeState::RejectedTerminal ? 'provider_rejected' : null,
            occurredAt: isset($data['occurredAt']) ? UtcMicrosProviderAbsenceVerifier::parseUtcMicros($data['occurredAt']) : null);
    }
}
