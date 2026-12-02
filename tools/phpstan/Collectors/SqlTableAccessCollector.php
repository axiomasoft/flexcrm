<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FlexChassis\Kernel\Database\Sql\PgTableReferenceScanner;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #2 (replaces `EloquentTableAccessCollector`):
 * Intercepts Eloquent `Model::$table`, `#[Table]`, `DB::*`, `Builder::from/join*`,
 * `ConnectionInterface::*`, and `PDO::prepare/query/exec`. Resolves constant strings
 * through pure-PHP `PgTableReferenceScanner::scan()`, and marks unresolved dynamic SQL
 * fail-closed (`dynamic_sql_unverifiable: true`).
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class SqlTableAccessCollector implements Collector
{
    private const string TABLE_METHOD_REGEX = '/(?:^|\\\\)(?:DB|[A-Za-z]*Connection(?:Interface)?|Builder|QueryBuilder)::(?:table|from|join|leftJoin|rightJoin|crossJoin|joinWhere)$/i';

    private const string RAW_SQL_METHOD_REGEX = '/(?:^|\\\\)(?:DB|[A-Za-z]*Connection(?:Interface)?|PDO|Builder|QueryBuilder)::(?:select|selectOne|selectFromWriteConnection|scalar|cursor|insert|update|delete|statement|unprepared|raw|prepare|query|exec|affectingStatement)$/i';

    private PgTableReferenceScanner $scanner;

    public function __construct(?PgTableReferenceScanner $scanner = null)
    {
        $this->scanner = $scanner ?? new PgTableReferenceScanner();
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);

        // 1. #[Table('schema.table')] attribute on class
        if ($node instanceof Node\Stmt\ClassLike) {
            $table = CallEdgeCollector::attributeValue(CallEdgeCollector::attributes($node), 'table');
            if ($table !== null && $table !== '') {
                [$schema, $name] = $this->splitTable($table);

                return [
                    'kind' => 'sql_table_access',
                    'source' => 'attribute',
                    'table' => $table,
                    'tables' => [['schema' => $schema, 'table' => $name, 'access' => 'WRITE']],
                    'cte_names' => [],
                    'dynamic_sql_unverifiable' => false,
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }
        }

        // 2. Eloquent Model::$table property
        if ($node instanceof Node\Stmt\Property
            && ($scope->getClassReflection()?->isSubclassOf('Illuminate\\Database\\Eloquent\\Model') ?? false)) {
            foreach ($node->props as $property) {
                if ($property->name->toString() === 'table' && $property->default !== null) {
                    $resolved = $this->resolveConstantStrings($property->default, $scope);
                    if ($resolved === []) {
                        return [
                            'kind' => 'sql_table_access',
                            'source' => 'eloquent_model',
                            'table' => '<dynamic>',
                            'tables' => [],
                            'cte_names' => [],
                            'dynamic_sql_unverifiable' => true,
                            'owner' => $owner,
                            'cell' => $cell,
                            'line' => $node->getStartLine(),
                        ];
                    }
                    $tables = [];
                    foreach ($resolved as $tbl) {
                        [$schema, $name] = $this->splitTable($tbl);
                        $tables[] = ['schema' => $schema, 'table' => $name, 'access' => 'WRITE'];
                    }

                    return [
                        'kind' => 'sql_table_access',
                        'source' => 'eloquent_model',
                        'table' => $resolved[0],
                        'tables' => $tables,
                        'cte_names' => [],
                        'dynamic_sql_unverifiable' => false,
                        'owner' => $owner,
                        'cell' => $cell,
                        'line' => $node->getStartLine(),
                    ];
                }
            }
        }

        if (! $node instanceof Expr\CallLike || $node->isFirstClassCallable()) {
            return null;
        }

        $target = CallEdgeCollector::target($node, $scope);
        if ($target === null) {
            return null;
        }

        // 3. DB::table / Builder::from / Builder::join* / Connection::table
        if (preg_match(self::TABLE_METHOD_REGEX, $target) === 1) {
            $firstArg = $node->getArgs()[0]->value ?? null;
            if ($firstArg === null) {
                return null;
            }
            // Ignore closure-based join/subquery calls like ->join($sub, ...) when Closure
            if ($firstArg instanceof Expr\Closure || $firstArg instanceof Expr\ArrowFunction) {
                return null;
            }

            $resolved = $this->resolveConstantStrings($firstArg, $scope);
            if ($resolved === []) {
                return [
                    'kind' => 'sql_table_access',
                    'source' => $target,
                    'table' => '<dynamic>',
                    'tables' => [],
                    'cte_names' => [],
                    'dynamic_sql_unverifiable' => true,
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }

            $access = preg_match('/::(?:from|join|leftJoin|rightJoin|crossJoin|joinWhere)$/i', $target) === 1 ? 'READ' : 'WRITE';
            $tables = [];
            foreach ($resolved as $rawTable) {
                // Strip optional " AS alias" or " alias"
                $clean = preg_replace('/\s+(?:as\s+)?[a-z_][a-z0-9_]*\z/i', '', trim($rawTable)) ?? trim($rawTable);
                [$schema, $name] = $this->splitTable($clean);
                $tables[] = ['schema' => $schema, 'table' => $name, 'access' => $access];
            }

            return [
                'kind' => 'sql_table_access',
                'source' => $target,
                'table' => $resolved[0],
                'tables' => $tables,
                'cte_names' => [],
                'dynamic_sql_unverifiable' => false,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        // 4. Raw SQL execution: DB::select/insert/update/delete/statement/unprepared/raw, ConnectionInterface::*, PDO::prepare/query/exec
        if (preg_match(self::RAW_SQL_METHOD_REGEX, $target) === 1) {
            $firstArg = $node->getArgs()[0]->value ?? null;
            if ($firstArg === null) {
                return null;
            }

            // Skip DB::raw() fragments that are expressions (e.g. "COUNT(*)", "NOW()") rather than SQL statements
            $isRawExpr = str_ends_with(strtolower($target), '::raw');

            $resolved = $this->resolveConstantStrings($firstArg, $scope);
            if ($resolved === []) {
                if ($isRawExpr) {
                    return null;
                }

                return [
                    'kind' => 'sql_table_access',
                    'source' => $target,
                    'table' => '<dynamic>',
                    'tables' => [],
                    'cte_names' => [],
                    'dynamic_sql_unverifiable' => true,
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }

            $allTables = [];
            $allCtes = [];
            $anyUnverifiable = false;

            foreach ($resolved as $sql) {
                if ($isRawExpr && preg_match('/\b(?:SELECT|FROM|JOIN|INSERT|UPDATE|DELETE|MERGE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $sql) !== 1) {
                    continue;
                }
                $scan = $this->scanner->scan($sql);
                foreach ($scan['tables'] as $ref) {
                    $allTables[] = $ref;
                }
                foreach ($scan['cte_names'] as $cte) {
                    $allCtes[$cte] = true;
                }
                if ($scan['dynamic_sql_unverifiable']) {
                    $anyUnverifiable = true;
                }
            }

            if ($isRawExpr && $allTables === [] && ! $anyUnverifiable) {
                return null;
            }

            $firstTable = $allTables !== []
                ? (($allTables[0]['schema'] !== null ? $allTables[0]['schema'].'.' : '').$allTables[0]['table'])
                : ($anyUnverifiable ? '<dynamic>' : '');

            if ($firstTable === '' && ! $anyUnverifiable) {
                return null;
            }

            return [
                'kind' => 'sql_table_access',
                'source' => $target,
                'table' => $firstTable !== '' ? $firstTable : '<dynamic>',
                'tables' => $allTables,
                'cte_names' => array_keys($allCtes),
                'dynamic_sql_unverifiable' => $anyUnverifiable,
                'owner' => $owner,
                'cell' => $cell,
                'line' => $node->getStartLine(),
            ];
        }

        return null;
    }

    /**
     * Resolves an AST expression to one or more concrete constant string values via PHPStan type system
     * and direct AST constant-concat folding. Returns empty list when dynamic/unresolvable.
     *
     * @return list<string>
     */
    private function resolveConstantStrings(Expr $expr, Scope $scope): array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return [$expr->value];
        }

        $constStrings = $scope->getType($expr)->getConstantStrings();
        if ($constStrings !== []) {
            $values = [];
            foreach ($constStrings as $cs) {
                $values[] = $cs->getValue();
            }

            return $values;
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = $this->resolveConstantStrings($expr->left, $scope);
            $right = $this->resolveConstantStrings($expr->right, $scope);
            if ($left === [] || $right === []) {
                return [];
            }
            $combined = [];
            foreach ($left as $l) {
                foreach ($right as $r) {
                    $combined[] = $l.$r;
                }
            }

            return $combined;
        }

        return [];
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function splitTable(string $table): array
    {
        $clean = str_replace('"', '', trim($table));
        if (str_contains($clean, '.')) {
            [$schema, $name] = explode('.', $clean, 2);

            return [$schema !== '' ? $schema : null, $name];
        }

        return [null, $clean];
    }
}
