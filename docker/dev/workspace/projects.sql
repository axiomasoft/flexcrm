-- Only the dev tenant gets this additional read policy. The application must
-- request company scope AND the database must confirm an active role grant.
BEGIN;
SET LOCAL ROLE crm_core_owner;
DROP POLICY IF EXISTS workspace_company_projects ON projects.projects;
CREATE POLICY workspace_company_projects ON projects.projects FOR SELECT TO crm_core_runtime
USING (
    (SELECT pg_catalog.current_setting('flexcrm.workspace_all_projects', true)) = 'on'
    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
    AND (SELECT EXISTS (
        SELECT 1
        FROM access.user_role_assignments a JOIN access.roles r ON r.id = a.role_id
        WHERE a.company_id = NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid
          AND a.principal_id = NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid
          AND a.role_id = NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid
          AND a.principal_type = 'user' AND a.revoked_at IS NULL
          AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
          AND (r.company_id IS NULL OR r.company_id = a.company_id)
          AND r.azguard_panel = 'crm' AND r.code <> 'external_collaborator'
          AND r.deleted_at IS NULL AND NOT r.is_archived
          AND NOT EXISTS (SELECT 1 FROM access.role_permissions p WHERE p.role_id = r.id
              AND p.permission_key = 'projects.project.view' AND p.effect = 'deny')
          AND (a.meta->'all_projects' = 'true'::jsonb OR EXISTS (
              SELECT 1 FROM access.role_permissions p WHERE p.role_id = r.id
                AND p.permission_key = 'projects.project.view' AND p.effect = 'allow'
                AND p.data_scope IN ('company', 'holding_subtree', 'holding_all')
                AND p.condition_json IS NULL AND p.stage_scope_json IS NULL
          ))
    ))
);
COMMIT;
