<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Lightweight tenant projection of an external `iFina` accounting EntityRef stored in
 * `integration.aifina_entity_links` (`ADR-N24`, `CF-22`, 0 float fields, 0 cross-schema FKs).
 */
final readonly class ExternalEntityLink
{
    public const array ALLOWED_EXTERNAL_TYPES = [
        'aifina.invoice',
        'aifina.act_reconciliation',
        'aifina.posting_journal',
    ];

    public const array ALLOWED_STATUSES = [
        'draft',
        'posted',
        'partially_paid',
        'paid',
        'discrepancy',
        'voided',
    ];

    public const array ALLOWED_LINK_ROLES = [
        'primary_source',
        'counterparty',
        'posting_result',
        'reconciliation_subject',
    ];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $externalEntityType,
        public string $externalEntityId,
        public string $externalDocNumber,
        public string $externalDocDate,
        public string $externalStatus,
        public string $localEntityRef,
        public string $linkRole,
        public ?string $accountingAccountCode,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency,
        public string $lastOperationId,
        public DateTimeImmutable $lastSyncedAt,
    ) {
        if (! in_array($this->externalEntityType, self::ALLOWED_EXTERNAL_TYPES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_external_entity_type',
                detail: sprintf('Unsupported external entity type "%s".', $this->externalEntityType),
                context: ['external_entity_type' => $this->externalEntityType],
            );
        }

        if (! in_array($this->externalStatus, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_external_status',
                detail: sprintf('Unsupported external entity status "%s".', $this->externalStatus),
                context: ['external_status' => $this->externalStatus],
            );
        }

        if (! in_array($this->linkRole, self::ALLOWED_LINK_ROLES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_link_role',
                detail: sprintf('Unsupported external entity link role "%s".', $this->linkRole),
                context: ['link_role' => $this->linkRole],
            );
        }

        if ($this->totalGrossMinor !== $this->totalNetMinor + $this->totalVatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.external_link_totals_mismatch',
                detail: sprintf(
                    'ExternalEntityLink grossMinor (%d) must equal netMinor (%d) + vatMinor (%d).',
                    $this->totalGrossMinor,
                    $this->totalNetMinor,
                    $this->totalVatMinor,
                ),
            );
        }

        if (preg_match('/\A[A-Z]{3}\z/', $this->currency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_currency',
                detail: sprintf('Currency "%s" must be an uppercase 3-letter ISO-4217 code.', $this->currency),
            );
        }
    }

    #[\NoDiscard]
    public function externalEntityRef(): string
    {
        return $this->externalEntityType.':'.$this->externalEntityId;
    }

    #[\NoDiscard]
    public function withStatus(string $nextStatus, string $operationId, DateTimeImmutable $syncedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            externalEntityType: $this->externalEntityType,
            externalEntityId: $this->externalEntityId,
            externalDocNumber: $this->externalDocNumber,
            externalDocDate: $this->externalDocDate,
            externalStatus: $nextStatus,
            localEntityRef: $this->localEntityRef,
            linkRole: $this->linkRole,
            accountingAccountCode: $this->accountingAccountCode,
            totalNetMinor: $this->totalNetMinor,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            currency: $this->currency,
            lastOperationId: $operationId,
            lastSyncedAt: $syncedAt,
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'external_entity_type' => $this->externalEntityType,
            'external_entity_id' => $this->externalEntityId,
            'external_entity_ref' => $this->externalEntityRef(),
            'external_doc_number' => $this->externalDocNumber,
            'external_doc_date' => $this->externalDocDate,
            'external_status' => $this->externalStatus,
            'local_entity_ref' => $this->localEntityRef,
            'link_role' => $this->linkRole,
            'accounting_account_code' => $this->accountingAccountCode,
            'total_net_minor' => $this->totalNetMinor,
            'total_vat_minor' => $this->totalVatMinor,
            'total_gross_minor' => $this->totalGrossMinor,
            'currency' => $this->currency,
            'last_operation_id' => $this->lastOperationId,
            'last_synced_at' => $this->lastSyncedAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
