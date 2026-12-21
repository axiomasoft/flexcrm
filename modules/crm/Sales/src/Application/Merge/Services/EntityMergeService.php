<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Merge\Services;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Sales\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Contracts\MergeEventPublisher;
use FlexCrm\Modules\Sales\Contracts\RecordType;

final readonly class EntityMergeService
{
    public function __construct(
        private AccessPipeline $access,
        private CrmRecordAccess $records,
        private EntityMergeRepository $merges,
        private MergeEventPublisher $events,
        private LocalEntityCapPort $quotas,
        private ?IdempotencyRepository $idempotency = null,
    ) {}

    /** @return list<string> */
    public static function mergeableFields(RecordType $type): array
    {
        return match ($type) {
            RecordType::Contact => ['full_name', 'first_name', 'last_name', 'middle_name', 'primary_phone', 'primary_email'],
            RecordType::Company => [
                'name', 'entity_kind', 'inn', 'kpp', 'ogrn', 'foreign_tax_id',
                'country_iso2', 'domain_root', 'industry_code', 'primary_phone', 'primary_email',
            ],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    public function preview(RecordType $type, string $survivorId, string $victimId): array
    {
        if (!in_array($type, [RecordType::Company, RecordType::Contact], true) || $survivorId === $victimId) {
            throw SalesProblems::fromCode('invalid_merge', 422, 'Select two different CRM records of the same type.');
        }
        $mergeable = self::mergeableFields($type);
        $survivor = $this->records->snapshot($type, $survivorId, includeArchived: false);
        $victim = $this->records->snapshot($type, $victimId, includeArchived: false);
        $edit = $this->records->prepare($type, 'edit', ['id', ...$mergeable], $survivor, []);
        $delete = $this->records->prepare($type, 'delete', ['id', ...$mergeable], $victim, []);
        if ($survivor['company_id'] !== $edit->companyId || $victim['company_id'] !== $edit->companyId) {
            throw CrmRecordAccess::missing();
        }

        return $this->access->execute($edit, function () use ($edit, $delete, $type, $survivor, $victim, $mergeable): array {
            $this->access->execute($delete, static fn (): null => null);
            if ($survivor['merged_into_id'] !== null || $victim['merged_into_id'] !== null) {
                throw SalesProblems::fromCode('merge_conflict', 409, 'One of the selected records is already merged.', true);
            }
            $fields = [];
            foreach ($mergeable as $field) {
                if (!self::canSelectField($edit, $delete, $field)) {
                    continue;
                }
                $fields[] = [
                    'field' => $field,
                    'survivor_value' => $survivor[$field] ?? null,
                    'victim_value' => $victim[$field] ?? null,
                    'default_source' => 'survivor',
                    'allowed_sources' => ['survivor', 'victim'],
                ];
            }
            $links = $this->merges->previewLinks($type, $edit->companyId, (string) $survivor['id'], (string) $victim['id']);

            return [
                'entity_type' => $type->value,
                'survivor_id' => (string) $survivor['id'],
                'victim_id' => (string) $victim['id'],
                'expected_versions' => [
                    (string) $survivor['id'] => (int) ($survivor['version'] ?? 1),
                    (string) $victim['id'] => (int) ($victim['version'] ?? 1),
                ],
                'fields' => $fields,
                'transferable_links' => $links,
            ];
        });
    }

    /**
     * @param array{key: string, hash: string}|null $idempotency
     * @param array<string, int>|null $expectedVersions
     * @param array<string, 'survivor'|'victim'> $selection
     */
    public function merge(
        RecordType $type,
        string $survivorId,
        string $victimId,
        ?array $idempotency = null,
        ?array $expectedVersions = null,
        array $selection = [],
    ): void {
        if (!in_array($type, [RecordType::Company, RecordType::Contact], true) || $survivorId === $victimId) {
            throw SalesProblems::fromCode('invalid_merge', 422, 'Select two different CRM records of the same type.');
        }
        $canReplay = $idempotency !== null && $this->idempotency !== null;
        $survivor = $this->records->snapshot($type, $survivorId, includeArchived: $canReplay);
        $victim = $this->records->snapshot($type, $victimId, includeArchived: $canReplay);
        $selectedFields = array_keys($selection);
        $authFields = $selectedFields === [] ? [] : ['id', ...$selectedFields];
        $edit = $this->records->prepare($type, 'edit', $authFields, $survivor, []);
        $delete = $this->records->prepare($type, 'delete', $authFields, $victim, []);
        if ($survivor['company_id'] !== $edit->companyId || $victim['company_id'] !== $edit->companyId) {
            throw CrmRecordAccess::missing();
        }
        $hasArchivedRecord = isset($survivor['archived_at']) || isset($victim['archived_at']);
        $metric = $type === RecordType::Contact && !$hasArchivedRecord ? $type->quota() : null;
        $cap = $metric === null ? null : $this->quotas->prepare($edit->accountId, 'crm.contact.archive', $metric, $edit->policyEpoch);

        $this->access->execute($edit, function () use (
            $edit, $delete, $type, $survivor, $victim, $cap, $metric, $hasArchivedRecord, $idempotency, $expectedVersions, $selection,
        ): void {
            $this->access->execute($delete, static fn (): null => null);
            foreach (array_keys($selection) as $field) {
                if (!self::canSelectField($edit, $delete, $field)) {
                    throw SalesProblems::fromCode('field_forbidden', 403, 'Selected merge field is not accessible.');
                }
            }
            $scope = 'crm.'.$type->value.'.merge';
            if ($idempotency !== null && $this->idempotency !== null) {
                $replay = $this->idempotency->begin($edit->companyId, $scope, $idempotency['key'], $idempotency['hash']);
                if ($replay !== null) {
                    return;
                }
            }
            if ($hasArchivedRecord) {
                throw CrmRecordAccess::missing();
            }
            $current = $this->merges->lockPair($type, $edit->companyId, $survivor['id'], $victim['id']);
            $lockedSurvivor = $current[$survivor['id']] ?? null;
            $lockedVictim = $current[$victim['id']] ?? null;
            if ($lockedSurvivor !== $survivor || $lockedVictim !== $victim
                || $survivor['merged_into_id'] !== null || $victim['merged_into_id'] !== null) {
                throw SalesProblems::fromCode('merge_conflict', 409, 'One of the selected records changed.', true);
            }
            if ($expectedVersions !== null) {
                $sVer = (int) ($lockedSurvivor['version'] ?? 0);
                $vVer = (int) ($lockedVictim['version'] ?? 0);
                if (($expectedVersions[$survivor['id']] ?? null) !== $sVer || ($expectedVersions[$victim['id']] ?? null) !== $vVer) {
                    throw SalesProblems::fromCode('merge_conflict', 409, 'Expected record versions do not match.', true);
                }
            }
            $resolvedFields = [];
            foreach ($selection as $field => $source) {
                if ($source === 'victim') {
                    $resolvedFields[$field] = $lockedVictim[$field] ?? null;
                }
            }
            if ($cap !== null && $metric !== null) {
                $cap->assertAndIncrement($edit->companyId, $metric, -1);
            }
            $version = $this->merges->merge($type, $edit->companyId, $edit->actorId, $survivor, $victim, $resolvedFields, $selection);
            $traceparent = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
            $this->events->publish($type, $survivor['id'], $victim['id'], $version, $traceparent);
            if ($idempotency !== null && $this->idempotency !== null) {
                $this->idempotency->complete($edit->companyId, $scope, $idempotency['key'], 204, []);
            }
        });
    }

    private static function canSelectField(PreparedAuthorization $edit, PreparedAuthorization $delete, string $field): bool
    {
        $editAllowed = $edit->fields->rules === []
            || $edit->fields->mode($field)->rank() >= FieldPolicyMode::ReadWrite->rank();
        $deleteAllowed = $delete->fields->rules === []
            || $delete->fields->mode($field)->rank() >= FieldPolicyMode::ReadOnly->rank();

        return $editAllowed && $deleteAllowed;
    }
}
