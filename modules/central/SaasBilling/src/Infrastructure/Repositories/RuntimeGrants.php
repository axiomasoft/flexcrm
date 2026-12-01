<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Repositories;

use Illuminate\Database\Connection;
use RuntimeException;

/** Host ACL for the pinned Billium ledger and global control-plane tables. */
final class RuntimeGrants
{
    public const array ROLES = ['cp_runtime', 'cp_worker'];

    public const array LEDGER_TABLES = [
        'billium_obligation',
        'billium_adjustment',
        'billium_customer_credit',
        'billium_settlement_intent',
        'billium_settlement_target',
        'billium_settlement_intent_closure',
        'billium_invoice',
        'billium_invoice_line',
        'billium_observed_payment',
        'billium_observed_payment_revision',
        'billium_payment',
        'billium_payment_revision',
        'billium_allocation',
        'billium_allocation_receipt',
        'billium_credit_note',
        'billium_ledger_discrepancy',
        'billium_discrepancy_event',
        'billium_observation_park',
        'billium_refund_reconcile_progress',
        'billium_observation_owner_binding',
        'billium_observed_revision_owner_proof',
    ];

    public const array ROUTINES = [
        'billium_record_obligation',
        'billium_adjust_obligation',
        'billium_record_customer_credit',
        'billium_declare_settlement_intent',
        'billium_close_settlement_intent_no_effect',
        'billium_allocate',
        'billium_lock_obligation',
        'billium_lock_invoice',
        'billium_lock_payment',
        'billium_lock_customer_credit',
        'billium_lock_settlement_intent',
        'billium_create_invoice',
        'billium_update_invoice_metadata',
        'billium_issue_invoice',
        'billium_close_invoice',
        'billium_mark_invoice_uncollectible',
        'billium_reverse_allocation',
        'billium_issue_credit_note',
        'billium_reallocate_payment',
        'billium_prove_observation_revision',
        'billium_claim_observation_owner',
        'billium_record_observation',
        'billium_project_payment',
        'billium_record_refund_detail',
        'billium_park_observation',
        'billium_release_observation_park',
        'billium_reconcile_refund_basis',
        'billium_amend_obligation_due_policy',
    ];

    public const array PRIVATE_ROUTINES = [
        'billium_ledger_json_safe',
        'billium_invoice_metadata_allowlist',
        'billium_ledger_receipt',
        'billium_observed_payment_guard',
        'billium_obligation_terms_immutable',
        'billium_invoice_freeze',
        'billium_invoice_line_freeze',
        'billium_settlement_intent_guard',
        'billium_allocation_guard',
        'billium_funds_identity_guard',
        'billium_credit_note_guard',
        'billium_adjustment_guard',
        'billium_payment_intent_guard',
        'billium_invoice_replay',
        'billium_ledger_lock_scope',
        'billium_ledger_release',
        'billium_observation_park_guard',
    ];

    public static function apply(Connection $db): void
    {
        if ($db->transactionLevel() === 0 || $db->scalar("SELECT current_user = 'cp_owner'") !== true) {
            throw new RuntimeException('Applying Billium ACLs requires a cp_owner transaction.');
        }

        $roles = implode(', ', self::ROLES);
        $db->statement("GRANT SELECT ON billing.billium_authority_route, billing.billium_intent_binding TO {$roles}");
        $readOnly = [...self::LEDGER_TABLES, ...BilliumRlsPolicies::groups()['D4']];
        foreach ([...$readOnly, 'billium_feed_bootstrap_pin_auth'] as $table) {
            $qualified = 'billing.'.$table;
            $columns = $db->scalar(<<<'SQL'
                SELECT string_agg(pg_catalog.quote_ident(attname), ', ' ORDER BY attnum)
                  FROM pg_catalog.pg_attribute
                 WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped
                SQL, [$qualified]);
            if (!is_string($columns)) {
                throw new RuntimeException('Missing Billium ACL table '.$table);
            }
            $db->statement("REVOKE ALL ON TABLE {$qualified} FROM PUBLIC, {$roles}");
            $db->statement("REVOKE ALL ({$columns}) ON TABLE {$qualified} FROM PUBLIC, {$roles}");
            if (in_array($table, $readOnly, true)) {
                $db->statement("GRANT SELECT ON TABLE {$qualified} TO {$roles}");
            }
        }

        foreach (self::routines($db, self::PRIVATE_ROUTINES) as $routine) {
            $db->statement("REVOKE EXECUTE ON FUNCTION {$routine->signature} FROM PUBLIC, {$roles}");
        }
        foreach (self::routines($db, self::ROUTINES) as $routine) {
            if ($routine->definer !== true || $routine->owner !== 'cp_owner') {
                throw new RuntimeException('Invalid Billium ledger routine owner or security mode.');
            }
            $db->statement("ALTER FUNCTION {$routine->signature} SET search_path = pg_catalog, billing, pg_temp");
            $db->statement("REVOKE ALL ON FUNCTION {$routine->signature} FROM PUBLIC, {$roles}");
            $db->statement("GRANT EXECUTE ON FUNCTION {$routine->signature} TO {$roles}");
        }

        self::assertEffectiveLedgerGrants($db);
    }

