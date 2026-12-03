<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Company\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;

final readonly class CrmRecordAccess
{
    public function __construct(
        private AccessPipeline $access,
        private ScopedDatabasePort $database,
        private CrmRecordRepository $records,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(RecordType $type, string $id, bool $includeArchived = false): array
    {
        return $this->database->run(fn (): array => $this->required($type, $id, includeArchived: $includeArchived));
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public function facts(RecordType $type, array $record, bool $includeArchived = false): array
    {
        $read = fn (): array => $this->currentFacts($type, $record, includeArchived: $includeArchived);

        return $this->database->isActive() ? $read() : $this->database->run($read);
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function currentFacts(RecordType $type, array $record, bool $lock = false, bool $includeArchived = false): array
    {
        if ($type === RecordType::BankAccount) {
            $record = $this->related($record, RecordType::Requisite, 'requisite_id', $lock, $includeArchived);
        }
        if (in_array($type, [RecordType::Requisite, RecordType::BankAccount], true)) {
            $record = $this->related($record, RecordType::Company, 'crm_company_id', $lock, $includeArchived);
        }
        if ($type === RecordType::CompanyLink) {
            $record = $this->related($record, RecordType::Contact, 'crm_contact_id', $lock, $includeArchived);
        }

        return self::resource($record);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function resource(array $row): array
    {
        return [
            'company_id' => $row['company_id'],
            'owner_id' => $row['owner_id'] ?? null,
            'department_id' => $row['owner_department_id'] ?? null,
        ];
    }

    /** @param list<string> $fields @param array<string, mixed> $record */
    public function prepare(RecordType $type, string $action, array $fields, array $record, ?array $input = null, ?array $facts = null): PreparedAuthorization
    {
        $facts ??= $this->facts($type, $record);
        if ($facts['company_id'] === null && $input === null
            && in_array($type, [RecordType::Pipeline, RecordType::Stage, RecordType::Source, RecordType::LostReason], true)) {
            return $this->access->prepare($type->permission($action), $fields);
        }

        return $this->access->prepare($type->permission($action), $fields, input: $input, resource: $facts);
    }

    /** @param array<string, mixed> $expected @param array<string, mixed> $facts @return array<string, mixed> */
    public function check(RecordType $type, array $expected, array $facts, bool $lock = false): array
    {
        $current = $this->required($type, $expected['id'], $lock);
        if ($current !== $expected || $this->currentFacts($type, $current, $lock) !== $facts) {
            throw SalesProblems::fromCode('authorization_changed', 409, 'The CRM record changed during authorization.', true);
        }

        return $current;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function related(array $row, RecordType $type, string $key, bool $lock, bool $includeArchived): array
    {
        $parent = $this->required($type, $row[$key], $lock, $includeArchived);
        if ($parent['company_id'] !== $row['company_id']) {
            throw self::missing();
        }

        return $parent;
    }

    /** @return array<string, mixed> */
    private function required(RecordType $type, string $id, bool $lock = false, bool $includeArchived = false): array
    {
        return $this->records->find($type, $id, $lock, $includeArchived) ?? throw self::missing();
    }

    /** @param array<string, mixed> $record */
    public static function assertParent(RecordType $type, array $record, ?string $parentId): void
    {
        $key = match ($type) {
            RecordType::Requisite => 'crm_company_id',
            RecordType::BankAccount => 'requisite_id',
            RecordType::CompanyLink => 'crm_contact_id',
            default => null,
        };
        if ($key !== null && $record[$key] !== $parentId) {
            throw self::missing();
        }
    }

    public static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The CRM record is unavailable.');
    }
}
