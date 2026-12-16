<?php

declare(strict_types=1);

use Billium\Core\Database\BilliumSchema;
use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Billing\Infrastructure\BilliumRlsSessionBridge;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

final class CreateControlPlaneBillingBilliumTablesAndRls extends Migration
{
    protected $connection = 'control_plane';

    private readonly BilliumSchemaInstaller $installer;

    /** @var list<Migration> */
    private readonly array $migrations;

    public function __construct()
    {
        $this->installer = app(BilliumSchemaInstaller::class);
        $this->migrations = $this->installer->loadMigrations();
    }

    public function up(): void
    {
        $this->installer->install(DB::connection($this->getConnection()), $this->migrations);
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        MigrationDownGuard::assertAllowed($connection);
        $this->installer->remove(DB::connection($connection));
    }
}

final readonly class BilliumSchemaInstaller
{
    public function __construct(private DatabaseManager $databases) {}

    /** @param list<Migration> $migrations */
    public function install(Connection $db, array $migrations): void
    {
        if (!class_exists(BilliumSchema::class) || BilliumSchema::current() !== 'billing'
            || config('billium.connection') !== 'billing') {
            throw new RuntimeException('Billium installation requires the schema-aware package configured for the billing schema and runtime connection.');
        }

        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS billing AUTHORIZATION cp_owner;
            REVOKE ALL ON SCHEMA billing FROM PUBLIC;
            GRANT USAGE ON SCHEMA billing TO cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON TABLES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON SEQUENCES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON FUNCTIONS FROM cp_runtime, cp_worker, cp_maintenance;
            SQL);
        if ($db->scalar("SELECT pg_catalog.pg_get_userbyid(nspowner) = 'cp_owner' FROM pg_catalog.pg_namespace WHERE nspname = 'billing'") !== true
            || $this->databases->connection('billing')->getConfig('username') !== 'cp_runtime') {
            throw new RuntimeException('Billium installation requires cp_owner schema ownership and the cp_runtime billing connection.');
        }

        $this->databases->usingConnection($db->getName(), static function () use ($migrations, $db): void {
            foreach ($migrations as $migration) {
                if ($migration->getConnection() !== null) {
                    throw new RuntimeException('Unexpected Billium migration connection or transaction mode.');
                }
                $migration->up();
            }
            if (count($migrations) === 29) {
                // The M1 private-package pin predates Billium PR-2.
                BilliumDocumentDeliverySchema::install($db);
            }
            BilliumRlsPolicies::apply($db);
            BilliumRuntimeGrants::mirrorVendorGrantsToWorker($db);
            BilliumRuntimeGrants::apply($db);
        });
    }

    public function remove(Connection $db): void
    {
        $this->enter($db);
        $tables = array_merge(...array_values(BilliumRlsPolicies::groups()));
        $db->statement('DROP TABLE '.implode(', ', array_map(static fn (string $table): string => 'billing.'.$table, $tables)));
        $signatures = $db->select(<<<'SQL'
            SELECT pg_catalog.format('%I.%I(%s)', n.nspname, p.proname, pg_catalog.pg_get_function_identity_arguments(p.oid)) AS signature
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'billing' AND left(p.proname, 8) = 'billium_' AND p.prokind = 'f'
             ORDER BY p.proname, p.oid
            SQL);
        if ($signatures !== []) {
            $db->statement('DROP FUNCTION '.implode(', ', array_column($signatures, 'signature')));
        }
    }

    /** @return list<Migration> */
    public function loadMigrations(): array
    {
        $paths = SaasBillingServiceProvider::schemaMigrationPaths();
        $files = [];
        foreach ($paths as $path) {
            foreach (glob($path.'/*.php') ?: [] as $file) {
                $name = basename($file);
                if (isset($files[$name])) {
                    throw new RuntimeException('Duplicate Billium schema migration '.$name);
                }
                $files[$name] = $file;
            }
        }
        $delivery = '2026_12_02_600005_extend_document_types_and_delivery_tracking.php';
        $opaque = '2026_12_02_100005_create_billium_opaque_receipt_lookup.php';
        $expectedCount = isset($files[$opaque]) ? 34 : (isset($files[$delivery]) ? 30 : 29);
        if (count($paths) !== 8 || count($files) !== $expectedCount) {
            throw new RuntimeException('Unrecognized Billium production migration set.');
        }
        ksort($files, SORT_STRING);

        return array_values(array_map(static function (string $file): Migration {
            $migration = require $file;
            $allowNoTx = basename($file) === '2026_12_02_100006_backfill_billium_opaque_receipt_lookup.php';
            if (!$migration instanceof Migration || (!$migration->withinTransaction && !$allowNoTx)) {
                throw new RuntimeException('Unexpected Billium migration type or transaction mode.');
            }

            return $migration;
        }, $files));
    }

    private function enter(Connection $db): void
    {
        if ($db->pretending() || $db->transactionLevel() !== 1 || $db->getDriverName() !== 'pgsql'
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                    AND session_user = 'cp_migrator'
                    AND pg_catalog.pg_has_role(session_user, 'cp_owner', 'MEMBER')
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                SQL, [$db->getDatabaseName()], false) !== true) {
            throw new RuntimeException('Billium schema changes require a root PostgreSQL 19 control-plane migration as cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = billing, ext, pg_temp;
            SQL);
    }
}

