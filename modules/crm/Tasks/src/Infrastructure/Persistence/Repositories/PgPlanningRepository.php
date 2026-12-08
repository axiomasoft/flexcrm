<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Illuminate\Database\Query\Builder;

final readonly class PgPlanningRepository implements PlanningRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function find(PlanningResource $type, string $company, string $id, bool $lock = false): array
    {
        $query = $this->read($type, $company)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null) {
            throw new WireError('tsk_planning_record_not_found', 404, 'Planning record not found.');
        }

        return self::row($row);
    }

    public function page(PlanningResource $type, string $company, ?string $after): array
    {
        $query = $this->read($type, $company)->orderBy('id')->limit(100);
        if ($after !== null) {
            $query->where('id', '>', $after);
        }

        return $query->get()->map(self::row(...))->all();
    }

    public function insert(PlanningResource $type, string $company, array $fields): string
    {
        $id = UuidV7::generate();
        $this->query($type, $company)->insert(['id' => $id, 'company_id' => $company] + $this->writeFields($type, $fields));

        return $id;
    }

    public function update(PlanningResource $type, string $company, string $id, array $fields): void
    {
        $this->query($type, $company)->where('id', $id)->update($this->writeFields($type, $fields));
    }

    public function delete(PlanningResource $type, string $company, string $id): void
    {
        $this->query($type, $company)->where('id', $id)->delete();
    }

    public function registerVerticalType(string $company, string $verticalKey, string $slug, ?string $parentTypeId): string
    {
        $row = $this->db->connection()->selectOne(<<<'SQL'
            INSERT INTO tasks.tsk_task_types (company_id, vertical_key, slug, parent_type_id, source)
            VALUES (?, ?, ?, ?, 'vertical')
            ON CONFLICT (company_id, slug) DO SELECT FOR NO KEY UPDATE
            RETURNING id, source, vertical_key, parent_type_id
            SQL, [$company, $verticalKey, $slug, $parentTypeId], false);
        if ($row === null || $row->source !== 'vertical' || $row->vertical_key !== $verticalKey
            || $row->parent_type_id !== $parentTypeId) {
            throw new WireError('tsk_task_type_conflict', 409, 'An incompatible task type already uses this slug.');
        }

        return $row->id;
    }

    private function query(PlanningResource $type, string $company): Builder
    {
        return $this->db->connection()->table($type->table())->where('company_id', $company);
    }

    private function read(PlanningResource $type, string $company): Builder
    {
        $query = $this->query($type, $company)->select(['id', ...$type->fields()]);
        if ($type === PlanningResource::Stage) {
            $query->selectRaw('to_json(required_field_keys) AS field_keys_json');
        }
        if ($type === PlanningResource::TaskType) {
            $query->addSelect('source');
        }

        return $query;
    }

    private static function row(object $row): array
    {
        $fields = (array) $row;
        if (isset($fields['field_keys_json'])) {
            $fields['required_field_keys'] = json_decode($fields['field_keys_json'], true, 16, JSON_THROW_ON_ERROR);
            unset($fields['field_keys_json']);
        }

        return $fields;
    }

    private function writeFields(PlanningResource $type, array $fields): array
    {
        $fields = array_intersect_key($fields, array_flip($type->fields()));
        if (isset($fields['required_field_keys'])) {
            $keys = array_map(static fn (string $key): string => '"'.addcslashes($key, "\\\\\"").'"', $fields['required_field_keys']);
            $fields['required_field_keys'] = '{'.implode(',', $keys).'}';
        }

        return $fields;
    }
}
