<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Vaulter\Documents\Schema\DocumentsSchema;
use Vaulter\Drive\Schema\DriveSchema;
use Vaulter\Media\Schema\MediaSchema;
use Vaulter\Schema\KernelSchema;

final class VaulterCoreTables
{
    public const GROUPS = [
        KernelSchema::class => ['v_outbox', 'v_outbox_consumers', 'v_outbox_deliveries', 'v_idempotency_keys'],
        MediaSchema::class => ['v_blobs', 'v_blob_references'],
        DriveSchema::class => [
            'v_drives', 'v_nodes', 'v_files', 'v_file_revisions', 'v_file_revision_blobs',
            'v_scan_policy_states', 'v_scan_obligations', 'v_scan_backfill_runs', 'v_scan_requests', 'v_scan_evidence',
            'v_node_grants', 'v_node_shares', 'v_node_user_states', 'v_upload_sessions', 'v_upload_parts',
            'v_activity', 'v_drive_change_heads', 'v_drive_changes',
        ],
        DocumentsSchema::class => [
            'v_node_comments', 'v_documents', 'v_document_revisions', 'v_document_payloads',
            'v_document_sync_states', 'v_document_revision_payloads', 'v_document_revision_sync_states',
        ],
    ];

    public const PARENTS = [
        'v_outbox_consumers' => [],
        'v_outbox_deliveries' => [['outbox_seq', 'v_outbox', 'outbox_seq']],
        'v_blob_references' => [['blob_id', 'v_blobs', 'id']],
        'v_file_revision_blobs' => [['file_revision_id', 'v_file_revisions', 'id'], ['blob_id', 'v_blobs', 'id']],
        'v_scan_requests' => [['obligation_id', 'v_scan_obligations', 'id']],
        'v_upload_parts' => [['upload_session_id', 'v_upload_sessions', 'id']],
        'v_document_payloads' => [['document_id', 'v_documents', 'id']],
        'v_document_sync_states' => [['document_id', 'v_documents', 'id']],
        'v_document_revision_payloads' => [['revision_id', 'v_document_revisions', 'id']],
        'v_document_revision_sync_states' => [['revision_id', 'v_document_revisions', 'id']],
    ];
}
