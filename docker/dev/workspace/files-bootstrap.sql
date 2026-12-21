-- Idempotent local dev bootstrap for the Files cell:
-- 1) Ensures files.recent_nodes table + RLS exist (if tenant template predates 2026_12_18_001031).
-- 2) Syncs Files org reference projections (companies, users, roles, departments, members).
-- 3) Ensures a default active company drive ("Общий диск") exists with root folder, owner grant,
--    and ScanPolicyResolver-compatible scan policy states.
BEGIN;
SET LOCAL ROLE office_files_owner;

DO $$
BEGIN
    IF to_regclass('files.recent_nodes') IS NULL THEN
        CREATE TABLE files.recent_nodes (
            company_id uuid NOT NULL,
            id uuid NOT NULL DEFAULT uuidv7(),
            actor_id uuid NOT NULL,
            node_id uuid NOT NULL,
            opened_at timestamptz NOT NULL CHECK (isfinite(opened_at)),
            created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
            PRIMARY KEY (company_id, id),
            UNIQUE (company_id, actor_id, node_id)
        );
        CREATE INDEX recent_nodes_actor_idx ON files.recent_nodes (company_id, actor_id, opened_at DESC, id DESC);
        CREATE INDEX recent_nodes_node_idx ON files.recent_nodes (company_id, node_id);
        CREATE INDEX recent_nodes_expiry_idx ON files.recent_nodes (opened_at, company_id, id);

        ALTER TABLE files.recent_nodes ENABLE ROW LEVEL SECURITY;
        ALTER TABLE files.recent_nodes FORCE ROW LEVEL SECURITY;
        REVOKE ALL ON files.recent_nodes FROM PUBLIC;
        GRANT SELECT, INSERT, UPDATE, DELETE ON files.recent_nodes TO office_files_runtime;
        GRANT ALL ON files.recent_nodes TO office_files_maintenance;

        CREATE POLICY recent_nodes_select ON files.recent_nodes FOR SELECT TO office_files_runtime
            USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            );
        CREATE POLICY recent_nodes_insert ON files.recent_nodes FOR INSERT TO office_files_runtime
            WITH CHECK (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            );
        CREATE POLICY recent_nodes_update ON files.recent_nodes FOR UPDATE TO office_files_runtime
            USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            )
            WITH CHECK (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            );
        CREATE POLICY recent_nodes_delete ON files.recent_nodes FOR DELETE TO office_files_runtime
            USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND actor_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            );
        CREATE POLICY recent_nodes_maint ON files.recent_nodes TO office_files_maintenance
            USING (true) WITH CHECK (true);
        CREATE POLICY recent_nodes_prune_select ON files.recent_nodes FOR SELECT TO office_files_owner
            USING (opened_at <= statement_timestamp() - interval '90 days');
        CREATE POLICY recent_nodes_prune_lock ON files.recent_nodes FOR UPDATE TO office_files_owner
            USING (opened_at <= statement_timestamp() - interval '90 days') WITH CHECK (false);
        CREATE POLICY recent_nodes_prune_delete ON files.recent_nodes FOR DELETE TO office_files_owner
            USING (opened_at <= statement_timestamp() - interval '90 days');
    END IF;
END
$$;

-- ModuleReadiness inspects information_schema.tables as office_files_runtime.
-- RLS policies on v_outbox_consumers remain USING (false), so zero rows are exposed.
GRANT SELECT ON files.v_outbox_consumers TO office_files_runtime;

RESET ROLE;

DO $$
DECLARE
    v_company_id uuid;
    v_owner_id uuid;
    v_drive_id uuid;
    v_root_id uuid;
    v_now timestamp := timezone('UTC', clock_timestamp());
