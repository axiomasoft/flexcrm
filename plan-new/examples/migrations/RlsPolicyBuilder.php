<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;

/**
 * Deterministic PostgreSQL 19 4-command InitPlan RLS builder (`ADR-N34`, `S08`, `S17`).
 * Strictly neutral Ring 0 helper: zero hardcoded product strings (`flexcrm`, `company_id`, `crm_core_*`);
 * all scope columns, GUC names, roles, and visibility SQL functions are passed explicitly by the host migration.
 */
final readonly class RlsPolicyBuilder
{
    private const string IDENT_PATTERN = '/^[a-z][a-z0-9_]{1,62}$/';
    private const string GUC_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/';
    private const string FN_CALL_PATTERN = '/^[a-z][a-z0-9_]{1,62}\.[a-z][a-z0-9_]{1,62}\(\)$/';

    public function __construct(
        private ConnectionInterface $db,
        private string $schema,
    ) {}

    /**
     * Applies parameterized 4-command InitPlan RLS + maintenance policy + runtime/worker grants.
     *
     * @param list<string> $runtimeRoles
     */
    public function enforceScopedRls(
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesFunctionCall,
        string $maintenanceRole,
        array $runtimeRoles,
    ): void {
        $tbl = $this->qualify($table);
        $col = $this->assertIdent($scopeColumn);
        $maint = $this->assertIdent($maintenanceRole);
        if (preg_match(self::FN_CALL_PATTERN, $visibleScopesFunctionCall) !== 1) {
            throw new \InvalidArgumentException("Unsafe visibility function call '{$visibleScopesFunctionCall}'.");
        }
        $activeScopeExpr = $this->gucUuidExpr($activeScopeGuc);

        $this->db->statement("ALTER TABLE {$tbl} ENABLE ROW LEVEL SECURITY");
        $this->db->statement("ALTER TABLE {$tbl} FORCE ROW LEVEL SECURITY");
        $this->db->statement("REVOKE ALL ON TABLE {$tbl} FROM PUBLIC");

        foreach ($runtimeRoles as $role) {
            $r = $this->assertIdent($role);
            $this->db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE {$tbl} TO {$r}");
        }
        $this->db->statement("GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE {$tbl} TO {$maint}");

        $readPredicate = "{$col} = ANY((SELECT {$visibleScopesFunctionCall}))";
        $writePredicate = "{$col} = {$activeScopeExpr}";

        $this->db->statement("CREATE POLICY {$table}_select_rls ON {$tbl} FOR SELECT USING ({$readPredicate})");
        $this->db->statement("CREATE POLICY {$table}_insert_rls ON {$tbl} FOR INSERT WITH CHECK ({$writePredicate})");
        $this->db->statement("CREATE POLICY {$table}_update_rls ON {$tbl} FOR UPDATE USING ({$readPredicate}) WITH CHECK ({$writePredicate})");
        $this->db->statement("CREATE POLICY {$table}_delete_rls ON {$tbl} FOR DELETE USING ({$writePredicate})");
        $this->db->statement("CREATE POLICY {$table}_maint_rls ON {$tbl} AS PERMISSIVE FOR ALL TO {$maint} USING (true) WITH CHECK (true)");
    }

    public function gucUuidExpr(string $gucName): string
    {
        if (preg_match(self::GUC_PATTERN, $gucName) !== 1) {
            throw new \InvalidArgumentException("Invalid GUC variable name '{$gucName}'.");
        }

        return "(SELECT NULLIF(pg_catalog.current_setting('{$gucName}', true), '')::uuid)";
    }

    private function qualify(string $table): string
    {
        return $this->assertIdent($this->schema) . '.' . $this->assertIdent($table);
    }

    private function assertIdent(string $ident): string
    {
        if (preg_match(self::IDENT_PATTERN, $ident) !== 1) {
            throw new \InvalidArgumentException("Unsafe SQL identifier '{$ident}'.");
        }

        return $ident;
    }
}
