<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldIndexRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Entities\CustomFieldDefinition;
use FlexCrm\Modules\SmartProcesses\Domain\Services\CustomFieldValueNormalizer;

/**
 * Synchronous sidecar index synchronizer executed inside the same PostgreSQL transaction as
 * `INSERT/UPDATE/DELETE` on `smart_process.records` (0 runtime DDL, leakproof under FORCE RLS).
 */
final readonly class CustomFieldIndexSynchronizer
{
    public function __construct(
        private CustomFieldDefinitionRepository $definitions,
        private CustomFieldIndexRepository $index,
        private CustomFieldValueNormalizer $normalizer = new CustomFieldValueNormalizer(),
    ) {}

    /**
     * Normalizes custom fields against definitions, enforces 15-indexed / 5-unique quotas,
     * synchronously updates `custom_field_index_entries`, `custom_field_unique_values`,
     * and `custom_field_entity_refs`, and returns the canonical JSONB custom_fields map.
     *
     * @param array<string, mixed> $incomingCustomFields
     * @param array<string, mixed> $existingCustomFields
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function syncForRecord(
        string $companyId,
        string $entityTypeKey,
        string $entityId,
        array $incomingCustomFields,
        bool $partialUpdate = false,
        array $existingCustomFields = [],
    ): array {
        $rows = $this->definitions->listByEntityType($companyId, $entityTypeKey);
        /** @var array<string, CustomFieldDefinition> $defsByUid */
        $defsByUid = [];
        $indexedCount = 0;
        $uniqueCount = 0;

        foreach ($rows as $row) {
            $def = CustomFieldDefinition::fromRow($row);
            $defsByUid[$def->fieldUid] = $def;
            if ($def->isIndexed) {
                ++$indexedCount;
            }
            if ($def->isUnique) {
                ++$uniqueCount;
            }
        }

        if ($indexedCount > CustomFieldDefinition::MAX_INDEXED_FIELDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.index_quota_exceeded',
                detail: sprintf(
                    'Entity type "%s" exceeds maximum of %d indexed custom fields.',
                    $entityTypeKey,
                    CustomFieldDefinition::MAX_INDEXED_FIELDS,
                ),
            );
        }

        if ($uniqueCount > CustomFieldDefinition::MAX_UNIQUE_FIELDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.unique_quota_exceeded',
                detail: sprintf(
                    'Entity type "%s" exceeds maximum of %d unique custom fields.',
                    $entityTypeKey,
                    CustomFieldDefinition::MAX_UNIQUE_FIELDS,
                ),
            );
        }

        foreach (array_keys($incomingCustomFields) as $fieldUid) {
            if (! isset($defsByUid[(string) $fieldUid])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.unknown_custom_field',
                    detail: sprintf('Custom field "%s" is not defined on "%s".', (string) $fieldUid, $entityTypeKey),
                );
            }
        }

        $merged = $partialUpdate
            ? array_merge($existingCustomFields, $incomingCustomFields)
            : $incomingCustomFields;

        /** @var array<string, mixed> $canonicalFields */
        $canonicalFields = [];
        /** @var list<array{field_uid: string, array_ord: int, val_text: ?string, val_num: ?int, val_decimal: ?string, currency_code: ?string, val_ts: ?string, val_range: ?string, val_uuid: ?string, val_bool: ?bool}> $indexEntries */
        $indexEntries = [];
        /** @var list<array{field_uid: string, norm_hash_hex: string}> $uniqueValues */
        $uniqueValues = [];
        /** @var list<array{field_uid: string, target_entity_type: string, target_entity_id: string}> $entityRefs */
        $entityRefs = [];

        foreach ($defsByUid as $uid => $def) {
            $hasValue = array_key_exists($uid, $merged);
            $rawValue = $hasValue ? $merged[$uid] : null;

            if (! $hasValue && ! $def->isRequired) {
                continue;
            }

            $normalized = $this->normalizer->normalize($def, $rawValue);
            if ($normalized['canonical_value'] !== null) {
                $canonicalFields[$uid] = $normalized['canonical_value'];
            }

            foreach ($normalized['index_entries'] as $entry) {
                $indexEntries[] = $entry;
            }

            if ($normalized['unique_hash_hex'] !== null) {
                $uniqueValues[] = [
                    'field_uid' => $uid,
                    'norm_hash_hex' => $normalized['unique_hash_hex'],
                ];
            }

            foreach ($normalized['entity_refs'] as $ref) {
                $entityRefs[] = $ref;
            }
        }

        $this->index->replaceEntriesForEntity($companyId, $entityTypeKey, $entityId, $indexEntries);
        $this->index->replaceUniqueValuesForEntity($companyId, $entityTypeKey, $entityId, $uniqueValues);
        $this->index->replaceEntityRefsForEntity($companyId, $entityTypeKey, $entityId, $entityRefs);

        return $canonicalFields;
    }

    public function purgeForRecord(string $companyId, string $entityTypeKey, string $entityId): void
    {
        $this->index->purgeForEntity($companyId, $entityTypeKey, $entityId);
    }
}