/** The PR-2 DDL delta for the P0.7a package pin. */
final class BilliumDocumentDeliverySchema
{
    public static function install(Connection $db): void
    {
        foreach (['billium_document_finalization', 'billium_document_series', 'billium_document_legal'] as $table) {
            $db->statement("ALTER TABLE billing.{$table} DROP CONSTRAINT {$table}_document_type_check,
                ADD CONSTRAINT {$table}_document_type_check
                CHECK (document_type IN ('invoice', 'credit_note', 'correction', 'act', 'upd'))");
        }
        $db->unprepared(<<<'SQL'
            ALTER TABLE billing.billium_document_legal
                ADD linked_invoice_ref text,
                ADD linked_invoice_document_id bigint REFERENCES billing.billium_document_legal(id) ON DELETE RESTRICT,
                ADD UNIQUE (id, seller_ref, environment),
                ADD CHECK ((document_type IN ('act','upd')) = (linked_invoice_document_id IS NOT NULL)),
                ADD CHECK ((linked_invoice_document_id IS NULL) = (linked_invoice_ref IS NULL));

            CREATE FUNCTION billing.billium_closing_invoice_guard() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE parent_id bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.linked_invoice_ref, NEW.linked_invoice_document_id) IS DISTINCT FROM
                       (OLD.linked_invoice_ref, OLD.linked_invoice_document_id) THEN
                        RAISE EXCEPTION 'closing invoice link is immutable' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.document_type IN ('act', 'upd') THEN
                    SELECT id INTO parent_id FROM billing.billium_document_legal
                    WHERE seller_ref = NEW.seller_ref AND environment = NEW.environment
                      AND legal_document_ref = NEW.linked_invoice_ref AND document_type = 'invoice' AND status = 'issued'
                    FOR SHARE;
                    IF parent_id IS NULL OR (NEW.linked_invoice_document_id IS NOT NULL
                        AND NEW.linked_invoice_document_id <> parent_id) THEN
                        RAISE EXCEPTION 'closing document requires an issued invoice in scope' USING ERRCODE = '23503';
                    END IF;
                    NEW.linked_invoice_document_id := parent_id;
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION billing.billium_closing_invoice_guard() FROM PUBLIC;
            CREATE TRIGGER billium_closing_invoice_link BEFORE INSERT OR UPDATE OF linked_invoice_ref, linked_invoice_document_id
                ON billing.billium_document_legal FOR EACH ROW EXECUTE FUNCTION billing.billium_closing_invoice_guard();

            CREATE TABLE billing.billium_document_delivery (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                legal_document_id bigint NOT NULL,
                seller_ref text NOT NULL,
                environment text NOT NULL CHECK (environment IN ('test', 'live')),
                attempt_key text NOT NULL,
                channel text NOT NULL,
                status text NOT NULL CHECK (status IN ('queued', 'sent', 'delivered', 'signed', 'rejected', 'failed')),
                external_envelope_id text,
                signed_at timestamptz,
                rejection_reason text,
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                UNIQUE (seller_ref, environment, legal_document_id, attempt_key),
                FOREIGN KEY (legal_document_id, seller_ref, environment)
                    REFERENCES billing.billium_document_legal(id, seller_ref, environment) ON DELETE RESTRICT,
                CHECK ((status = 'signed') = (signed_at IS NOT NULL))
            );
            GRANT SELECT, INSERT, UPDATE (status, external_envelope_id, signed_at, rejection_reason, version, updated_at)
                ON billing.billium_document_delivery TO cp_runtime;
            SQL);
    }
}