    public static function assertEffectiveLedgerGrants(Connection $db): void
    {
        foreach (self::ROLES as $role) {
            $unsafe = $db->scalar(<<<'SQL'
                SELECT EXISTS (
                    SELECT FROM unnest(?::text[]) AS inventory(name)
                    CROSS JOIN LATERAL (SELECT ('billing.' || name)::regclass AS oid) AS table_id
                    WHERE NOT pg_catalog.has_table_privilege(?, oid, 'SELECT')
                       OR pg_catalog.has_table_privilege(?, oid, 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
                       OR pg_catalog.has_any_column_privilege(?, oid, 'INSERT,UPDATE,REFERENCES')
                ) OR EXISTS (
                    SELECT FROM pg_catalog.pg_roles
                    WHERE pg_catalog.pg_has_role(?, oid, 'MEMBER')
                      AND (rolsuper OR rolbypassrls OR rolcreatedb OR rolcreaterole OR rolreplication
                           OR rolname IN ('cp_owner', 'pg_write_all_data'))
                ) OR pg_catalog.has_schema_privilege(?, 'billing', 'CREATE')
                SQL, [self::pgArray(self::LEDGER_TABLES), $role, $role, $role, $role, $role]);
            if ($unsafe !== false) {
                throw new RuntimeException("Unsafe Billium privileges for {$role}.");
            }
        }
    }

    /**
     * Mirror the vendor's declared runtime ACL to the worker. Column grants are copied at column granularity.
     * This runs after the vendor migrations have applied their grants and before the host ledger ACL is enforced.
     */
    public static function mirrorVendorGrantsToWorker(Connection $db): void
    {
        $grants = $db->select(<<<'SQL'
            WITH permissions AS (
                SELECT pg_catalog.format('%I.%I', n.nspname, c.relname) AS object,
                       CASE c.relkind WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END AS kind,
                       a.privilege_type AS privilege, a.grantee
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                  CROSS JOIN LATERAL pg_catalog.aclexplode(c.relacl) a
                 WHERE n.nspname = 'billing' AND c.relkind IN ('r', 'p', 'S') AND left(c.relname, 8) = 'billium_'
                UNION ALL
                SELECT pg_catalog.format('%I.%I', n.nspname, c.relname), 'TABLE',
                       pg_catalog.format('%s (%I)', a.privilege_type, attr.attname), a.grantee
                  FROM pg_catalog.pg_attribute attr
                  JOIN pg_catalog.pg_class c ON c.oid = attr.attrelid
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                  CROSS JOIN LATERAL pg_catalog.aclexplode(attr.attacl) a
                 WHERE n.nspname = 'billing' AND left(c.relname, 8) = 'billium_'
                   AND attr.attnum > 0 AND NOT attr.attisdropped
                UNION ALL
                SELECT pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)),
                       'FUNCTION', a.privilege_type, a.grantee
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                  CROSS JOIN LATERAL pg_catalog.aclexplode(p.proacl) a
                 WHERE n.nspname = 'billing' AND p.prokind = 'f' AND left(p.proname, 8) = 'billium_'
            )
            SELECT object, kind, privilege FROM permissions
             WHERE grantee = 'cp_runtime'::regrole
             ORDER BY kind, object, privilege
            SQL);
        foreach ($grants as $grant) {
            $db->statement("GRANT {$grant->privilege} ON {$grant->kind} {$grant->object} TO cp_worker");
        }
    }

    /** @param list<string> $names */
    private static function routines(Connection $db, array $names): array
    {
        $routines = $db->select(<<<'SQL'
            SELECT p.proname AS name, p.prosecdef AS definer, pg_catalog.pg_get_userbyid(p.proowner) AS owner,
                   pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid))
                       AS signature
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'billing' AND p.prokind = 'f' AND p.proname = ANY(?::text[])
             ORDER BY p.proname
            SQL, [self::pgArray($names)]);
        $actual = array_column($routines, 'name');
        sort($names, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($actual !== $names) {
            throw new RuntimeException('The Billium ledger routine inventory changed.');
        }

        return $routines;
    }

    private static function pgArray(array $names): string
    {
        return '{'.implode(',', $names).'}';
    }
}
