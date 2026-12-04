<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Inbound triage request buffer (`sales.requests`). Does NOT store `kanban_rank` (`Boards` owns card positions).
 */
final readonly class LeadRequest
{
    /**
     * @param array<string, mixed> $contactPayload
     * @param array<string, mixed> $companyPayload
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $pipelineId,
        public string $stageId,
        public string $ownerUserId,
        public string $title,
        public string $status = 'new',
        public ?string $conversationId = null,
        public ?string $sourceChannel = null,
        public array $contactPayload = [],
        public array $companyPayload = [],
        public ?string $convertedCompanyId = null,
        public ?string $convertedContactId = null,
        public ?string $convertedLeadId = null,
        public ?string $convertedDealId = null,
        public int $version = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($title) === '') {
            throw SalesProblems::invalidInput('Request title must not be empty.');
        }

        if (! in_array($status, ['new', 'triage', 'qualified', 'rejected', 'spam', 'converted'], true)) {
            throw SalesProblems::invalidInput('Invalid request status.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            pipelineId: (string) $row['pipeline_id'],
            stageId: (string) $row['stage_id'],
            ownerUserId: (string) ($row['owner_user_id'] ?? $row['owner_id'] ?? ''),
            title: (string) ($row['title'] ?? $row['subject'] ?? ''),
            status: (string) ($row['status'] ?? 'new'),
            conversationId: isset($row['conversation_id']) && is_string($row['conversation_id']) ? $row['conversation_id'] : null,
            sourceChannel: isset($row['source_channel']) && is_string($row['source_channel']) ? $row['source_channel'] : null,
            contactPayload: self::decodeJsonArray($row['contact_payload'] ?? []),
            companyPayload: self::decodeJsonArray($row['company_payload'] ?? []),
            convertedCompanyId: isset($row['converted_company_id']) && is_string($row['converted_company_id']) ? $row['converted_company_id'] : null,
            convertedContactId: isset($row['converted_contact_id']) && is_string($row['converted_contact_id']) ? $row['converted_contact_id'] : null,
            convertedLeadId: isset($row['converted_lead_id']) && is_string($row['converted_lead_id']) ? $row['converted_lead_id'] : null,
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
            'title' => $this->title,
            'status' => $this->status,
            'conversation_id' => $this->conversationId,
            'source_channel' => $this->sourceChannel,
            'contact_payload' => $this->contactPayload,
            'company_payload' => $this->companyPayload,
            'converted_company_id' => $this->convertedCompanyId,
            'converted_contact_id' => $this->convertedContactId,
            'converted_lead_id' => $this->convertedLeadId,
            'converted_deal_id' => $this->convertedDealId,
            'version' => $this->version,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonArray(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? $raw : [];
    }
}
