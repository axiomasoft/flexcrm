<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Sales deal aggregate (`sales.deals`). Does NOT store `kanban_rank` (`Boards` owns card positions).
 */
final readonly class Deal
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
        public DealClosingStatus $status = DealClosingStatus::Open,
        public ?string $sourceLeadId = null,
        public ?string $clientCompanyId = null,
        public int $amountMinor = 0,
        public string $amountCurrency = 'RUB',
        public ?string $lostReasonCode = null,
        public ?string $pendingGateStageId = null,
        public array $customFields = [],
        public int $version = 1,
        public ?string $closedAt = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($title) === '') {
            throw SalesProblems::invalidInput('Deal title must not be empty.');
        }

        if ($amountMinor < 0) {
            throw SalesProblems::invalidInput('Deal amount_minor must be non-negative.');
        }

        if (preg_match('/^[A-Z]{3}$/D', $amountCurrency) !== 1) {
            throw SalesProblems::invalidInput('Deal amount_currency must be an ISO 4217 alpha-3 code.');
        }
    }

    #[\NoDiscard]
    public function initiateClosingApproval(string $targetWonStageId): self
    {
        if (! $this->status->canTransitionTo(DealClosingStatus::ClosingApprovalPending)) {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'Deal cannot enter closing_approval_pending from its current status.');
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            pipelineId: $this->pipelineId,
            stageId: $this->stageId,
            ownerUserId: $this->ownerUserId,
            deptPath: $this->deptPath,
            title: $this->title,
            status: DealClosingStatus::ClosingApprovalPending,
            sourceLeadId: $this->sourceLeadId,
            clientCompanyId: $this->clientCompanyId,
            amountMinor: $this->amountMinor,
            amountCurrency: $this->amountCurrency,
            lostReasonCode: null,
            pendingGateStageId: $targetWonStageId,
            customFields: $this->customFields,
            version: $this->version + 1,
            closedAt: null,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    #[\NoDiscard]
    public function finalizeWon(string $wonStageId, string $closedAt): self
    {
        if ($this->status !== DealClosingStatus::ClosingApprovalPending) {
            throw SalesProblems::fromCode('deal_not_pending_closing_approval', 409, 'Deal must be in closing_approval_pending before finalizing won.');
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            pipelineId: $this->pipelineId,
            stageId: $wonStageId,
            ownerUserId: $this->ownerUserId,
            deptPath: $this->deptPath,
            title: $this->title,
            status: DealClosingStatus::Won,
            sourceLeadId: $this->sourceLeadId,
            clientCompanyId: $this->clientCompanyId,
            amountMinor: $this->amountMinor,
            amountCurrency: $this->amountCurrency,
            lostReasonCode: null,
            pendingGateStageId: null,
            customFields: $this->customFields,
            version: $this->version + 1,
            closedAt: $closedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    #[\NoDiscard]
    public function moveToStage(
        string $targetStageId,
        DealClosingStatus $targetStatus,
        ?string $lostReasonCode = null,
        ?string $closedAt = null,
    ): self {
        if ($targetStatus === DealClosingStatus::Won) {
            return $this->initiateClosingApproval($targetStageId);
        }

        if (! $this->status->canTransitionTo($targetStatus)) {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'Deal cannot transition to target stage status.');
        }

        if ($targetStatus === DealClosingStatus::Lost && ($lostReasonCode === null || trim($lostReasonCode) === '')) {
            throw SalesProblems::fromCode('lost_reason_required', 422, 'Moving a deal to lost requires lost_reason_code.');
        }

        return new self(
            id: $this->id,
            companyId: $this->companyId,
            pipelineId: $this->pipelineId,
            stageId: $targetStageId,
            ownerUserId: $this->ownerUserId,
            deptPath: $this->deptPath,
            title: $this->title,
            status: $targetStatus,
            sourceLeadId: $this->sourceLeadId,
            clientCompanyId: $this->clientCompanyId,
            amountMinor: $this->amountMinor,
            amountCurrency: $this->amountCurrency,
            lostReasonCode: $targetStatus === DealClosingStatus::Lost ? $lostReasonCode : null,
            pendingGateStageId: null,
            customFields: $this->customFields,
            version: $this->version + 1,
            closedAt: $targetStatus->isClosed() ? $closedAt : null,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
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
            status: DealClosingStatus::from((string) ($row['status'] ?? 'open')),
            sourceLeadId: isset($row['source_lead_id']) && is_string($row['source_lead_id']) ? $row['source_lead_id'] : null,
            clientCompanyId: isset($row['client_company_id']) && is_string($row['client_company_id']) ? $row['client_company_id'] : null,
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            amountCurrency: (string) ($row['amount_currency'] ?? 'RUB'),
            lostReasonCode: isset($row['lost_reason_code']) && is_string($row['lost_reason_code']) ? $row['lost_reason_code'] : null,
            pendingGateStageId: isset($row['pending_gate_stage_id']) && is_string($row['pending_gate_stage_id']) ? $row['pending_gate_stage_id'] : null,
            customFields: is_array($custom) ? $custom : [],
            version: (int) ($row['version'] ?? 1),
            closedAt: isset($row['closed_at']) && is_string($row['closed_at']) ? $row['closed_at'] : null,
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
            'status' => $this->status->value,
            'source_lead_id' => $this->sourceLeadId,
            'client_company_id' => $this->clientCompanyId,
            'amount_minor' => $this->amountMinor,
            'amount_currency' => $this->amountCurrency,
            'lost_reason_code' => $this->lostReasonCode,
            'pending_gate_stage_id' => $this->pendingGateStageId,
            'custom_fields' => $this->customFields,
            'version' => $this->version,
            'closed_at' => $this->closedAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
