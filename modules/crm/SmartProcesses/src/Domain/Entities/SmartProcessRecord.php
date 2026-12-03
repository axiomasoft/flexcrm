<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Smart Process record holding JSONB `custom_fields` keyed by immutable `field_uid` (`f_01j...`)
 * and protected by optimistic concurrency control (`version`).
 */
final readonly class SmartProcessRecord
{
    /**
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $processTypeId,
        public ?string $pipelineId,
        public ?string $stageId,
        public string $ownerUserId,
        public string $title,
        public array $customFields = [],
        public int $version = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        $titleLen = mb_strlen(trim($title), 'UTF-8');
        if ($titleLen < 1 || $titleLen > 255) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_record_title',
                detail: 'Record title must contain between 1 and 255 characters.',
            );
        }

        if ($version < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_record_version',
                detail: 'Record version must be >= 1.',
            );
        }
    }

    /**
     * @param array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, stage_id: ?string, owner_user_id: string, title: string, custom_fields: array<string, mixed>, version: int, created_at: string, updated_at: string} $row
     */
    #[\NoDiscard]
    public static function fromRow(array $row): self
    {
        return new self(
            id: $row['id'],
            companyId: $row['company_id'],
            processTypeId: $row['process_type_id'],
            pipelineId: $row['pipeline_id'],
            stageId: $row['stage_id'],
            ownerUserId: $row['owner_user_id'],
            title: $row['title'],
            customFields: $row['custom_fields'],
            version: $row['version'],
            createdAt: $row['created_at'],
            updatedAt: $row['updated_at'],
        );
    }

    /**
     * @return array{id: string, company_id: string, process_type_id: string, pipeline_id: ?string, stage_id: ?string, owner_user_id: string, title: string, custom_fields: array<string, mixed>, version: int, created_at: string, updated_at: string}
     */
    #[\NoDiscard]
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'process_type_id' => $this->processTypeId,
            'pipeline_id' => $this->pipelineId,
            'stage_id' => $this->stageId,
            'owner_user_id' => $this->ownerUserId,
            'title' => $this->title,
            'custom_fields' => $this->customFields,
            'version' => $this->version,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