final class BilliumRlsPolicies
{
    public const array GROUP_COUNTS = ['A' => 59, 'B' => 60, 'C' => 5, 'D1' => 1, 'D2a' => 3, 'D2b' => 2, 'D3' => 20, 'D4' => 3];

    /** @var array<string, list<string>> */
    private const array GROUPS = [
        'A' => [
            'billium_adjustment',
            'billium_allocation',
            'billium_allocation_receipt',
            'billium_collection_authorization',
            'billium_credit_note',
            'billium_customer_credit',
            'billium_discrepancy_event',
            'billium_execution_admission_conflict',
            'billium_execution_attempt',
            'billium_execution_authorization',
            'billium_execution_business_binding',
            'billium_execution_capability_snapshot',
            'billium_execution_capacity',
            'billium_execution_certified_absence',
            'billium_execution_child_identity',
            'billium_execution_discrepancy',
            'billium_execution_dispatch_work',
            'billium_execution_merchant_credential_revision',
            'billium_execution_merchant_lifecycle_event',
            'billium_execution_merchant_revision',
            'billium_execution_namespace',
            'billium_execution_observation_emission',
            'billium_execution_observation_partition',
            'billium_execution_operation',
            'billium_execution_operation_revision',
            'billium_execution_original_identity_import',
            'billium_execution_original_replay',
            'billium_execution_provider_evidence',
            'billium_execution_provider_fact',
            'billium_execution_provider_identity',
            'billium_execution_provider_work',
            'billium_execution_recon_review',
            'billium_execution_reconciliation_run',
            'billium_execution_repair_receipt',
            'billium_execution_reservation',
            'billium_feed_command_lease',
            'billium_feed_observation_root_scope',
            'billium_fiscal_evidence',
            'billium_fiscal_intent',
            'billium_fiscal_policy',
            'billium_fiscal_projection',
            'billium_import_batch',
            'billium_import_mapping',
            'billium_import_receipt',
            'billium_import_record',
            'billium_invoice',
            'billium_invoice_line',
            'billium_ledger_discrepancy',
            'billium_obligation',
            'billium_observation_owner_binding',
            'billium_observation_park',
            'billium_observed_payment',
            'billium_observed_payment_revision',
            'billium_opaque_receipt_lookup',
            'billium_payment',
            'billium_payment_revision',
            'billium_settlement_intent',
            'billium_settlement_intent_closure',
            'billium_settlement_target',
        ],
        'B' => [
            'billium_collection_case_policy_migration',
            'billium_collection_consent_binding',
            'billium_collection_consent_guard',
            'billium_collection_customer_action',
            'billium_collection_dunning_case',
            'billium_collection_dunning_policy',
            'billium_collection_guard_tombstone',
            'billium_collection_host_signal',
            'billium_collection_manual_intervention',
            'billium_collection_notification',
            'billium_collection_recurring_owner',
            'billium_collection_refund_route',
            'billium_collection_step',
            'billium_collection_work',
            'billium_document_correction',
            'billium_document_credit_note_line',
            'billium_document_delivery',
            'billium_document_finalization',
            'billium_document_finalization_event',
            'billium_document_legal',
            'billium_document_number_journal',
            'billium_document_profile',
            'billium_document_render_blob',
            'billium_document_render_request',
            'billium_document_series',
            'billium_feed_bootstrap_session',
            'billium_feed_partition',
            'billium_idempotency_receipt',
            'billium_inbox_message',
            'billium_outbox_event',
            'billium_rating_booking',
            'billium_rating_correction',
            'billium_rating_event',
            'billium_rating_price_publication',
            'billium_rating_price_version',
            'billium_rating_rated_basis',
            'billium_rating_run',
            'billium_rating_source_frontier',
            'billium_rating_tax_snapshot',
            'billium_refund_reconcile_progress',
            'billium_schedule_billing_correction',
            'billium_schedule_billing_occurrence',
            'billium_schedule_billing_schedule',
            'billium_schedule_component',
            'billium_schedule_correction_head',
            'billium_schedule_occurrence_amendment',
            'billium_schedule_occurrence_outbox',
            'billium_schedule_period',
            'billium_schedule_quote',
            'billium_schedule_revision',
            'billium_usage_aggregate_event',
            'billium_usage_aggregate_series_head',
            'billium_usage_aggregate_snapshot',
            'billium_usage_aggregation_policy',
            'billium_usage_fact',
            'billium_usage_metric',
            'billium_usage_source_completeness',
            'billium_usage_source_finality_contract',
            'billium_usage_source_head',
            'billium_usage_stream',
        ],
        'C' => [
            'billium_feed_observation_command',
            'billium_financial_session',
            'billium_installation_state',
            'billium_module_state',
            'billium_module_transitions',
        ],
        'D1' => [
            'billium_rating_commitment_term',
        ],
        'D2a' => [
            'billium_feed_bootstrap_lease',
            'billium_feed_subscription',
            'billium_outbox_command',
        ],
        'D2b' => [
            'billium_authority_route',
            'billium_intent_binding',
        ],
        'D4' => [
            'billium_event_contract',
            'billium_money_commit_log',
            'billium_outbox_watermark',
        ],
    ];

