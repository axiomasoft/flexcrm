<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Dtos;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class CheckoutTenantCartInput
{
    /**
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $deliveryInput
     * @param array<string, mixed> $consent
     */
    public function __construct(
        public string $quoteRef,
        public int $quoteVersion,
        public int $acceptedAmountMinor,
        public string $currency,
        public string $payerType,
        public array $contact,
        public array $deliveryInput,
        public array $consent,
        public string $idempotencyKey,
    ) {
        if (trim($quoteRef) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.quote_ref_required', 'quoteRef is required.');
        }
        if ($quoteVersion < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.quote_version_invalid', 'quoteVersion must be >= 1.');
        }
        if ($acceptedAmountMinor < 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.accepted_amount_invalid', 'acceptedAmountMinor must be non-negative.');
        }
        if (preg_match('/\A[A-Z]{3}\z/', strtoupper($currency)) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.currency_invalid', 'Valid 3-letter ISO currency is required.');
        }
        if (trim($payerType) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.payer_type_required', 'payerType is required.');
        }
        if (trim($idempotencyKey) === '' || strlen(trim($idempotencyKey)) > 128) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.idempotency_key_required', 'Valid idempotencyKey is required.');
        }

        $name = trim((string) ($contact['name'] ?? ''));
        $email = trim((string) ($contact['email'] ?? ''));
        $phone = trim((string) ($contact['phone'] ?? ''));
        if ($name === '' || ($email === '' && $phone === '')) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.contact_required', 'Recipient name and email or phone are required.');
        }

        if (($consent['accepted'] ?? false) !== true || trim((string) ($consent['version'] ?? '')) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.consent_required', 'Explicit consent acceptance and version are required.');
        }
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw, string $idempotencyKey): self
    {
        return new self(
            quoteRef: (string) ($raw['quoteRef'] ?? ''),
            quoteVersion: (int) ($raw['quoteVersion'] ?? 0),
            acceptedAmountMinor: (int) ($raw['acceptedAmountMinor'] ?? -1),
            currency: strtoupper(trim((string) ($raw['currency'] ?? ''))),
            payerType: trim((string) ($raw['payerType'] ?? '')),
            contact: is_array($raw['contact'] ?? null) ? $raw['contact'] : [],
            deliveryInput: is_array($raw['deliveryInput'] ?? null) ? $raw['deliveryInput'] : [],
            consent: is_array($raw['consent'] ?? null) ? $raw['consent'] : [],
            idempotencyKey: trim($idempotencyKey),
        );
    }

    public function canonicalDigest(?JcsCanonicalizer $jcs = null): string
    {
        $canonicalizer = $jcs ?? new JcsCanonicalizer();
        $payload = [
            'acceptedAmountMinor' => $this->acceptedAmountMinor,
            'consent' => $this->consent,
            'contact' => $this->contact,
            'currency' => $this->currency,
            'deliveryInput' => $this->deliveryInput,
            'payerType' => $this->payerType,
            'quoteRef' => $this->quoteRef,
            'quoteVersion' => $this->quoteVersion,
        ];

        return 'jcs-sha256-v1:'.hash('sha256', $canonicalizer->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}
