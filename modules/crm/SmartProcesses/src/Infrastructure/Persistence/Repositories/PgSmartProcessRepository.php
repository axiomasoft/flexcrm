<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\SmartProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use FlexCrm\Modules\SmartProcesses\Domain\Schema\FieldDefinition;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

final class PgSmartProcessRepository implements SmartProcessRepository
{
    public function entities(ConnectionInterface $db, string $company, ?string $after): array
    {
        $query = $db->table('tasks.proc_custom_entities')->where('company_id', $company)->where('is_archived', false);
        if ($after !== null) {
            $query->where('id', '>', $after);
        }

        return $query->orderBy('id')->limit(50)->get()->all();
    }

    public function entity(ConnectionInterface $db, string $company, string $slug, bool $lock = false): stdClass
    {
        $query = $db->table('tasks.proc_custom_entities')->where('company_id', $company)->where('slug', $slug)
            ->where('is_archived', false);
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }

        return $query->first() ?? throw SmartProcessesProblems::fromCode('sp_entity_not_found', 404);
    }

    public function createEntity(ConnectionInterface $db, string $company, array $input, array $fields, ?string $vertical): string
    {
        $schema = (string) Str::uuid7();
        $id = (string) Str::uuid7();
        $db->table('tasks.proc_field_schemas')->insert([
            'id' => $schema, 'company_id' => $company, 'owner_kind' => 'smart_process', 'code' => $input['slug'], 'name' => $input['name'],
        ]);
        $db->table('tasks.proc_custom_entities')->insert([
            'id' => $id, 'company_id' => $company, 'field_schema_id' => $schema,
            'source' => $vertical === null ? 'custom' : 'vertical', 'vertical_key' => $vertical,
        ] + $input);
        $rows = array_map(fn (FieldDefinition $field): array => [
            'company_id' => $company, 'schema_id' => $schema, 'field_key' => $field->key, 'field_type' => $field->type->value,
            'is_required' => $field->required, 'required_on_statuses' => self::pgArray($field->requiredOn),
            'options_json' => json_encode($field->options, JSON_THROW_ON_ERROR),
            'default_value_json' => json_encode($field->default, JSON_THROW_ON_ERROR),
            'is_indexed' => $field->indexed, 'is_unique' => $field->unique, 'is_trgm_indexed' => $field->trigram,
            'index_state' => $field->indexed ? 'ready' : 'none',
        ], $fields);
        if ($rows !== []) {
            $db->table('tasks.proc_field_defs')->insert(array_values($rows));
        }

        return $id;
    }

    public function updateEntity(ConnectionInterface $db, string $company, string $id, array $changes): void
    {
        if ($changes !== []) {
            $db->table('tasks.proc_custom_entities')->where('company_id', $company)->where('id', $id)->update($changes);
        }
    }

    public function stages(ConnectionInterface $db, string $company, string $entity): array
    {
        return $db->table('tasks.proc_entity_stages')->where('company_id', $company)->where('entity_def_id', $entity)
            ->select(['id', 'slug', 'name', 'stage_kind', 'sort_order', 'on_enter_proc_def_id'])
            ->selectRaw('to_json(required_field_keys) AS required_field_keys, to_json(allowed_next_stage_ids) AS allowed_next_stage_ids')
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id')->all();
    }

    public function saveStages(ConnectionInterface $db, string $company, string $entity, array $stages): void
    {
        $ids = [];
        foreach ($this->stages($db, $company, $entity) as $stage) {
            $ids[$stage->slug] = $stage->id;
        }
        foreach ($stages as $stage) {
            $ids[$stage['slug']] ??= (string) Str::uuid7();
        }
        // Clear the old initial marker before assigning the new one.
        $db->table('tasks.proc_entity_stages')->where('company_id', $company)->where('entity_def_id', $entity)
            ->where('stage_kind', 'initial')->update(['stage_kind' => 'active']);
        foreach ($stages as $order => $stage) {
            $next = array_map(static fn (string $slug): string => $ids[$slug], $stage['allowed_next'] ?? []);
            $db->table('tasks.proc_entity_stages')->upsert([[
                'id' => $ids[$stage['slug']], 'company_id' => $company, 'entity_def_id' => $entity,
                'slug' => $stage['slug'], 'name' => $stage['name'], 'stage_kind' => $stage['kind'],
                'sort_order' => $order, 'required_field_keys' => self::pgArray($stage['required_field_keys'] ?? []),
                'allowed_next_stage_ids' => self::pgArray($next), 'on_enter_proc_def_id' => $stage['on_enter_proc_def_id'] ?? null,
            ]], ['entity_def_id', 'slug'], [
                'name', 'stage_kind', 'sort_order', 'required_field_keys', 'allowed_next_stage_ids', 'on_enter_proc_def_id',
            ]);
        }
        $db->table('tasks.proc_entity_stages')->where('company_id', $company)->where('entity_def_id', $entity)
            ->whereNotIn('slug', array_column($stages, 'slug'))->delete();
    }

    public function record(ConnectionInterface $db, string $company, string $entity, string $id, bool $lock = false): stdClass
    {
        $query = $db->table('tasks.proc_records')->where('company_id', $company)->where('entity_def_id', $entity)
            ->where('id', $id)->whereNull('archived_at');
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }

        return $query->first() ?? throw SmartProcessesProblems::fromCode('sp_record_not_found', 404);
    }

    public function insertRecord(ConnectionInterface $db, string $company, string $entity, array $data): stdClass
    {
        $id = (string) Str::uuid7();
        $db->table('tasks.proc_records')->insert(['id' => $id, 'company_id' => $company, 'entity_def_id' => $entity] + $data);

        return $this->record($db, $company, $entity, $id);
    }

    public function updateRecord(ConnectionInterface $db, string $company, string $id, array $changes): void
    {
        $db->table('tasks.proc_records')->where('company_id', $company)->where('id', $id)->update($changes);
    }

    public function transitionRecord(ConnectionInterface $db, stdClass $record, string $target): void
    {
        $db->selectOne('SELECT tasks.proc_transition_record(?, ?, ?, ?, ?, ?)', [
            $record->company_id, $record->entity_def_id, $record->id, $record->stage_id, $record->version, $target,
        ], false);
    }

    public function archiveRecord(ConnectionInterface $db, string $company, string $id, int $version): void
    {
        $db->table('tasks.proc_records')->where('company_id', $company)->where('id', $id)
            ->update(['archived_at' => $db->raw('pg_catalog.clock_timestamp()'), 'version' => $version]);
    }

    /** Values have already been checked as field keys, status slugs, or UUIDs. */
    private static function pgArray(array $items): string
    {
        return '{'.implode(',', $items).'}';
    }
}
