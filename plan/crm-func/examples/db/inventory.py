#!/usr/bin/env python3
"""Select the planning scope from the read-only PG catalog export."""

import argparse
import json
from pathlib import Path


TENANT = {
    'public': 'tenant_binding',
    'meta': 'schema_migrations',
    'org': 'users companies company_members departments dept_closure department_members invitations entitlement_cache',
    'access': 'roles role_permissions user_role_assignments acc_role_assignments active_role_sessions acc_entity_shares resource_acls acc_account_epochs acc_subject_epochs epoch_fence acc_app_seat_assignments acc_seat_pool_caps entity_field_search_index',
    'projects': 'projects project_members project_department_bindings project_entity_links outbox_events',
    'tasks': 'tasks projects stages sprints task_types task_targets dependencies task_coassignees task_watchers checklist_items time_logs timers wakeups recurrence_rules saved_views saved_view_scopes tasks_wire_commands spawn_receipts',
    'boards': 'boards board_columns board_card_positions entity_dependencies',
    'entities': 'entity_type_catalog entity_relations search_documents',
    'views': 'saved_views saved_view_pins saved_view_shares',
    'settings': '*',
    'smart_process': '*',
    'calendar': 'calendars calendar_shares events event_instances event_overrides attendees reminders calendar_changes sync_outbound_intents resource_bookings booking_consents',
    'sales': 'activities activity_targets contacts contact_channels contact_company companies company_requisites company_bank_accounts requests leads deals sources stages pipelines conversations inbox_bindings deal_contacts deal_items deal_quotes deal_quote_snapshots quote_snapshots stage_history timeline timeline_entries timeline_targets relation_defs relations conversion_funnel_daily marketing_consents marketing_suppressions marketing_delivery_intents counterparty_identifiers merge_redirects',
    'commerce': 'company_stores orders quotes quote_line_items deal_quote_links cmz_stores cmz_channels cmz_url_routes cmz_order_lines cmz_orders cmz_payments cmz_refunds cmz_claims cmz_returns cmz_return_lines cmz_stock_items cmz_stock_levels cmz_stock_movements cmz_stock_locations cmz_stock_reservations cmz_stock_reservation_lines cmz_stock_sources cmz_stock_transfers cmz_stock_transfer_lines cmz_operation_receipts cmz_order_events cmz_campaigns cmz_promotions cmz_outbox_messages',
    'workflows': 'templates definitions definition_versions versions instances executions approval_steps approval_assignments approval_ballots steps step_tokens tokens incidents automation_rules automation_runs sod_policies',
    'files': 'v_drives v_nodes v_node_user_states v_node_grants v_node_shares v_node_comments v_node_ancestors v_activity v_files v_file_revisions v_documents v_document_revisions v_document_payloads v_document_revision_payloads v_document_sync_states v_document_revision_sync_states v_document_revision_pins v_document_comment_anchors v_collaboration_heads v_collaboration_updates v_collaboration_receipts v_collaboration_permission_versions v_scan_evidence v_blob_references blob_pointers legal_holds document_legal_holds legal_holds_events erasure_jobs erasure_job_items templates template_versions render_jobs',
    'messenger': 'entity_channels entity_subscriptions channel_scopes channel_company_grants attachment_intents thread_subscriptions realtime_publish_intents retention_policies erasure_executions chatom_msg_channels chatom_msg_messages chatom_msg_attachments chatom_msg_members chatom_msg_receipts chatom_ent_channels chatom_ent_messages chatom_ent_attachments chatom_ent_receipts chatom_omni_channels chatom_omni_messages chatom_omni_attachments chatom_omni_receipts',
    'notifications': '*',
    'feed': 'post_meta stream_entries post_mentions post_discussions backend_bindings announcements_ack announcement_targets polls poll_options poll_participation poll_ballots activity_stream_entries sck_posts sck_post_revisions sck_group_members sck_groups sck_surface_instances sck_tombstones sck_receipts sck_outbox',
    'audit': 'log audit_log erasure_jobs erasure_receipts',
    'integration': 'events deliveries operation_receipts carrier_intents',
}
CONTROL = {
    'provisioning': 'schema_migrations cp_accounts cp_domains cp_provisioning_sagas tenant_pg_templates tenant_pg_resources tenant_pg_operations',
    'identity': '*',
    'entitlements': 'cp_entitlement_snapshots cp_entitlement_epoch_heads cp_signing_keys trf_grants trf_seat_allocations',
}


def relation_name(row):
    return f"{row['schema']}.{row['name']}"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('scope', choices=['tenant', 'control'])
    parser.add_argument('catalog', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    scopes = TENANT if args.scope == 'tenant' else CONTROL
    with args.catalog.open(encoding='utf-8') as stream:
        rows = [json.loads(line) for line in stream]
    selected = {
        relation_name(row) for row in rows
        if row['kind'] == 'relation' and not row['partition'] and (
            scopes.get(row['schema']) == '*' or row['name'] in scopes.get(row['schema'], '').split()
        )
    }
    count = 0
    with args.output.open('w', encoding='utf-8') as stream:
        for row in rows:
            if row['kind'] == 'relation' and not (
                relation_name(row) in selected or selected.intersection(row.get('view_dependencies') or [])
            ):
                continue
            stream.write(json.dumps(row, ensure_ascii=False, sort_keys=True, separators=(',', ':')) + '\n')
            count += 1
    print(f'{args.scope}: {len(rows)} строк полного каталога, {count} в срезе')


if __name__ == '__main__':
    main()
