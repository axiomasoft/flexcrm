<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Dynamic Smart Process type (`sp.<slug>`), registered in EntityDirectory with 0 runtime DDL (ADR-N11).
 */
final readonly class SmartProcessType
{
    public const int MAX_INDEXED_FIELDS = 15;

    public const int MAX_UNIQUE_FIELDS = 5;

    public const int MAX_INLINE_OPTIONS = 200;

    public const string SLUG_PATTERN = '/\A[a-z][a-z0-9_]{1,39}\z/';

    public function __construct(
        public string $id,
        public string $companyId,
        public string $slug,
        public string $entityTypeKey,
        public string $title,
        public int $schemaVersion = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_slug',
                detail: sprintf('Smart process slug "%s" must match ^[a-z][a-z0-9_]{1,39}$.', $slug),
            );
        }

        $expectedKey = 'sp.'.$slug;
        if ($entityTypeKey !== $expectedKey) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_entity_type_key',
                detail: sprintf('Smart process entity_type_key must be "%s", got "%s".', $expectedKey, $entityTypeKey),
            );
        }

        $titleLen = mb_strlen(trim($title), 'UTF-8');
        if ($titleLen < 1 || $titleLen > 120) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_title',
                detail: 'Smart process title must contain between 1 and 120 characters.',
            );
        }

        if ($schemaVersion < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_schema_version',
                detail: 'Smart process schema_version must be >= 1.',
            );
        }
    }

    /**
     * @param array{id: string, company_id: string, slug: string, entity_type_key: string, title: string, schema_version: int, created_at: string, updated_at: string} $row
     */
    #[\NoDiscard]
    public static function fromRow(array $row): self
    {
        return new self(
            id: $row['id'],
            companyId: $row['company_id'],
            slug: $row['slug'],
            entityTypeKey: $row['entity_type_key'],
            title: $row['title'],
            schemaVersion: $row['schema_version'],
            createdAt: $row['created_at'],
            updatedAt: $row['updated_at'],
        );
    }

    /**
     * @return array{id: string, company_id: string, slug: string, entity_type_key: string, title: string, schema_version: int, created_at: string, updated_at: string}
     */
    #[\NoDiscard]
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'slug' => $this->slug,
            'entity_type_key' => $this->entityTypeKey,
            'title' => $this->title,
            'schema_version' => $this->schemaVersion,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
