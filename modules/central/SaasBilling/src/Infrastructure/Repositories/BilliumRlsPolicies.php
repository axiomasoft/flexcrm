<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Repositories;

use Billium\Core\Internal\Database\BilliumRls;
use Illuminate\Database\Connection;
use RuntimeException;

final class BilliumRlsPolicies
{
    public const array GROUP_COUNTS = ['A' => 58, 'B' => 60, 'C' => 5, 'D1' => 1, 'D2a' => 3, 'D2b' => 2, 'D3' => 20, 'D4' => 3];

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
        'billium_execution_recon_binding' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_reconciliation_run p'
            .' WHERE p.id = __SCHEMA__.billium_execution_recon_binding.run_id)',
        'billium_execution_recon_item' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_recon_page p'
            .' WHERE p.run_id = __SCHEMA__.billium_execution_recon_item.run_id AND p.page_no = __SCHEMA__.billium_execution_recon_item.page_no)',
        'billium_execution_recon_page' => 'EXISTS (SELECT 1 FROM __SCHEMA__.billium_execution_recon_binding p'
            .' WHERE p.run_id = __SCHEMA__.billium_execution_recon_page.run_id)',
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

        BilliumRls::groupA($db, $groups['A'], 'billing');
        BilliumRls::groupB($db, $groups['B'], 'billing');
        BilliumRls::groupC($db, $groups['C'], 'billing');
        BilliumRls::groupD1($db, $groups['D1'], 'billing');
        BilliumRls::groupD2a($db, $groups['D2a'], 'billing');
        BilliumRls::groupD2b($db, $groups['D2b'], 'billing');
        BilliumRls::groupD3($db, self::PARENT_POLICIES, 'billing');
        BilliumRls::groupD4($db, $groups['D4'], 'billing');
        foreach ($groups as $group => $tables) {
            foreach ($tables as $table) {
                $policy = 'rls_'.$table.($group === 'D4' ? '_select' : '');
                $db->statement("ALTER POLICY {$policy} ON billing.{$table} TO cp_runtime, cp_worker");
            }
        }
    }
}
