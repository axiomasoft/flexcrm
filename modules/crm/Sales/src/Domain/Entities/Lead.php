<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Sales lead entity (`sales.leads`). Does NOT store `kanban_rank` (`Boards` owns card positions).
 */
final readonly class Lead
{
    /**
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $pipelineId,
        public string $stageId,
        public string $ownerUserId,
        public string $deptPath,
        public string $title,
        public string $status = 'open',
        public ?string $sourceRequestId = null,
        public ?string $clientCompanyId = null,
        public ?string $contactId = null,
        public int $estimatedAmountMinor = 0,
        public string $currency = 'RUB',
        public array $customFields = [],
        public ?string $convertedDealId = null,
        public int $version = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($title) === '') {
            throw SalesProblems::invalidInput('Lead title must not be empty.');
        }

        if ($estimatedAmountMinor < 0) {
            throw SalesProblems::invalidInput('Lead estimated amount must be non-negative.');
        }

        if (! in_array($status, ['open', 'junk', 'converted'], true)) {
            throw SalesProblems::invalidInput('Invalid lead status.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $custom = $row['custom_fields'] ?? [];
        if (is_string($custom)) {
            $decoded = json_decode($custom, true);
            $custom = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            pipelineId: (string) $row['pipeline_id'],
            stageId: (string) $row['stage_id'],
            ownerUserId: (string) ($row['owner_user_id'] ?? $row['owner_id'] ?? ''),
            deptPath: (string) ($row['dept_path'] ?? 'root'),
            title: (string) ($row['title'] ?? $row['name'] ?? ''),
            status: (string) ($row['status'] ?? 'open'),
            sourceRequestId: isset($row['source_request_id']) && is_string($row['source_request_id']) ? $row['source_request_id'] : null,
            clientCompanyId: isset($row['client_company_id']) && is_string($row['client_company_id']) ? $row['client_company_id'] : null,
            contactId: isset($row['contact_id']) && is_string($row['contact_id']) ? $row['contact_id'] : null,
            estimatedAmountMinor: (int) ($row['estimated_amount_minor'] ?? $row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? $row['amount_currency'] ?? 'RUB'),
            customFields: is_array($custom) ? $custom : [],
            convertedDealId: isset($row['converted_deal_id']) && is_string($row['converted_deal_id']) ? $row['converted_deal_id'] : null,
            version: (int) ($row['version'] ?? 1),
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && is_string($row['updated_at']) ? $row['updated_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'pipeline_id' => $this->pipelineId,
            'stage_id' => $this->stageId,
            'owner_user_id' => $this->ownerUserId,
            'dept_path' => $this->deptPath,
            'title' => $this->title,
            'status' => $this->status,
            'source_request_id' => $this->sourceRequestId,
            'client_company_id' => $this->clientCompanyId,
            'contact_id' => $this->contactId,
            'estimated_amount_minor' => $this->estimatedAmountMinor,
            'currency' => $this->currency,
            'custom_fields' => $this->customFields,
            'converted_deal_id' => $this->convertedDealId,
            'version' => $this->version,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
