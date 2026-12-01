<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Deterministic PostgreSQL 19 4-command InitPlan RLS policy builder.
 * Strictly product-neutral: all schema, table, column, GUC, role, and visibility
 * function names are parameterized and validated against strict SQL identifier regexes.
 */
final readonly class RlsPolicyBuilder
{
    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private const string GUC_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,62}\z/';

    private const string FN_CALL_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\.[a-z_][a-z0-9_]{0,62}\(\)\z/';

    private const int MAX_POLICY_PREFIX_LENGTH = 56;

    private string $schema;

    public function __construct(
        private ConnectionInterface $db,
        string $schema,
    ) {
        $this->schema = self::assertIdentifier($schema, 'schema');
    }

    public function schema(): string
    {
        return $this->schema;
    }

    public static function gucUuidExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT NULLIF(pg_catalog.current_setting('{$guc}', true), '')::uuid)";
    }

    public static function gucTextExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT NULLIF(pg_catalog.current_setting('{$guc}', true), ''))";
    }

    public static function gucUuidArrayExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('{$guc}', true), '')::uuid[], ARRAY[]::uuid[]))";
    }

    /**
     * Generates ENABLE + FORCE RLS and strictly 4 per-command InitPlan policies
     * (SELECT, INSERT, UPDATE, DELETE) with validated identifiers and GUC expressions.
     *
     * @return list<string>
     */
    public static function enforceScopedRls(
        string $schema,
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
    ): array {
        $validSchema = self::assertIdentifier($schema, 'schema');
        $validTable = self::assertIdentifier($table, 'table');
        $validColumn = self::assertIdentifier($scopeColumn, 'scopeColumn');
        $prefix = $policyPrefix !== null
            ? self::assertIdentifier($policyPrefix, 'policyPrefix')
            : $validTable;

        if (strlen($prefix) > self::MAX_POLICY_PREFIX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Policy prefix "%s" exceeds maximum length of %d bytes.',
                $prefix,
                self::MAX_POLICY_PREFIX_LENGTH,
            ));
        }

        $activeExpr = self::gucUuidExpr($activeScopeGuc);
        $modeExpr = self::gucTextExpr($modeGuc);
        $visibleExpr = self::gucUuidArrayExpr($visibleScopesGuc);
        if ($visibleScopesFunctionCall !== null) {
            $validFn = self::assertFunctionCall($visibleScopesFunctionCall);
            $visibleExpr = sprintf('(SELECT %s)', $validFn);
        }

        $qualifiedTable = sprintf('"%s"."%s"', $validSchema, $validTable);
        $quotedColumn = sprintf('"%s"', $validColumn);

        $multiScopeExpr = sprintf(
            "(%s IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND %s = ANY(%s::uuid[]))",
            $modeExpr,
            $quotedColumn,
            $visibleExpr,
        );

        $readPredicate = $nullableScope
            ? sprintf('(%s IS NULL OR %s = %s OR %s)', $quotedColumn, $quotedColumn, $activeExpr, $multiScopeExpr)
            : sprintf('(%s = %s OR %s)', $quotedColumn, $activeExpr, $multiScopeExpr);

        $writePredicate = $nullableScope
            ? sprintf(
                '((%s IS NOT NULL OR %s IS NOT NULL) AND %s IS NOT DISTINCT FROM %s)',
                $activeExpr,
                $modeExpr,
                $quotedColumn,
                $activeExpr,
            )
            : sprintf('%s = %s', $quotedColumn, $activeExpr);

        $selectPolicy = self::assertIdentifier($prefix.'_select', 'selectPolicy');
        $insertPolicy = self::assertIdentifier($prefix.'_insert', 'insertPolicy');
        $updatePolicy = self::assertIdentifier($prefix.'_update', 'updatePolicy');
        $deletePolicy = self::assertIdentifier($prefix.'_delete', 'deletePolicy');

        return [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('CREATE POLICY "%s" ON %s FOR SELECT USING (%s);', $selectPolicy, $qualifiedTable, $readPredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR INSERT WITH CHECK (%s);', $insertPolicy, $qualifiedTable, $writePredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR UPDATE USING (%s) WITH CHECK (%s);', $updatePolicy, $qualifiedTable, $writePredicate, $writePredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR DELETE USING (%s);', $deletePolicy, $qualifiedTable, $writePredicate),
        ];
    }

    /**
     * Alias for enforceScopedRls() preserving parameterized, product-neutral scope bindings.
     *
     * @return list<string>
     */
    public static function enforceCompanyScopedRls(
        string $schema,
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
    ): array {
        return self::enforceScopedRls(
            $schema,
            $table,
            $scopeColumn,
            $activeScopeGuc,
            $visibleScopesGuc,
            $modeGuc,
            $nullableScope,
            $policyPrefix,
            $visibleScopesFunctionCall,
        );
    }

    /**
     * Executes a list of DDL statements on the bound migration connection.
     *
     * @param  list<string>  $statements
     */
    public function apply(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->db->statement($sql);
        }
    }

    /**
     * Applies 4-command InitPlan RLS policies (and optional table grants) directly on the bound connection.
     *
     * @param  list<string>  $runtimeRoles
     */
    public function applyScopedRls(
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
        array $runtimeRoles = [],
    ): void {
        $statements = self::enforceScopedRls(
            $this->schema,
            $table,
            $scopeColumn,
            $activeScopeGuc,
            $visibleScopesGuc,
            $modeGuc,
            $nullableScope,
            $policyPrefix,
            $visibleScopesFunctionCall,
        );

        $this->apply($statements);

        if ($runtimeRoles !== []) {
            $qualifiedTable = sprintf('"%s"."%s"', $this->schema, self::assertIdentifier($table, 'table'));
            $this->db->statement(sprintf('REVOKE ALL ON TABLE %s FROM PUBLIC;', $qualifiedTable));
            foreach ($runtimeRoles as $role) {
                $validRole = self::assertIdentifier($role, 'runtimeRole');
                $this->db->statement(sprintf(
                    'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %s TO "%s";',
                    $qualifiedTable,
                    $validRole,
                ));
            }
        }
    }

    private static function assertIdentifier(string $identifier, string $label): string
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe SQL identifier for %s: "%s".', $label, $identifier));
        }

        return $identifier;
    }

    private static function assertGucName(string $gucName): string
    {
        if (preg_match(self::GUC_PATTERN, $gucName) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe PostgreSQL GUC name: "%s".', $gucName));
        }

        return $gucName;
    }

    private static function assertFunctionCall(string $functionCall): string
    {
        if (preg_match(self::FN_CALL_PATTERN, $functionCall) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe SQL visibility function call: "%s".', $functionCall));
        }

        return $functionCall;
    }
}
