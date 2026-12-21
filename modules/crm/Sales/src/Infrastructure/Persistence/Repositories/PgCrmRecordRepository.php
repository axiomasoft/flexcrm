<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use Illuminate\Database\Query\Builder;

final readonly class PgCrmRecordRepository implements CrmRecordRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function create(RecordType $type, string $company, array $fields): array
    {
        $id = $this->query($type)->insertGetId(['company_id' => $company] + $this->storageFields($fields));

        $this->updatePrimaryChannels($type, $company, (string) $id, $fields);

        return $this->find($type, (string) $id) ?? throw self::missing();
    }

    public function find(RecordType $type, string $id, bool $lock = false, bool $includeArchived = false): ?array
    {
        $query = $this->query($type)->where('id', $id)->useWritePdo();
        if (!$includeArchived) {
            $query->whereNull('archived_at');
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();

        return $row === null ? null : $this->decodeAddresses((array) $row);
    }

    public function change(RecordType $type, string $company, string $id, array $fields): array
    {
        $db = $this->database->connection();
        if (in_array($type, [RecordType::Company, RecordType::Contact], true)) {
            $fields['version'] = $db->raw('version + 1');
            $fields['updated_at'] = $db->raw('pg_catalog.clock_timestamp()');
        }
        if (array_key_exists('archived_at', $fields)) {
            $fields['archived_at'] = $db->raw('pg_catalog.clock_timestamp()');
        }
        $changed = $this->query($type)->where('id', $id)->where('company_id', $company)->whereNull('archived_at')
            ->update($this->storageFields($fields));

        if ($changed !== 1) {
            throw self::missing();
        }

        $this->updatePrimaryChannels($type, $company, $id, $fields);

        return array_key_exists('archived_at', $fields) ? [] : ($this->find($type, $id) ?? throw self::missing());
    }

    public function hasOpenDeals(string $company, string $counterpartyId): bool
    {
        $db = $this->database->connection();
        if ($db->scalar("SELECT pg_catalog.to_regclass('sales.deals')", [], false) === null) {
            return false;
        }

        return $db->table('sales.deals')->useWritePdo()->where('company_id', $company)
            ->where('crm_company_id', $counterpartyId)->where('status', 'open')->whereNull('archived_at')->exists();
    }

    public function page(RecordType $type, ?string $after, ?string $parent = null): array
    {
        $query = $this->query($type)->whereNull('archived_at')->useWritePdo();
        if (in_array($type, [RecordType::Pipeline, RecordType::Stage, RecordType::LostReason], true)) {
            $query->orderBy('sort_order')->orderBy('id');
        } else {
            $query->orderBy('id');
        }
        $query->limit(50);
        if ($after !== null) {
            $query->where('id', '>', $after);
        }
        $parentKey = match ($type) {
            RecordType::Requisite => 'crm_company_id',
            RecordType::BankAccount => 'requisite_id',
            RecordType::CompanyLink => 'crm_contact_id',
            default => null,
        };
        if ($parentKey !== null) {
            $query->where($parentKey, $parent);
        }

        return $query->get()->map(fn (object $row): array => $this->decodeAddresses((array) $row))->all();
    }

    private function query(RecordType $type): Builder
    {
        return $this->database->connection()->table(match ($type) {
            RecordType::Company => 'sales.companies',
            RecordType::Contact => 'sales.contacts',
            RecordType::Pipeline => 'sales.pipelines',
            RecordType::Stage => 'sales.stages',
            RecordType::Source => 'sales.sources',
            RecordType::LostReason => 'sales.lost_reasons',
            RecordType::Requisite => 'sales.company_requisites',
            RecordType::BankAccount => 'sales.company_bank_accounts',
            RecordType::CompanyLink => 'sales.contact_company',
        });
    }

    private function storageFields(array $fields): array
    {
        $bank = $fields['bank_account'] ?? [];
        unset($fields['bank_account']);
        $fields += $bank;

        foreach (['legal_address', 'actual_address', 'postal_address'] as $field) {
            if (isset($fields[$field])) {
                $fields[$field] = json_encode($fields[$field], JSON_THROW_ON_ERROR);
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $fields */
    private function updatePrimaryChannels(RecordType $type, string $company, string $id, array $fields): void
    {
        if (!in_array($type, [RecordType::Contact, RecordType::Company], true)) {
            return;
        }
        $db = $this->database->connection();
        foreach (['phone', 'email'] as $channel) {
            $field = 'primary_'.$channel;
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $value = $fields[$field];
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

    private function decodeAddresses(array $row): array
    {
        foreach (['legal_address', 'actual_address', 'postal_address'] as $field) {
            if (isset($row[$field])) {
                $row[$field] = json_decode((string) $row[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The CRM record is unavailable.');
    }
}
