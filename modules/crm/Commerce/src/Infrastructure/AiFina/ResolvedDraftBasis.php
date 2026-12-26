<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

/**
 * Verified immutable v2 draft basis output produced exclusively from an authoritative Commerce snapshot (`C44a`).
 */
final readonly class ResolvedDraftBasis
{
    public const string SCHEMA_VERSION = '2.0';
    public const string OPERATION_CREATE_DRAFT = 'commerce.invoice.create_draft';

    /**
     * @param array<string, mixed> $basis
     * @param array<string, mixed> $attempt
     * @param array<string, mixed> $document
     */
    public function __construct(
        public array $basis,
        public string $basisKeySha256,
        public array $attempt,
        public string $attemptKey,
        public string $operationId,
        public int $snapshotRevision,
        public string $leaderMode,
        public ?string $delegationRef,
        public string $bodyDigestSha256,
        public array $document,
        public string $dealId,
        public string $sourceInvoiceId,
        public string $settlementPartId,
    ) {}

    /**
     * Returns the exact v2 contract envelope (`urn:flexcrm:crm:aifina.commerce_invoice_draft.v2`).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toV2PayloadArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'basis' => $this->basis,
            'basisKeySha256' => $this->basisKeySha256,
            'attempt' => $this->attempt,
            'document' => $this->document,
        ];
    }
}
