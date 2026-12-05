<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\SmartProcesses\Domain\Contracts\CustomFieldDefinitionRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PgCustomFieldDefinitionRepository implements CustomFieldDefinitionRepository
{
    private const string COLUMNS = <<<'SQL'
        id::text AS id, company_id::text AS company_id, entity_type_key, field_uid, field_slug, field_type,
        decimal_scale, dictionary_id::text AS dictionary_id, formula_ast::text AS formula_ast,
        is_indexed, is_unique, is_required, config_json::text AS config_json
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
    ) {}

    public function listByEntityType(string $companyId, string $entityTypeKey): array
    {
        $rows = $this->connection()->select(
            'SELECT d.id::text AS id, d.company_id::text AS company_id, d.entity_type_key, d.field_uid, d.field_slug,
                    d.field_type, d.decimal_scale, d.dictionary_id::text AS dictionary_id,
                    d.formula_ast::text AS formula_ast, d.is_indexed, d.is_unique, d.is_required,
                    d.config_json::text AS config_json,
                    o.id::text AS option_id, o.company_id::text AS option_company_id,
                    o.field_definition_id::text AS option_field_definition_id,
                    o.option_key, o.label, o.sort_order
             FROM smart_process.custom_field_definitions d
             LEFT JOIN smart_process.custom_field_options o
               ON o.company_id = d.company_id AND o.field_definition_id = d.id
             WHERE d.company_id = ?::uuid AND d.entity_type_key = ?
             ORDER BY d.field_slug ASC, o.sort_order ASC, o.option_key ASC',
            [$companyId, $entityTypeKey],
            false,
        );

        $result = [];
        $positions = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $id = (string) $row->id;
            if (! isset($positions[$id])) {
                $positions[$id] = count($result);
                $result[] = self::hydrate($row, []);
            }
            if (! isset($row->option_id) || $row->option_id === '') {
                continue;
            }
            $result[$positions[$id]]['options'][] = self::option(
                (string) $row->option_id,
                (string) $row->option_company_id,
                (string) $row->option_field_definition_id,
                (string) $row->option_key,
                (string) $row->label,
                (int) ($row->sort_order ?? 0),
            );
        }

        return $result;
    }

    public function findByUid(string $companyId, string $entityTypeKey, string $fieldUid): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.custom_field_definitions
             WHERE company_id = ?::uuid AND entity_type_key = ? AND field_uid = ?',
            [$companyId, $entityTypeKey, $fieldUid],
            false,
        );

        if (! is_object($row)) {
            return null;
        }

        $hydrated = self::hydrate($row, []);
        $hydrated['options'] = $this->listOptions($companyId, $hydrated['id']);

        return $hydrated;
    }

    public function findBySlug(string $companyId, string $entityTypeKey, string $fieldSlug): ?array
    {
        $row = $this->connection()->selectOne(
            'SELECT '.self::COLUMNS.'
             FROM smart_process.custom_field_definitions
             WHERE company_id = ?::uuid AND entity_type_key = ? AND field_slug = ?',
            [$companyId, $entityTypeKey, $fieldSlug],
            false,
        );

        if (! is_object($row)) {
            return null;
        }

        $hydrated = self::hydrate($row, []);
        $hydrated['options'] = $this->listOptions($companyId, $hydrated['id']);

        return $hydrated;
    }

    public function countIndexed(string $companyId, string $entityTypeKey): int
    {
        $row = $this->connection()->selectOne(
            'SELECT COUNT(*)::int AS cnt
             FROM smart_process.custom_field_definitions
             WHERE company_id = ?::uuid AND entity_type_key = ? AND is_indexed = true',
            [$companyId, $entityTypeKey],
            false,
        );

        return is_object($row) ? (int) ($row->cnt ?? 0) : 0;
    }

    public function countUnique(string $companyId, string $entityTypeKey): int
    {
        $row = $this->connection()->selectOne(
            'SELECT COUNT(*)::int AS cnt
             FROM smart_process.custom_field_definitions
             WHERE company_id = ?::uuid AND entity_type_key = ? AND is_unique = true',
            [$companyId, $entityTypeKey],
            false,
        );

        return is_object($row) ? (int) ($row->cnt ?? 0) : 0;
    }

    public function upsertDefinition(array $definition, array $options = []): array
    {
        $formulaJson = $definition['formula_ast'] !== null
            ? json_encode($definition['formula_ast'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $configJson = json_encode(
            $definition['config_json'] === [] ? (object) [] : $definition['config_json'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $row = $this->connection()->selectOne(
            'INSERT INTO smart_process.custom_field_definitions
                (id, company_id, entity_type_key, field_uid, field_slug, field_type, decimal_scale,
                 dictionary_id, formula_ast, is_indexed, is_unique, is_required, config_json)
             VALUES (?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?::uuid, ?::jsonb, ?, ?, ?, ?::jsonb)
             ON CONFLICT (company_id, entity_type_key, field_uid) DO UPDATE
                SET field_slug = EXCLUDED.field_slug,
                    field_type = EXCLUDED.field_type,
                    decimal_scale = EXCLUDED.decimal_scale,
                    dictionary_id = EXCLUDED.dictionary_id,
                    formula_ast = EXCLUDED.formula_ast,
                    is_indexed = EXCLUDED.is_indexed,
                    is_unique = EXCLUDED.is_unique,
                    is_required = EXCLUDED.is_required,
                    config_json = EXCLUDED.config_json,
                    updated_at = pg_catalog.clock_timestamp()
             RETURNING '.self::COLUMNS,
            [
                $definition['id'],
                $definition['company_id'],
                $definition['entity_type_key'],
                $definition['field_uid'],
                $definition['field_slug'],
                $definition['field_type'],
                $definition['decimal_scale'],
                $definition['dictionary_id'],
                $formulaJson,
                $definition['is_indexed'],
                $definition['is_unique'],
                $definition['is_required'],
                $configJson,
            ],
            false,
        );

        $defId = is_object($row) ? (string) $row->id : $definition['id'];
        $companyId = $definition['company_id'];

        $this->connection()->delete(
            'DELETE FROM smart_process.custom_field_options
             WHERE company_id = ?::uuid AND field_definition_id = ?::uuid',
            [$companyId, $defId],
        );

        $storedOptions = [];
        foreach ($options as $idx => $opt) {
            $optId = UuidV7::generate();
            $this->connection()->insert(
                'INSERT INTO smart_process.custom_field_options
                    (id, company_id, field_definition_id, option_key, label, sort_order)
                 VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?)',
                [$optId, $companyId, $defId, $opt['option_key'], $opt['label'], $opt['sort_order']],
            );
            $storedOptions[] = [
                'id' => $optId,
                'company_id' => $companyId,
                'field_definition_id' => $defId,
                'option_key' => $opt['option_key'],
                'label' => $opt['label'],
                'sort_order' => $opt['sort_order'],
            ];
        }

        return is_object($row) ? self::hydrate($row, $storedOptions) : ($definition + ['options' => $storedOptions]);
    }

    public function listOptions(string $companyId, string $fieldDefinitionId): array
    {
        $rows = $this->connection()->select(
            'SELECT id::text AS id, company_id::text AS company_id, field_definition_id::text AS field_definition_id,
                    option_key, label, sort_order
             FROM smart_process.custom_field_options
             WHERE company_id = ?::uuid AND field_definition_id = ?::uuid
             ORDER BY sort_order ASC, option_key ASC',
            [$companyId, $fieldDefinitionId],
            false,
        );

        $options = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $options[] = self::option(
                    (string) $row->id,
                    (string) $row->company_id,
                    (string) $row->field_definition_id,
                    (string) $row->option_key,
                    (string) $row->label,
                    (int) ($row->sort_order ?? 0),
                );
            }
        }

        return $options;
    }

    /**
     * @return array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}
     */
    private static function option(
        string $id,
        string $companyId,
        string $fieldDefinitionId,
        string $optionKey,
        string $label,
        int $sortOrder,
    ): array {
        return [
            'id' => $id,
            'company_id' => $companyId,
            'field_definition_id' => $fieldDefinitionId,
            'option_key' => $optionKey,
            'label' => $label,
            'sort_order' => $sortOrder,
        ];
    }

    /**
     * @param list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}> $options
     * @return array{id: string, company_id: string, entity_type_key: string, field_uid: string, field_slug: string, field_type: string, decimal_scale: ?int, dictionary_id: ?string, formula_ast: ?array<string, mixed>, is_indexed: bool, is_unique: bool, is_required: bool, config_json: array<string, mixed>, options: list<array{id: string, company_id: string, field_definition_id: string, option_key: string, label: string, sort_order: int}>}
     */
    private static function hydrate(object $row, array $options): array
    {
        $formula = isset($row->formula_ast) ? json_decode((string) $row->formula_ast, true, 64, JSON_THROW_ON_ERROR) : null;
        $config = json_decode((string) ($row->config_json ?? '{}'), true, 64, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'entity_type_key' => (string) $row->entity_type_key,
            'field_uid' => (string) $row->field_uid,
            'field_slug' => (string) $row->field_slug,
            'field_type' => (string) $row->field_type,
            'decimal_scale' => isset($row->decimal_scale) ? (int) $row->decimal_scale : null,
            'dictionary_id' => isset($row->dictionary_id) ? (string) $row->dictionary_id : null,
            'formula_ast' => is_array($formula) ? $formula : null,
            'is_indexed' => self::toBool($row->is_indexed ?? false),
            'is_unique' => self::toBool($row->is_unique ?? false),
            'is_required' => self::toBool($row->is_required ?? false),
            'config_json' => is_array($config) ? $config : [],
            'options' => $options,
        ];
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