BEGIN
    SELECT id INTO v_company_id
    FROM org.companies
    WHERE deleted_at IS NULL
    ORDER BY is_primary DESC, created_at ASC
    LIMIT 1;

    IF v_company_id IS NULL THEN
        RAISE NOTICE '[files-bootstrap] No active company found; skipping.';
        RETURN;
    END IF;

    SELECT id INTO v_owner_id
    FROM org.users
    WHERE deleted_at IS NULL AND status = 'active'
    ORDER BY is_company_owner DESC, created_at ASC
    LIMIT 1;

    -- Sync reference projections under postgres/superuser context (bypasses FORCE RLS only when table owner or superuser)
    INSERT INTO files.ref_org_companies (company_id, id, synced_at)
    SELECT id, id, clock_timestamp()
    FROM org.companies
    WHERE deleted_at IS NULL
    ON CONFLICT (company_id, id) DO UPDATE SET synced_at = EXCLUDED.synced_at;

    INSERT INTO files.ref_org_users (company_id, id, is_active, synced_at)
    SELECT cm.company_id, u.id, (u.status = 'active' AND u.deleted_at IS NULL), clock_timestamp()
    FROM org.company_members cm
    JOIN org.users u ON u.id = cm.user_id
    WHERE cm.deleted_at IS NULL
    ON CONFLICT (company_id, id) DO UPDATE
        SET is_active = EXCLUDED.is_active, synced_at = EXCLUDED.synced_at;

    INSERT INTO files.ref_acc_roles (company_id, id, slug, synced_at)
    SELECT c.id, r.id, r.slug, clock_timestamp()
    FROM org.companies c
    JOIN access.roles r ON r.deleted_at IS NULL AND NOT r.is_archived
        AND (r.company_id IS NULL OR r.company_id = c.id)
    WHERE c.deleted_at IS NULL
    ON CONFLICT (company_id, id) DO UPDATE
        SET slug = EXCLUDED.slug, synced_at = EXCLUDED.synced_at;

    INSERT INTO files.ref_org_departments (company_id, id, path, synced_at)
    SELECT d.company_id, d.id, d.path, clock_timestamp()
    FROM org.departments d
    WHERE d.deleted_at IS NULL
    ON CONFLICT (company_id, id) DO UPDATE
        SET path = EXCLUDED.path, synced_at = EXCLUDED.synced_at;

    INSERT INTO files.org_members_ref (company_id, user_id, department_id, member_role, is_primary, is_active, synced_at)
    SELECT dm.company_id, dm.user_id, dm.department_id, dm.role, dm.is_primary, true, clock_timestamp()
    FROM org.department_members dm
    ON CONFLICT (company_id, user_id, department_id) DO UPDATE
        SET member_role = EXCLUDED.member_role, is_primary = EXCLUDED.is_primary,
            is_active = EXCLUDED.is_active, synced_at = EXCLUDED.synced_at;

    -- Ensure canonical company drive exists for the primary company
    SELECT id, root_node_id INTO v_drive_id, v_root_id
    FROM files.v_drives
    WHERE tenant_id = v_company_id
      AND owner_type = 'org_company'
      AND owner_id = v_company_id
      AND profile = 'company'
    LIMIT 1;

    IF v_drive_id IS NULL THEN
        v_drive_id := uuidv7();
        v_root_id := uuidv7();

        INSERT INTO files.v_drives (
            id, profile, tenant_id, owner_id, owner_type, name,
            root_node_id, disk, used_bytes, scan_admission_sequence,
            status, version, created_by, created_at, updated_at, acl_sync_epoch
        ) VALUES (
            v_drive_id, 'company', v_company_id, v_company_id, 'org_company', 'Общий диск',
            v_root_id, 'vaulter_s3', 0, 0,
            'active', 0, v_owner_id, v_now, v_now, 0
        );

        INSERT INTO files.v_nodes (
            id, tenant_id, drive_id, parent_id, profile, kind,
            name, name_key, size_bytes, created_by, created_at, updated_at
        ) VALUES (
            v_root_id, v_company_id, v_drive_id, NULL, 'company', 'folder',
            'Общий диск', 'общий диск', 0, v_owner_id, v_now, v_now
        );
    END IF;

    IF v_owner_id IS NOT NULL AND v_root_id IS NOT NULL THEN
        INSERT INTO files.v_node_grants (
            id, tenant_id, node_id, subject_id, subject_type,
            role_key, role_version, scope, granted_by, created_at, updated_at
        ) VALUES (
            uuidv7(), v_company_id, v_root_id, v_owner_id, 'org_user',
            'owner', 1, 'subtree', v_owner_id, v_now, v_now
        )
        ON CONFLICT (node_id, subject_type, subject_id, scope) DO NOTHING;
    END IF;

    -- Ensure scan policy states match ScanPolicyResolver::desired() for profile=company
    INSERT INTO files.v_scan_policy_states (
        id, drive_id, tenant_id, spec_key, scanner_key, scanner_version, policy_version,
        predicate_key, mode, config_fingerprint, rollout_key, boundary_sequence, activated_at, updated_at
    ) VALUES
    (
        uuidv7(), v_drive_id, v_company_id,
        '5600ec3ab05b25c3f39a528dafe05d1d625067d4f4afe18ef781105267ac04ef',
        'clamav', '1.5.5', 'flexcrm-av-v1', 'global', 'all_content',
        '1906e6ef045db281047dc7f1810dd1485280584798108626ad436e2759b623df',
        NULL, NULL, v_now, v_now
    ),
    (
        uuidv7(), v_drive_id, v_company_id,
        '5600ec3ab05b25c3f39a528dafe05d1d625067d4f4afe18ef781105267ac04ef',
        'clamav', '1.5.5', 'flexcrm-av-v1', 'profile:company', 'all_content',
        '325d1a3f9e657b24282f4a89afdbe501ddba1cf9e012f7b98b21d0046633d490',
        NULL, NULL, v_now, v_now
    )
    ON CONFLICT DO NOTHING;
END
$$;

COMMIT;