    /** @var array<string, string> Child table to parent-scope predicate. */
    private const array PARENT_POLICIES = [
        'billium_collection_dispatch_permit' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_collection_authorization p'
            .' WHERE p.step_id = __SCHEMA__.billium_collection_dispatch_permit.step_id)',
        'billium_collection_no_effect' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_collection_authorization p'
            .' WHERE p.step_id = __SCHEMA__.billium_collection_no_effect.step_id)',
        // Pinned FKs carry the same run_id from item to page, binding and the scoped run.
        'billium_execution_recon_binding' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_reconciliation_run p'
            .' WHERE p.id = __SCHEMA__.billium_execution_recon_binding.run_id)',
        'billium_execution_recon_item' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_reconciliation_run p'
            .' WHERE p.id = __SCHEMA__.billium_execution_recon_item.run_id)',
        'billium_execution_recon_page' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_reconciliation_run p'
            .' WHERE p.id = __SCHEMA__.billium_execution_recon_page.run_id)',
        'billium_feed_bootstrap_item' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_feed_bootstrap_session p'
            .' WHERE p.id = __SCHEMA__.billium_feed_bootstrap_item.session_id)',
        'billium_feed_bootstrap_pin_auth' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_feed_bootstrap_lease p'
            .' WHERE p.lease_ref = __SCHEMA__.billium_feed_bootstrap_pin_auth.lease_ref)',
        'billium_feed_observation_scope_link' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_feed_observation_root_scope p'
            .' WHERE p.id = __SCHEMA__.billium_feed_observation_scope_link.scope_id)',
        'billium_financial_session_event' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_financial_session p'
            .' WHERE p.id = __SCHEMA__.billium_financial_session_event.session_id)',
        'billium_inbox_conflict' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_inbox_message p'
            .' WHERE p.id = __SCHEMA__.billium_inbox_conflict.inbox_id)',
        'billium_observed_revision_owner_proof' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_observed_payment_revision p'
            .' WHERE p.id = __SCHEMA__.billium_observed_revision_owner_proof.revision_id)',
        'billium_outbox_command_delivery' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_outbox_command p'
            .' WHERE p.command_ref = __SCHEMA__.billium_outbox_command_delivery.event_id)',
        'billium_outbox_delivery' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_outbox_event p'
            .' WHERE p.event_id = __SCHEMA__.billium_outbox_delivery.event_id)',
        'billium_rating_correction_booking' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_rating_correction p'
            .' WHERE p.id = __SCHEMA__.billium_rating_correction_booking.correction_id)',
        'billium_rating_price_tier' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_rating_price_version p'
            .' WHERE p.id = __SCHEMA__.billium_rating_price_tier.price_version_id)',
        'billium_rating_rated_line' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_rating_rated_basis p'
            .' WHERE p.id = __SCHEMA__.billium_rating_rated_line.basis_id)',
        'billium_schedule_billing_schedule_revision' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_schedule_billing_schedule p'
            .' WHERE p.id = __SCHEMA__.billium_schedule_billing_schedule_revision.schedule_id)',
        'billium_usage_aggregate_distinct_member' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_usage_aggregate_snapshot p'
            .' WHERE p.id = __SCHEMA__.billium_usage_aggregate_distinct_member.snapshot_id)',
        'billium_usage_aggregate_member' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_usage_aggregate_snapshot p'
            .' WHERE p.id = __SCHEMA__.billium_usage_aggregate_member.snapshot_id)',
        'billium_usage_aggregate_reproducibility_event' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_usage_aggregate_snapshot p'
            .' WHERE p.id = __SCHEMA__.billium_usage_aggregate_reproducibility_event.snapshot_id)',
    ];

