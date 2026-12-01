<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Services;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository;
use FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class EntityCatalog
{
    private const array FIELDS = [
        'id', 'slug', 'name', 'plural_name', 'icon', 'allow_kanban', 'is_lockable', 'default_proc_def_id', 'source',
        'vertical_key', 'field_schema_id', 'permission_keys', 'fields', 'fields.id', 'fields.field_key',
        'fields.field_type', 'fields.index_state', 'fields.is_indexed', 'fields.is_unique', 'fields.is_trgm_indexed',
        'fields.is_required', 'fields.required_on_statuses', 'fields.options', 'fields.default',
        'fields.default.amount_minor', 'fields.default.currency', 'fields.default.id', 'fields.default.kind',
        'stages', 'stages.id', 'stages.slug', 'stages.name', 'stages.stage_kind', 'stages.sort_order',
        'stages.required_field_keys', 'stages.allowed_next_stage_ids', 'stages.on_enter_proc_def_id',
    ];

    public function __construct(
        private SmartProcessAccess $access,
        private SmartProcessRepository $store,
        private ProjectionRepository $fields,
    ) {}

    public function prepare(string $operation = 'manage', ?array $input = null): PreparedAuthorization
    {
        $auth = $this->access->prepare('sp.entity.'.$operation, $input, self::FIELDS);
        $this->access->requireCompanyScope($auth);

        return $auth;
    }

    public function describe(ConnectionInterface $db, PreparedAuthorization $auth, stdClass $entity, bool $detail = true): array
    {
        $row = array_intersect_key((array) $entity, array_flip(self::FIELDS));
        $row['permission_keys'] = self::permissionKeys($entity);
        if ($detail) {
            $row['fields'] = array_values(array_map(static function (stdClass $field): array {
                return [
                    'id' => $field->id, 'field_key' => $field->field_key, 'field_type' => $field->field_type,
                    'is_indexed' => $field->is_indexed, 'is_unique' => $field->is_unique, 'is_trgm_indexed' => $field->is_trgm_indexed,
                    'index_state' => $field->index_state, 'is_required' => $field->is_required,
                    'required_on_statuses' => json_decode($field->statuses_json, true, flags: JSON_THROW_ON_ERROR),
                    'options' => json_decode($field->options_json, true, flags: JSON_THROW_ON_ERROR),
                    'default' => json_decode($field->default_value_json ?? 'null', true, flags: JSON_THROW_ON_ERROR),
                ];
            }, $this->fields->fields($db, $auth->companyId, $entity->field_schema_id)));
            $row['stages'] = array_values(array_map(static function (stdClass $stage): array {
                $stage = (array) $stage;
                foreach (['required_field_keys', 'allowed_next_stage_ids'] as $name) {
                    $stage[$name] = json_decode($stage[$name], true, flags: JSON_THROW_ON_ERROR);
                }

                return $stage;
            }, $this->store->stages($db, $auth->companyId, $entity->id)));
        }

        return $this->access->project($auth, $row);
    }

    /** @return non-empty-list<string> */
    public static function permissionKeys(stdClass $entity): array
    {
        return explode(',', trim($entity->permission_keys, '{}'));
    }
}
