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

    public function merge(RecordType $type, string $company, string $actor, array $survivor, array $victim): int
    {
        $db = $this->database->connection();
        $table = self::table($type);
        $reassigned = $this->rebindLinks($db, $type, $company, $survivor['id'], $victim['id']);
        $db->table('crm.crm_merge_audit')->insert([
            'company_id' => $company,
            'entity_type' => $type->value,
            'survivor_id' => $survivor['id'],
            'victim_id' => $victim['id'],
            'field_resolution_jsonb' => '{"strategy":"keep_survivor"}',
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
            UPDATE crm.crm_duplicate_candidates
            SET status = 'merged', resolved_by = ?, resolved_at = pg_catalog.clock_timestamp(), updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND entity_type = ? AND status = 'pending'
              AND (left_entity_id = ? OR right_entity_id = ?)
            SQL, [$actor, $company, $type->value, $victim['id'], $victim['id']]);
        $version = $db->scalar(<<<SQL
            UPDATE {$table} SET version = version + 1, updated_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ? RETURNING version
            SQL, [$company, $survivor['id']], false);
        if (!is_int($version)) {
            throw new RuntimeException('CRM merge could not update the survivor.');
        }

        return $version;
    }

    /** @return array{moved: list<string>, archived_duplicates: list<string>, demoted_primaries: list<string>} */
    private function rebindLinks(Connection $db, RecordType $type, string $company, string $survivor, string $victim): array
    {
        [$key, $other] = $type === RecordType::Company
            ? ['crm_company_id', 'crm_contact_id'] : ['crm_contact_id', 'crm_company_id'];

        $duplicates = $db->select(<<<SQL
            UPDATE crm.crm_contact_company AS victim_link SET archived_at = pg_catalog.clock_timestamp()
            WHERE victim_link.company_id = ? AND victim_link.{$key} = ? AND victim_link.archived_at IS NULL
              AND EXISTS (
                SELECT 1 FROM crm.crm_contact_company AS survivor_link
                WHERE survivor_link.company_id = victim_link.company_id AND survivor_link.{$key} = ?
                  AND survivor_link.{$other} = victim_link.{$other} AND survivor_link.archived_at IS NULL
              )
            RETURNING id
            SQL, [$company, $victim, $survivor], false);
        $demoted = [];
        if ($type === RecordType::Contact) {
            $demoted = $db->select(<<<'SQL'
                UPDATE crm.crm_contact_company SET is_primary = false
                WHERE company_id = ? AND crm_contact_id = ? AND archived_at IS NULL AND is_primary
                    AND EXISTS (
                        SELECT 1 FROM crm.crm_contact_company
                        WHERE company_id = ? AND crm_contact_id = ? AND archived_at IS NULL AND is_primary
                    )
                RETURNING id
                SQL, [$company, $victim, $company, $survivor], false);
        }
        $moved = $db->select(<<<SQL
            UPDATE crm.crm_contact_company SET {$key} = ?
            WHERE company_id = ? AND {$key} = ? AND archived_at IS NULL RETURNING id
            SQL, [$survivor, $company, $victim], false);
        $ids = static fn (array $rows): array => array_map(static fn (object $row): string => $row->id, $rows);

        return ['moved' => $ids($moved), 'archived_duplicates' => $ids($duplicates), 'demoted_primaries' => $ids($demoted)];
    }

    private static function table(RecordType $type): string
    {
        return match ($type) {
            RecordType::Company => 'crm.crm_companies',
            RecordType::Contact => 'crm.crm_contacts',
            default => throw new InvalidArgumentException('Unsupported merge entity.'),
        };
    }
}
