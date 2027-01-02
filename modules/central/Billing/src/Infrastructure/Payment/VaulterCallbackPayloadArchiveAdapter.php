<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Problems\BillingProblems;
use FlexCrm\Modules\Billing\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use RuntimeException;

/**
 * Archives and verifies raw signed PSP/KKT webhook callback frames in Vaulter (`files` cell).
 */
final readonly class VaulterCallbackPayloadArchiveAdapter
{
    public function __construct(
        private VaulterBillingDocumentStoreAdapter $files,
        private FileSecretsMerchantCredentialsAdapter $credentials,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /** @param array<string, mixed> $delivery */
    public function retain(BillingScope $scope, string $merchantRevisionRef, array $delivery): string
    {
        if ($merchantRevisionRef === ''
            || ($delivery['sellerRef'] ?? null) !== $scope->sellerRef
            || ($delivery['environment'] ?? null) !== $scope->environment) {
            throw BillingProblems::admissionDenied('Callback archive scope differs from the delivery route.');
        }
        $this->credentials->assertScope($scope);
        $payload = is_array($delivery['sanitizedPayload'] ?? null) ? $delivery['sanitizedPayload'] : [];
        $encoded = $payload['rawBodyBase64'] ?? null;
        $raw = is_string($encoded) && strlen($encoded) <= 131_072 ? base64_decode($encoded, true) : false;
        $fiscal = ($delivery['providerId'] ?? null) === Ffd12CloudKktFiscalDriver::DRIVER;
        $signature = $payload[$fiscal ? 'signature' : 'rawSignature'] ?? null;
        if ($raw === false || $raw === '' || !is_string($signature) || $signature === '') {
            throw new RuntimeException('Callback custody requires the signed original provider frame.');
        }
        $key = $this->credentials->proofKey(
            $scope,
            $merchantRevisionRef,
            (string) $delivery['merchantAccountRef'],
            $fiscal ? 'fiscal_callback' : 'payment_callback',
        );
        if (!hash_equals(hash_hmac('sha256', $raw, $key), $signature)) {
            throw BillingProblems::admissionDenied('Original callback signature does not verify.');
        }
        $this->jcs->canonicalize($raw, zeroFloat: true);

        $frame = $this->jcs->canonicalizeValue($delivery, zeroFloat: true);
        $digest = hash('sha256', $frame);
        $uploadKey = $this->prefix($scope, $merchantRevisionRef).$digest;
        $stored = $this->files->call('archive-callback', $scope->sellerRef, $scope->environment, $uploadKey, [
            'merchant_revision_ref' => $merchantRevisionRef,
            'frame_base64' => base64_encode($frame),
            'frame_sha256' => $digest,
        ]);
        if (($stored->merchant_revision_ref ?? null) !== $merchantRevisionRef || ($stored->frame_sha256 ?? null) !== $digest) {
            throw new RuntimeException('Vaulter acknowledged a different original callback frame.');
        }

        return $uploadKey;
    }

    /** @return array<string, mixed> */
    public function read(BillingScope $scope, string $merchantRevisionRef, string $archiveRef): array
    {
        $this->credentials->assertScope($scope);
        $prefix = $this->prefix($scope, $merchantRevisionRef);
        $digest = substr($archiveRef, strlen($prefix));
        if (!str_starts_with($archiveRef, $prefix) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1) {
            throw BillingProblems::admissionDenied('Callback archive belongs to a different merchant scope.');
        }
        $stored = $this->files->call(
            'read-callback',
            $scope->sellerRef,
            $scope->environment,
            $archiveRef,
            ['merchant_revision_ref' => $merchantRevisionRef],
            mutation: false,
        );
        $encoded = $stored->frame_base64 ?? null;
        $frame = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($frame === false || ($stored->merchant_revision_ref ?? null) !== $merchantRevisionRef
            || !hash_equals($digest, hash('sha256', $frame))) {
            throw new RuntimeException('Archived original callback frame failed integrity verification.');
        }
        $delivery = json_decode($frame, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($delivery)
            || ($delivery['sellerRef'] ?? null) !== $scope->sellerRef
            || ($delivery['environment'] ?? null) !== $scope->environment) {
            throw BillingProblems::admissionDenied('Archived callback scope differs from the authorized route.');
        }

        return $delivery;
    }

    private function prefix(BillingScope $scope, string $revision): string
    {
        return 'callback:'.substr(hash('sha256', $this->jcs->canonicalizeValue([
            $scope->installationRef, $scope->sellerRef, $scope->environment, $revision,
        ], zeroFloat: true)), 0, 48).':';
    }
}
