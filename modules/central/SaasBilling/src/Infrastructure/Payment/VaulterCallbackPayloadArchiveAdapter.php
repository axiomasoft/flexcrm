<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Payment;

use Billium\Execution\Contracts\CallbackPayloadArchive;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Internal\Storage\ExecutionCodec;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use RuntimeException;

final readonly class VaulterCallbackPayloadArchiveAdapter implements CallbackPayloadArchive
{
    public function __construct(
        private VaulterBillingDocumentStoreAdapter $files,
        private FileSecretsMerchantCredentialsAdapter $credentials,
    ) {}

    public function retain(ExecutionScope $scope, string $merchantRevisionRef, ProviderEvidence $delivery): string
    {
        if ($delivery->scope != $scope || $merchantRevisionRef === '') {
            throw new BillingAdmissionDeniedException('Callback archive scope differs from the delivery route.');
        }
        $this->credentials->assertAdmitted($scope);
        $encoded = $delivery->sanitizedPayload['rawBodyBase64'] ?? null;
        $raw = is_string($encoded) && strlen($encoded) <= 131_072 ? base64_decode($encoded, true) : false;
        $fiscal = $delivery->providerId === Ffd12CloudKktFiscalDriver::DRIVER;
        $signature = $delivery->sanitizedPayload[$fiscal ? 'signature' : 'rawSignature'] ?? null;
        if ($raw === false || $raw === '' || !is_string($signature) || $signature === '') {
            throw new RuntimeException('Callback custody requires the signed original provider frame.');
        }
        $key = $this->credentials->proofKey($scope, $merchantRevisionRef, $delivery->merchantAccountRef,
            $fiscal ? 'fiscal_callback' : 'payment_callback');
        if (!hash_equals(hash_hmac('sha256', $raw, $key), $signature)) {
            throw new BillingAdmissionDeniedException('Original callback signature does not verify.');
        }
        (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);

        $frame = ExecutionCodec::encode($delivery);
        $digest = hash('sha256', $frame);
        $uploadKey = $this->prefix($scope, $merchantRevisionRef).$digest;
        $stored = $this->files->call('archive-callback', $scope->sellerRef, $scope->environment, $uploadKey, [
            'merchant_revision_ref' => $merchantRevisionRef, 'frame_base64' => base64_encode($frame), 'frame_sha256' => $digest,
        ]);
        if (($stored->merchant_revision_ref ?? null) !== $merchantRevisionRef || ($stored->frame_sha256 ?? null) !== $digest) {
            throw new RuntimeException('Vaulter acknowledged a different original callback frame.');
        }

        return $uploadKey;
    }

    public function read(ExecutionScope $scope, string $merchantRevisionRef, string $archiveRef): ProviderEvidence
    {
        $this->credentials->assertAdmitted($scope);
        $prefix = $this->prefix($scope, $merchantRevisionRef);
        $digest = substr($archiveRef, strlen($prefix));
        if (!str_starts_with($archiveRef, $prefix) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1) {
            throw new BillingAdmissionDeniedException('Callback archive belongs to a different merchant scope.');
        }
        $stored = $this->files->call('read-callback', $scope->sellerRef, $scope->environment, $archiveRef,
            ['merchant_revision_ref' => $merchantRevisionRef], mutation: false);
        $encoded = $stored->frame_base64 ?? null;
        $frame = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($frame === false || ($stored->merchant_revision_ref ?? null) !== $merchantRevisionRef
            || !hash_equals($digest, hash('sha256', $frame))) {
            throw new RuntimeException('Archived original callback frame failed integrity verification.');
        }
        $delivery = ExecutionCodec::decode(ProviderEvidence::class, $frame);
        if (!$delivery instanceof ProviderEvidence || $delivery->scope != $scope) {
            throw new BillingAdmissionDeniedException('Archived callback scope differs from the authorized route.');
        }

        return $delivery;
    }

    private function prefix(ExecutionScope $scope, string $revision): string
    {
        return 'callback:'.substr(hash('sha256', RuPspPaymentDriver::canonical([$scope, $revision])), 0, 48).':';
    }
}