    /** @return array<string, list<string>> */
    public static function groups(): array
    {
        return array_replace(self::GROUP_COUNTS, self::GROUPS, ['D3' => array_keys(self::PARENT_POLICIES)]);
    }

    public static function apply(Connection $db): void
    {
        $groups = self::groups();
        if (array_map(count(...), $groups) !== self::GROUP_COUNTS) {
            throw new RuntimeException('Billium RLS policy group counts changed.');
        }
        $inventory = array_merge(...array_values($groups));
        sort($inventory, SORT_STRING);
        $live = $db->select(<<<'SQL'
            SELECT c.relname, pg_catalog.pg_get_userbyid(c.relowner) AS owner
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'billing'
               AND c.relkind IN ('r', 'p')
               AND left(c.relname, 8) = 'billium_'
             ORDER BY c.relname COLLATE "C"
            SQL);
        if (array_column($live, 'relname') !== $inventory
            || array_unique(array_column($live, 'owner')) !== ['cp_owner']
            || $db->scalar(<<<'SQL'
                SELECT EXISTS (
                    SELECT FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = 'public' AND left(c.relname, 8) = 'billium_'
                    UNION ALL
                    SELECT FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                    WHERE n.nspname = 'public' AND left(p.proname, 8) = 'billium_'
                )
                SQL) !== false) {
            throw new RuntimeException('The imported Billium schema differs from the approved 152-table inventory.');
        }

        BilliumRlsSessionBridge::applyPolicies($db, $groups, self::PARENT_POLICIES);
        foreach ($groups as $group => $tables) {
            foreach ($tables as $table) {
                $policy = 'rls_'.$table.($group === 'D4' ? '_select' : '');
                $row = $db->selectOne(<<<'SQL'
                    SELECT pg_catalog.pg_get_expr(p.polqual, p.polrelid) AS qual,
                           pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid) AS with_check
                      FROM pg_catalog.pg_policy p
                      JOIN pg_catalog.pg_class c ON c.oid = p.polrelid
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE n.nspname = 'billing' AND c.relname = ? AND p.polname = ?
                    SQL, [$table, $policy]);
                if (!is_object($row) || !is_string($row->qual) || $row->qual === '') {
                    throw new RuntimeException("Missing vendor Billium policy {$policy} on billing.{$table}.");
                }
                $qual = $row->qual;
                $check = is_string($row->with_check) && $row->with_check !== '' ? $row->with_check : $qual;
                $db->statement("DROP POLICY {$policy} ON billing.{$table}");
                if ($group === 'D4') {
                    $db->unprepared(<<<SQL
                        CREATE POLICY rls_{$table}_select ON billing.{$table} AS PERMISSIVE FOR SELECT TO cp_runtime, cp_worker USING ({$qual});
                        CREATE POLICY rls_{$table}_insert ON billing.{$table} AS PERMISSIVE FOR INSERT TO cp_runtime, cp_worker WITH CHECK (false);
                        CREATE POLICY rls_{$table}_update ON billing.{$table} AS PERMISSIVE FOR UPDATE TO cp_runtime, cp_worker USING (false) WITH CHECK (false);
                        CREATE POLICY rls_{$table}_delete ON billing.{$table} AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker USING (false);
                        SQL);
                } else {
                    $db->unprepared(<<<SQL
                        CREATE POLICY rls_{$table}_select ON billing.{$table} AS PERMISSIVE FOR SELECT TO cp_runtime, cp_worker USING ({$qual});
                        CREATE POLICY rls_{$table}_insert ON billing.{$table} AS PERMISSIVE FOR INSERT TO cp_runtime, cp_worker WITH CHECK ({$check});
                        CREATE POLICY rls_{$table}_update ON billing.{$table} AS PERMISSIVE FOR UPDATE TO cp_runtime, cp_worker USING ({$qual}) WITH CHECK ({$check});
                        CREATE POLICY rls_{$table}_delete ON billing.{$table} AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker USING ({$qual});
                        SQL);
                }
                $db->unprepared(<<<SQL
                    GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE billing.{$table} TO cp_maintenance;
                    CREATE POLICY rls_{$table}_maint ON billing.{$table} AS PERMISSIVE FOR ALL TO cp_maintenance USING (true) WITH CHECK (true);
                    SQL);
            }
        }
    }
}

/** Host ACL for the pinned Billium ledger and global control-plane tables. */
final class BilliumRuntimeGrants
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
