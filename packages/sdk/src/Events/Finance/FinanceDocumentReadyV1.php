<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Events\Finance;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;

final readonly class FinanceDocumentReadyV1
{
    public const string EVENT_TYPE = 'core.finance.document_ready.v1';
    public const string SCHEMA_VERSION = '1.0';

    /** @var non-empty-list<FinanceDocumentLineV1> */
    public array $lines;

    /** @var array<array-key, EntityRef> */
    public array $relatedEntityRefs;

    /**
     * @param array<array-key, mixed> $lines
     * @param array<array-key, mixed> $relatedEntityRefs
     */
    public function __construct(
        public string $operationId,
        public string $idempotencyKey,
        public string $accountId,
        public string $companyId,
        public string $sourceModuleSlug,
        public EntityRef $sourceEntityRef,
        public int $documentRevision,
        public ?EntityRef $supersedesEntityRef,
        public FinanceDocumentKind $documentKind,
        public string $documentNumber,
        public DateTimeImmutable $documentDate,
        public string $accountingDirection,
        public EntityRef $counterpartyCompanyRef,
        public string $counterpartyInn,
        public ?string $counterpartyKpp,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        array $lines,
        array $relatedEntityRefs = [],
        public ?string $signedXmlVaultFileRef = null,
        public ?string $documentJcsSha256 = null,
    ) {
        if (trim($this->operationId) === '' || trim($this->idempotencyKey) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_operation_identity',
                detail: 'operationId and idempotencyKey must be non-empty.',
            );
        }

        if ($this->documentRevision < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_document_revision',
                detail: 'documentRevision must be >= 1.',
                context: ['document_revision' => $this->documentRevision],
            );
        }

        if (! in_array($this->accountingDirection, ['receivable_sale', 'payable_purchase'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_accounting_direction',
                detail: 'accountingDirection must be receivable_sale or payable_purchase.',
                context: ['accounting_direction' => $this->accountingDirection],
            );
        }

        if (preg_match('/\A(?:\d{10}|\d{12})\z/', $this->counterpartyInn) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_counterparty_inn',
                detail: 'counterpartyInn must contain 10 or 12 digits.',
            );
        }

        if (preg_match('/\A[A-Z]{3}\z/', $this->currency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_currency',
                detail: 'currency must be an uppercase 3-letter ISO-4217 code.',
                context: ['currency' => $this->currency],
            );
        }

        if ($lines === [] || ! array_is_list($lines)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.empty_document_lines',
                detail: 'FinanceDocumentReadyV1 requires a non-empty list of FinanceDocumentLineV1 items.',
            );
        }

        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;

        foreach ($lines as $line) {
            if (! $line instanceof FinanceDocumentLineV1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'finance.invalid_line_item',
                    detail: 'All lines in FinanceDocumentReadyV1 must be FinanceDocumentLineV1 instances.',
                );
            }
            $sumNet += $line->netMinor;
            $sumVat += $line->vatMinor;
            $sumGross += $line->grossMinor;
        }
        $this->lines = $lines;

        if (
            $this->totalGrossMinor !== $this->totalNetMinor + $this->totalVatMinor
            || $sumNet !== $this->totalNetMinor
            || $sumVat !== $this->totalVatMinor
            || $sumGross !== $this->totalGrossMinor
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.document_totals_mismatch',
                detail: sprintf(
                    'Document totals (%d + %d = %d) do not match line sums (%d + %d = %d).',
                    $this->totalNetMinor,
                    $this->totalVatMinor,
                    $this->totalGrossMinor,
                    $sumNet,
                    $sumVat,
                    $sumGross,
                ),
                context: [
                    'total_net_minor' => $this->totalNetMinor,
                    'total_vat_minor' => $this->totalVatMinor,
                    'total_gross_minor' => $this->totalGrossMinor,
                    'sum_net_minor' => $sumNet,
                    'sum_vat_minor' => $sumVat,
                    'sum_gross_minor' => $sumGross,
                ],
            );
        }

        foreach ($relatedEntityRefs as $ref) {
            if (! $ref instanceof EntityRef) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'finance.invalid_related_entity_ref',
                    detail: 'All relatedEntityRefs entries must be EntityRef instances.',
                );
            }
        }
        $this->relatedEntityRefs = $relatedEntityRefs;

        if ($this->documentJcsSha256 !== null && preg_match('/\A[0-9a-f]{64}\z/', $this->documentJcsSha256) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'finance.invalid_document_jcs_sha256',
                detail: 'documentJcsSha256 must be a lowercase 64-character hexadecimal SHA-256 digest.',
            );
        }
    }

    #[\NoDiscard]
    public function withDocumentJcsSha256(string $sha256): self
    {
        return new self(
            operationId: $this->operationId,
            idempotencyKey: $this->idempotencyKey,
            accountId: $this->accountId,
            companyId: $this->companyId,
            sourceModuleSlug: $this->sourceModuleSlug,
            sourceEntityRef: $this->sourceEntityRef,
            documentRevision: $this->documentRevision,
            supersedesEntityRef: $this->supersedesEntityRef,
            documentKind: $this->documentKind,
            documentNumber: $this->documentNumber,
            documentDate: $this->documentDate,
            accountingDirection: $this->accountingDirection,
            counterpartyCompanyRef: $this->counterpartyCompanyRef,
            counterpartyInn: $this->counterpartyInn,
            counterpartyKpp: $this->counterpartyKpp,
            currency: $this->currency,
            totalNetMinor: $this->totalNetMinor,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            lines: $this->lines,
            relatedEntityRefs: $this->relatedEntityRefs,
            signedXmlVaultFileRef: $this->signedXmlVaultFileRef,
            documentJcsSha256: $sha256,
        );
    }

    /**
     * Canonical unsigned document structure used to compute `documentJcsSha256` under RFC 8785 JCS (S02).
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toUnsignedDocumentArray(): array
    {
        return [
            'event_type' => self::EVENT_TYPE,
            'schema_version' => self::SCHEMA_VERSION,
            'operation_id' => $this->operationId,
            'idempotency_key' => $this->idempotencyKey,
            'account_id' => $this->accountId,
            'emitter_scope_id' => $this->companyId,
            'source_module_slug' => $this->sourceModuleSlug,
            'source_entity_ref' => $this->sourceEntityRef->toUrn(),
            'document_revision' => $this->documentRevision,
            'supersedes_entity_ref' => $this->supersedesEntityRef?->toUrn(),
            'document_kind' => $this->documentKind->value,
            'document_number' => $this->documentNumber,
            'document_date' => $this->documentDate->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'),
            'accounting_direction' => $this->accountingDirection,
            'counterparty_entity_ref' => $this->counterpartyCompanyRef->toUrn(),
            'counterparty_inn' => $this->counterpartyInn,
            'counterparty_kpp' => $this->counterpartyKpp,
            'currency' => $this->currency,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'lines' => array_map(
                static fn (FinanceDocumentLineV1 $line): array => $line->toArray(),
                $this->lines,
            ),
            'related_entity_refs' => array_map(
                static fn (EntityRef $ref): string => $ref->toUrn(),
                $this->relatedEntityRefs,
            ),
            'signed_xml_file_ref' => $this->signedXmlVaultFileRef,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toPayloadArray(): array
    {
        $payload = $this->toUnsignedDocumentArray();
        $payload['document_jcs_sha256'] = $this->documentJcsSha256;

        return $payload;
    }
}
