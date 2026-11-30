<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\SavedView\Services;

use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort;
use FlexCrm\Modules\Tasks\Contracts\SavedViewCompilerPort;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewCursor;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewQuery;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Data\SavedQuery;

final readonly class SavedViewQueryCompiler implements SavedViewCompilerPort
{
    public function __construct(
        private AntiOracleQueryAstGuard $fields,
        private SavedViewRowScope $scope,
        private SavedViewVisibilityPort $visibility,
    ) {}

    public function compile(SavedQuery $view, SavedViewTarget $target, PreparedAuthorization $authorization, array $indexedFields = [],
        ?SavedViewCursor $cursor = null, int $limit = 50): SavedViewQuery
    {
        SixStageAccessPipeline::assertOutsideTransaction($authorization->connection);
        $select = $order = $types = $selectBindings = [];
        if (count($view->sort) > 5) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        foreach ($view->sort as $index => $sort) {
            [$expression, $type, $indexSql, $bindings] = $this->field($sort['field'], $authorization, $target, $indexedFields);
            $direction = match ($sort['direction']) {
                'asc' => 'ASC',
                'desc' => 'DESC',
                default => throw AntiOracleQueryAstGuard::invalid(),
            };
            $alias = 'sort_'.$index;
            if ($indexSql !== null) {
                $expression = "(SELECT {$expression} {$indexSql} ORDER BY {$expression} ASC LIMIT 1)";
            }
            $select[] = "{$expression} AS {$alias}";
            array_push($selectBindings, ...$bindings);
            $order[$alias] = $direction;
            $types[$alias] = $type;
        }
        $order['id'] = 'ASC';
        $types['id'] = 'uuid';
        $filterBindings = [];
        $nodes = 0;
        $filter = $this->filter(JsonDocuments::map($view->filters), $authorization, $target, $indexedFields, $filterBindings, 1, $nodes);
        $visibility = $this->visibility->resolve($authorization, $target);
        SixStageAccessPipeline::assertOutsideTransaction($authorization->connection);
        $scopeBindings = [];
        $scope = $this->scope->predicate($target, $authorization, $visibility, $scopeBindings);
        $cursor ??= new SavedViewCursor('non_null');
        $cursorBindings = [];
        $seek = $this->seek($cursor, $order, $types, $cursorBindings);
        $projection = implode(', ', ['r.id', ...$select]);
        $ordering = implode(', ', array_map(static fn (string $column, string $direction): string =>
            "{$column} {$direction} NULLS LAST", array_keys($order), array_values($order)));
        $table = $target->table();

        return new SavedViewQuery(
            "SELECT page.* FROM (SELECT {$projection} FROM {$table} r WHERE ({$scope}) AND ({$filter})) page
                WHERE {$seek} ORDER BY {$ordering} LIMIT ?",
            [...$selectBindings, ...$scopeBindings, ...$filterBindings, ...$cursorBindings, min(200, max(1, $limit))],
            $cursor->phase,
            $cursor->phase === 'non_null' && $select !== [] ? new SavedViewCursor('null') : null,
        );
    }

    private function filter(array $node, PreparedAuthorization $auth, SavedViewTarget $target, array $fields,
        array &$bindings, int $depth, int &$nodes): string
    {
        if ($depth > 4 || ++$nodes > 50) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        $op = $node['op'] ?? null;
        if (in_array($op, ['and', 'or'], true)) {
            if (!is_array($children = $node['args'] ?? null) || !array_is_list($children)) {
                throw AntiOracleQueryAstGuard::invalid();
            }
            $parts = [];
            foreach ($children as $child) {
                if (!is_array($child)) {
                    throw AntiOracleQueryAstGuard::invalid();
                }
                $parts[] = $this->filter($child, $auth, $target, $fields, $bindings, $depth + 1, $nodes);
            }

            return $parts === [] ? ($op === 'and' ? 'TRUE' : 'FALSE') : '('.implode(' '.strtoupper($op).' ', $parts).')';
        }
        [$column, $type, $indexSql, $indexBindings] = $this->field($node['field'] ?? null, $auth, $target, $fields);
        array_push($bindings, ...$indexBindings);
        if ($op === 'is_null') {
            return $indexSql === null ? "{$column} IS NULL" : "NOT EXISTS (SELECT 1 {$indexSql} AND {$column} IS NOT NULL)";
        }
        $value = $node['value'] ?? null;
        if ($op === 'in') {
            if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
                throw AntiOracleQueryAstGuard::invalid();
            }
            if ($value === []) {
                if ($indexBindings !== []) {
                    array_splice($bindings, -count($indexBindings));
                }

                return 'FALSE';
            }
            foreach ($value as $item) {
                $bindings[] = $this->value($item, $type);
            }
            $comparison = "{$column} IN (".implode(', ', array_fill(0, count($value), "?::{$type}")).')';
        } else {
            $operator = match ($op) {
                'eq' => '=', 'ne' => '<>', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>=',
                default => throw AntiOracleQueryAstGuard::invalid(),
            };
            $bindings[] = $this->value($value, $type);
            $comparison = "{$column} {$operator} ?::{$type}";
        }

        return $indexSql === null ? $comparison : "EXISTS (SELECT 1 {$indexSql} AND {$comparison})";
    }

    /** @return array{string, string, ?string, list<string>} */
    private function field(mixed $field, PreparedAuthorization $auth, SavedViewTarget $target, array $indexed): array
    {
        if (!is_string($field)) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        $this->fields->assertField($auth->fields, $field);
        if (($type = $target->fields()[$field] ?? null) !== null) {
            return ['r.'.$field, $type, null, []];
        }
        $mapping = $indexed[$field] ?? null;
        if ($mapping === null || !$this->uuid($mapping['id'])) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        [$suffix, $value, $type] = match ($mapping['type']) {
            'text' => ['text', 'val_norm', 'text'],
            'num' => ['num', 'val_num', 'numeric'],
            'ts' => ['ts', 'val_ts', 'timestamptz'],
            'uuid' => ['uuid', 'val_uuid', 'uuid'],
            default => throw AntiOracleQueryAstGuard::invalid(),
        };
        $scope = $target->scopeColumn();
        $sql = "FROM tasks.proc_idx_{$suffix} i WHERE i.company_id = r.company_id
            AND i.owner_kind = ? AND i.owner_id = r.id AND i.scope_id = r.{$scope} AND i.field_id = ?::uuid";

        return ['i.'.$value, $type, $sql, [$target->value, $mapping['id']]];
    }

    private function seek(SavedViewCursor $cursor, array $order, array $types, array &$bindings): string
    {
        $columns = array_keys($order);
        $first = $columns[0];
        if (!in_array($cursor->phase, ['null', 'non_null'], true) || ($cursor->phase === 'null' && $first === 'id')) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        $null = $cursor->phase === 'null';
        $predicate = $first.' IS '.($null ? 'NULL' : 'NOT NULL');
        if ($cursor->id === null && $cursor->values === []) {
            return $predicate;
        }
        if ($cursor->id === null || !$this->uuid($cursor->id) || !array_is_list($cursor->values)
            || count($cursor->values) !== count($columns) - 1
            || ($first !== 'id' && ($cursor->values[0] === null) !== $null)) {
            throw AntiOracleQueryAstGuard::invalid();
        }
        $values = [...$cursor->values, $cursor->id];
        $branches = $prefix = $equalities = [];
        foreach ($columns as $i => $column) {
            $type = $types[$column];
            $value = $values[$i];
            if ($value !== null) {
                $value = $this->value($value, $type);
                $cmp = $order[$column] === 'ASC' ? '>' : '<';
                $branches[] = '('.implode(' AND ', [...$prefix, "({$column} {$cmp} ?::{$type} OR {$column} IS NULL)"]).')';
                $bindings = [...$bindings, ...$equalities, $value];
                $prefix[] = "{$column} = ?::{$type}";
                $equalities[] = $value;
            } else {
                $prefix[] = "{$column} IS NULL";
            }
        }

        return $predicate.' AND ('.implode(' OR ', $branches).')';
    }

    private function value(mixed $value, string $type): string
    {
        if ((!is_string($value) && !is_int($value))
            || ($type === 'uuid' && !$this->uuid((string) $value))
            || ($type === 'numeric' && !preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', (string) $value))
            || ($type === 'timestamptz' && !is_string($value))) {
            throw AntiOracleQueryAstGuard::invalid();
        }

        return (string) $value;
    }

    private function uuid(string $id): bool
    {
        return preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id) === 1;
    }
}
