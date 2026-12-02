<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * AST Collector #3: Scans migrations AND schema installers (`*Schema.php`, `*Installer.php`,
 * e.g. `AuditSchema::install()`) for both RLS strengthenings (`ENABLE_RLS`, `FORCE_RLS`,
 * `CREATE_POLICY`, `INITPLAN_POLICY`) and weakenings (`DISABLE_RLS`, `NO_FORCE_RLS`,
 * `DROP_POLICY`, `BYPASSRLS`, `GRANT_PUBLIC`).
 *
 * @implements Collector<Node, array<string, mixed>>
 */
final class RlsMigrationCollector implements Collector
{
    private const string RELEVANT_SQL_PATTERN = '/\b(?:CREATE\s+(?:TABLE|POLICY)|ALTER\s+TABLE|DROP\s+POLICY|BYPASSRLS|GRANT\s+.*\bTO\s+PUBLIC)\b/i';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (! $this->isMigrationOrSchemaFile($scope->getFile())) {
            return null;
        }

        $owner = CallEdgeCollector::owner($scope);
        $cell = CallEdgeCollector::cell($scope);

        if ($node instanceof Node\Scalar\String_ && preg_match(self::RELEVANT_SQL_PATTERN, $node->value) === 1) {
            return $this->buildSqlFact($node->value, $owner, $cell, $node->getStartLine());
        }

        if ($node instanceof Node\Scalar\InterpolatedString) {
            $joined = '';
            foreach ($node->parts as $part) {
                $joined .= $part instanceof Node\InterpolatedStringPart ? $part->value : ' __expr__ ';
            }
            if (preg_match(self::RELEVANT_SQL_PATTERN, $joined) === 1) {
                return $this->buildSqlFact($joined, $owner, $cell, $node->getStartLine());
            }
        }

        if ($node instanceof Expr\StaticCall && ! $node->isFirstClassCallable()) {
            $target = CallEdgeCollector::target($node, $scope);
            if (preg_match('/(?:^|\\\\)Schema::create$/i', $target ?? '') === 1) {
                $tableArg = $node->getArgs()[0]->value ?? null;
                $table = $tableArg instanceof Node\Scalar\String_ ? $tableArg->value : '<dynamic>';

                return [
                    'kind' => 'rls_migration',
                    'create' => $table,
                    'strengthenings' => [],
                    'weakenings' => [],
                    'owner' => $owner,
                    'cell' => $cell,
                    'line' => $node->getStartLine(),
                ];
            }
        }

        return null;
    }

    private function isMigrationOrSchemaFile(string $filePath): bool
    {
        $norm = str_replace('\\', '/', $filePath);

        return str_contains($norm, '/database/migrations/')
            || preg_match('/(?:Schema|SchemaInstaller|RlsPolicyBuilder)\.php\z/', $norm) === 1
            || str_contains($norm, 'schema_installer');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSqlFact(string $sql, ?string $owner, ?string $cell, int $line): array
    {
        $strengthenings = [];
        $weakenings = [];

        if (preg_match('/\bENABLE\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) === 1) {
            $strengthenings[] = 'ENABLE_RLS';
        }
        if (preg_match('/\bFORCE\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) === 1 && preg_match('/\bNO\s+FORCE\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) !== 1) {
            $strengthenings[] = 'FORCE_RLS';
        }
        if (preg_match('/\bCREATE\s+POLICY\b/i', $sql) === 1) {
            $strengthenings[] = 'CREATE_POLICY';
        }
        if (preg_match('/\(\s*SELECT\b[^;]*\bcurrent_setting\s*\(/i', $sql) === 1) {
            $strengthenings[] = 'INITPLAN_POLICY';
        }

        if (preg_match('/\bDISABLE\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) === 1) {
            $weakenings[] = 'DISABLE_RLS';
        }
        if (preg_match('/\bNO\s+FORCE\s+ROW\s+LEVEL\s+SECURITY\b/i', $sql) === 1) {
            $weakenings[] = 'NO_FORCE_RLS';
        }
        if (preg_match('/\bDROP\s+POLICY\b/i', $sql) === 1) {
            $weakenings[] = 'DROP_POLICY';
        }
        if (preg_match('/\bBYPASSRLS\b/i', $sql) === 1 && preg_match('/\bNOBYPASSRLS\b/i', $sql) !== 1) {
            $weakenings[] = 'BYPASSRLS';
        }
        if (preg_match('/\bTO\s+PUBLIC\b/i', $sql) === 1) {
            $weakenings[] = 'GRANT_PUBLIC';
        }

        return [
            'kind' => 'rls_migration',
            'sql' => $sql,
            'strengthenings' => array_values(array_unique($strengthenings)),
            'weakenings' => array_values(array_unique($weakenings)),
            'owner' => $owner,
            'cell' => $cell,
            'line' => $line,
        ];
    }
}
