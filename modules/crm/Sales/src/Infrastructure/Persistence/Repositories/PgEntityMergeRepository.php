<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Contracts\EntityMergeRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

final readonly class PgEntityMergeRepository implements EntityMergeRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function lockPair(RecordType $type, string $company, string $survivorId, string $victimId): array
    {
        $table = self::table($type);
        $rows = $this->database->connection()->select(<<<SQL
            SELECT * FROM {$table}
            WHERE company_id = ? AND id IN (LEAST(?::uuid, ?::uuid), GREATEST(?::uuid, ?::uuid))
            ORDER BY id FOR UPDATE
            SQL, [$company, $survivorId, $victimId, $survivorId, $victimId], false);
        $records = [];
        foreach ($rows as $row) {
            $records[$row->id] = (array) $row;
        }

        return $records;
    }

    public function previewLinks(RecordType $type, string $company, string $survivorId, string $victimId): array
    {
        $db = $this->database->connection();
        [$key, $other] = $type === RecordType::Company
            ? ['crm_company_id', 'crm_contact_id'] : ['crm_contact_id', 'crm_company_id'];

        $totalVictimLinks = (int) $db->scalar(<<<SQL
            SELECT COUNT(*) FROM sales.contact_company
            WHERE company_id = ? AND {$key} = ? AND archived_at IS NULL
            SQL, [$company, $victimId], false);
        $duplicateLinks = (int) $db->scalar(<<<SQL
            SELECT COUNT(*) FROM sales.contact_company AS v
            WHERE v.company_id = ? AND v.{$key} = ? AND v.archived_at IS NULL
              AND EXISTS (
                SELECT 1 FROM sales.contact_company AS s
                WHERE s.company_id = v.company_id AND s.{$key} = ?
                  AND s.{$other} = v.{$other} AND s.archived_at IS NULL
              )
            SQL, [$company, $victimId, $survivorId], false);

        $deals = 0;
        if ($type === RecordType::Company && $db->scalar("SELECT pg_catalog.to_regclass('sales.deals')", [], false) !== null) {
            $deals = (int) $db->scalar(<<<'SQL'
                SELECT COUNT(*) FROM sales.deals
                WHERE company_id = ? AND crm_company_id = ? AND archived_at IS NULL
                SQL, [$company, $victimId], false);
        } elseif ($type === RecordType::Contact && $db->scalar("SELECT pg_catalog.to_regclass('sales.deal_contacts')", [], false) !== null) {
            $deals = (int) $db->scalar(<<<'SQL'
                SELECT COUNT(*) FROM sales.deal_contacts
                WHERE company_id = ? AND crm_contact_id = ?
                SQL, [$company, $victimId], false);
        }

        $requisites = 0;
        if ($type === RecordType::Company) {
            $requisites = (int) $db->scalar(<<<'SQL'
                SELECT COUNT(*) FROM sales.company_requisites
                WHERE company_id = ? AND crm_company_id = ? AND archived_at IS NULL
                SQL, [$company, $victimId], false);
        }

        return [
            'contact_company_links' => max(0, $totalVictimLinks - $duplicateLinks),
            'duplicate_links' => $duplicateLinks,
            'deals' => $deals,
            'requisites' => $requisites,
        ];
    }

    public function merge(
        RecordType $type,
        string $company,
        string $actor,
        array $survivor,
        array $victim,
        array $resolvedFields = [],
        array $fieldSelection = [],
    ): int {
        $db = $this->database->connection();
        $table = self::table($type);
        $reassigned = $this->rebindLinks($db, $type, $company, $survivor['id'], $victim['id']);
        $resolutionPayload = $fieldSelection === []
            ? ['strategy' => 'keep_survivor']
            : ['strategy' => 'explicit_selection', 'selection' => $fieldSelection];
        $db->table('sales.merge_audit')->insert([
            'company_id' => $company,
            'entity_type' => $type->value,
            'survivor_id' => $survivor['id'],
            'victim_id' => $victim['id'],
            'field_resolution_jsonb' => json_encode($resolutionPayload, JSON_THROW_ON_ERROR),
            'survivor_before_jsonb' => json_encode($survivor, JSON_THROW_ON_ERROR),
            'victim_before_jsonb' => json_encode($victim, JSON_THROW_ON_ERROR),
            'reassigned_refs_jsonb' => json_encode(['contact_company' => $reassigned], JSON_THROW_ON_ERROR),
            'merged_by' => $actor,
        ]);
        $db->table($table)->where('id', $victim['id'])->where('company_id', $company)->update([
            'merged_into_id' => $survivor['id'],
            'archived_at' => $db->raw('pg_catalog.clock_timestamp()'),
            'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
            'version' => $db->raw('version + 1'),
        ]);
        $db->update(<<<'SQL'
            UPDATE sales.duplicate_candidates
            SET resolved_by = ?, resolved_at = pg_catalog.clock_timestamp(), updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND entity_type = ? AND status = 'pending'
              AND (left_entity_id = ? OR right_entity_id = ?)
            SQL, [$actor, $company, $type->value, $victim['id'], $victim['id']]);

        $setClauses = [];
        $bindings = [];
        $allowedCols = self::allowedUpdateColumns($type);
        foreach ($resolvedFields as $column => $value) {
            if (!in_array($column, $allowedCols, true)) {
                throw new InvalidArgumentException("Unsupported merge column: {$column}");
            }
            $setClauses[] = "{$column} = ?";
            $bindings[] = $value;
        }
        $setClauses[] = 'version = version + 1';
        $setClauses[] = 'updated_at = pg_catalog.clock_timestamp()';
        $bindings[] = $company;
        $bindings[] = $survivor['id'];

        $setSql = implode(', ', $setClauses);
        $version = $db->scalar(<<<SQL
            UPDATE {$table} SET {$setSql}
            WHERE company_id = ? AND id = ? RETURNING version
            SQL, $bindings, false);
        if (!is_int($version)) {
            throw new RuntimeException('CRM merge could not update the survivor.');
        }

        $this->syncPrimaryChannels($db, $type, $company, (string) $survivor['id'], $resolvedFields);

        return $version;
    }

    /** @param array<string, mixed> $resolvedFields */
    private function syncPrimaryChannels(Connection $db, RecordType $type, string $company, string $id, array $resolvedFields): void
    {
        foreach (['phone', 'email'] as $channel) {
            $field = 'primary_'.$channel;
            if (!array_key_exists($field, $resolvedFields)) {
                continue;
            }
            $value = $resolvedFields[$field];
            $db->update(<<<'SQL'
                UPDATE sales.contact_channels SET is_primary = false, archived_at = pg_catalog.clock_timestamp()
                WHERE company_id = ? AND owner_type = ? AND owner_id = ? AND channel_type = ?
                  AND is_primary AND archived_at IS NULL AND normalized_value IS DISTINCT FROM ?
                SQL, [$company, $type->value, $id, $channel, $value]);
            if ($value !== null) {
                $db->insert(<<<'SQL'
                    INSERT INTO sales.contact_channels
                        (company_id, owner_type, owner_id, channel_type, raw_value, normalized_value, is_primary)
                    VALUES (?, ?, ?, ?, ?, ?, true)
                    ON CONFLICT (company_id, owner_type, owner_id, channel_type, normalized_value)
                        WHERE archived_at IS NULL DO UPDATE SET is_primary = true
                    SQL, [$company, $type->value, $id, $channel, $value, $value]);
            }
        }
    }

    /** @return list<string> */
    private static function allowedUpdateColumns(RecordType $type): array
    {
        return match ($type) {
            RecordType::Contact => ['full_name', 'first_name', 'last_name', 'middle_name', 'primary_phone', 'primary_email'],
            RecordType::Company => [
                'name', 'entity_kind', 'inn', 'kpp', 'ogrn', 'foreign_tax_id',
                'country_iso2', 'domain_root', 'industry_code', 'primary_phone', 'primary_email',
            ],
            default => throw new InvalidArgumentException('Unsupported merge entity.'),
        };
    }

    /** @return array{moved: list<string>, archived_duplicates: list<string>, demoted_primaries: list<string>} */
    private function rebindLinks(Connection $db, RecordType $type, string $company, string $survivor, string $victim): array
    {
        [$key, $other] = $type === RecordType::Company
            ? ['crm_company_id', 'crm_contact_id'] : ['crm_contact_id', 'crm_company_id'];

        $duplicates = $db->select(<<<SQL
            UPDATE sales.contact_company AS victim_link SET archived_at = pg_catalog.clock_timestamp()
            WHERE victim_link.company_id = ? AND victim_link.{$key} = ? AND victim_link.archived_at IS NULL
              AND EXISTS (
                SELECT 1 FROM sales.contact_company AS survivor_link
                WHERE survivor_link.company_id = victim_link.company_id AND survivor_link.{$key} = ?
                  AND survivor_link.{$other} = victim_link.{$other} AND survivor_link.archived_at IS NULL
              )
            RETURNING id
            SQL, [$company, $victim, $survivor], false);
        $demoted = [];
        if ($type === RecordType::Contact) {
            $demoted = $db->select(<<<'SQL'
                UPDATE sales.contact_company SET is_primary = false
                WHERE company_id = ? AND crm_contact_id = ? AND archived_at IS NULL AND is_primary
                    AND EXISTS (
                        SELECT 1 FROM sales.contact_company
                        WHERE company_id = ? AND crm_contact_id = ? AND archived_at IS NULL AND is_primary
                    )
                RETURNING id
                SQL, [$company, $victim, $company, $survivor], false);
        }
        $moved = $db->select(<<<SQL
            UPDATE sales.contact_company SET {$key} = ?
            WHERE company_id = ? AND {$key} = ? AND archived_at IS NULL RETURNING id
            SQL, [$survivor, $company, $victim], false);
        $ids = static fn (array $rows): array => array_map(static fn (object $row): string => $row->id, $rows);

        return ['moved' => $ids($moved), 'archived_duplicates' => $ids($duplicates), 'demoted_primaries' => $ids($demoted)];
    }

    private static function table(RecordType $type): string
    {
        return match ($type) {
            RecordType::Company => 'sales.companies',
            RecordType::Contact => 'sales.contacts',
            default => throw new InvalidArgumentException('Unsupported merge entity.'),
        };
    }
}
