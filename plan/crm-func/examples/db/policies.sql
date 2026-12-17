-- Лабораторный пример компаний, личных данных и ограниченного DML.
-- Предметные проверки вызова задаются репозиториями и операциями согласно tables.md.
DO $policies$
DECLARE
    rel record;
    table_name text;
    base_scope text := $scope$
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
              NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    $scope$;
    read_scope text;
    write_scope text;
    roles text;
    read_roles text;
BEGIN
    FOR rel IN SELECT * FROM (VALUES
        ('tasks', 'task_origins', 'crm_core_runtime', NULL, true, false, false),
        ('tasks', 'result_attempts', 'crm_core_runtime', NULL, true, true, false),
        ('tasks', 'result_files', 'crm_core_runtime', NULL, true, false, false),
        ('calendar', 'personal_reminders', 'crm_core_runtime', 'owner_id', true, true, false),
        ('commerce', 'stock_documents', 'crm_core_runtime', NULL, true, true, false),
        ('commerce', 'stock_document_lines', 'crm_core_runtime', NULL, true, true, false),
        ('sales', 'segments', 'crm_core_runtime', NULL, true, false, false),
        ('sales', 'segment_members', 'crm_core_runtime', NULL, true, false, false),
        ('sales', 'consent_evidence', 'crm_core_runtime', NULL, true, false, false),
        ('sales', 'campaigns', 'crm_core_runtime', NULL, true, true, false),
        ('sales', 'campaign_runs', 'crm_core_worker', NULL, true, true, false),
        ('sales', 'campaign_recipients', 'crm_core_worker', NULL, true, true, false),
        ('sales', 'campaign_click_receipts', 'crm_core_worker', NULL, true, false, false),
        ('files', 'recent_nodes', 'office_files_runtime', 'actor_id', true, true, true),
        ('files', 'signing_evidence', 'office_files_worker', NULL, true, false, false),
        ('feed', 'post_subjects', 'feed_runtime', NULL, true, false, false),
        ('sites', 'sites', 'crm_core_runtime', NULL, true, true, false),
        ('sites', 'pages', 'crm_core_runtime', NULL, true, true, false),
        ('sites', 'page_versions', 'crm_core_runtime', NULL, true, false, false),
        ('sites', 'releases', 'crm_core_runtime', NULL, true, true, false),
        ('sites', 'release_pages', 'crm_core_runtime', NULL, true, false, false),
        ('sites', 'form_versions', 'crm_core_runtime', NULL, true, false, false),
        ('sites', 'submissions', 'crm_core_worker', NULL, true, true, false),
        ('sites', 'store_bindings', 'crm_core_runtime', NULL, true, false, false),
        ('workflows', 'signing_profiles', 'crm_core_worker', NULL, true, true, false),
        ('workflows', 'signing_envelopes', 'crm_core_worker', NULL, true, true, false),
        ('workflows', 'signing_parties', 'crm_core_worker', NULL, true, true, false),
        ('workflows', 'signing_attempts', 'crm_core_worker', NULL, true, true, false),
        ('workflows', 'personnel_batches', 'crm_core_worker', NULL, true, true, false),
        ('workflows', 'personnel_cases', 'crm_core_worker', NULL, true, true, false)
    ) AS p(schema_name, name, login_role, personal_field, insert_ok, update_ok, delete_ok)
    LOOP
        table_name := format('%I.%I', rel.schema_name, rel.name);
        roles := quote_ident(rel.login_role);
        read_roles := roles;
        IF rel.schema_name = 'commerce' OR rel.schema_name = 'sales' THEN
            read_roles := 'crm_core_runtime, crm_core_worker';
        END IF;
        read_scope := base_scope;
        IF rel.personal_field IS NOT NULL THEN
            read_scope := read_scope || format(' AND %I = (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.actor_id'', true), '''')::uuid)', rel.personal_field);
        END IF;
        IF rel.name = 'recent_nodes' THEN
            read_scope := read_scope || ' AND company_id = (SELECT NULLIF(pg_catalog.current_setting(''vaulter.tenant_id'', true), '''')::uuid)';
        END IF;
        IF rel.name = 'task_origins' OR rel.name = 'result_attempts' THEN
            read_scope := read_scope || format(' AND EXISTS (SELECT FROM tasks.tasks t WHERE t.company_id = %I.company_id AND t.id = %I.task_id AND t.deleted_at IS NULL)', rel.name, rel.name);
        ELSIF rel.name = 'result_files' THEN
            read_scope := read_scope || ' AND EXISTS (SELECT FROM tasks.result_attempts a WHERE a.company_id = result_files.company_id AND a.id = result_files.attempt_id)';
        ELSIF rel.schema_name = 'feed' THEN
            read_scope := $feed$
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND EXISTS (SELECT FROM feed.post_meta p
                    WHERE p.post_id = post_subjects.post_id AND p.company_id IS NOT DISTINCT FROM post_subjects.company_id)
                AND (company_id IS NOT NULL OR (SELECT feed.publication_context_valid_v1()))
                AND subject_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            $feed$;
        END IF;
        write_scope := read_scope;
        IF rel.schema_name = 'feed' THEN
            write_scope := write_scope || $feed_write$
                AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'
                        AND (SELECT feed.publication_context_valid_v1())))
            $feed_write$;
        ELSIF rel.name = 'stock_documents' THEN
            write_scope := write_scope || ' AND state = ''draft'' AND dispatch_state IS NULL AND receive_state IS NULL';
        ELSIF rel.name = 'stock_document_lines' THEN
            write_scope := write_scope || ' AND state = ''draft'' AND EXISTS (SELECT FROM commerce.stock_documents d
                WHERE d.company_id = stock_document_lines.company_id AND d.id = stock_document_lines.document_id AND d.state = ''draft'')';
        END IF;

        EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', table_name);
        EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY', table_name);
        EXECUTE format('REVOKE ALL ON %s FROM PUBLIC', table_name);
        EXECUTE format('GRANT SELECT ON %s TO %s', table_name, read_roles);
        EXECUTE format('CREATE POLICY local_select ON %s FOR SELECT TO %s USING (%s)', table_name, read_roles, read_scope);
        IF rel.insert_ok THEN
            EXECUTE format('GRANT INSERT ON %s TO %s', table_name, roles);
            EXECUTE format('CREATE POLICY local_insert ON %s FOR INSERT TO %s WITH CHECK (%s)', table_name, roles, write_scope);
        END IF;
        IF rel.update_ok THEN
            IF rel.name = 'result_attempts' THEN
                EXECUTE 'GRANT UPDATE (decision, reviewer_id, decided_at, reason, decision_operation_id, version, updated_at)
                    ON tasks.result_attempts TO crm_core_runtime';
            ELSE
                EXECUTE format('GRANT UPDATE ON %s TO %s', table_name, roles);
            END IF;
            EXECUTE format('CREATE POLICY local_update ON %s FOR UPDATE TO %s USING (%s) WITH CHECK (%s)', table_name, roles, write_scope, write_scope);
        END IF;
        IF rel.delete_ok THEN
            EXECUTE format('GRANT DELETE ON %s TO %s', table_name, roles);
            EXECUTE format('CREATE POLICY local_delete ON %s FOR DELETE TO %s USING (%s)', table_name, roles, write_scope);
        END IF;
        IF rel.schema_name = 'commerce' THEN
            EXECUTE format('GRANT UPDATE ON %s TO crm_core_worker', table_name);
            EXECUTE format('CREATE POLICY stock_worker_update ON %s FOR UPDATE TO crm_core_worker USING (%s) WITH CHECK (%s)',
                table_name, base_scope, base_scope);
        END IF;
    END LOOP;
END
$policies$;

-- HTTP закрепляет только начальное состояние и доступные команды. Worker подтверждает результаты.
DO $http$
DECLARE
    base_scope text := $scope$
        (SELECT NULLIF(current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
        AND company_id=(SELECT NULLIF(current_setting('flexcrm.company_id',true),'')::uuid)
        AND company_id=ANY((SELECT COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids',true),''),
            '{}')::uuid[])::uuid[])
    $scope$;
    actor_id text := $actor$(SELECT NULLIF(current_setting('flexcrm.actor_id',true),'')::uuid)$actor$;
    form_scope text;
    crm_scope text;
    rel text;
BEGIN
    crm_scope := base_scope || ' AND ' || actor_id || ' IS NOT NULL';
    FOREACH rel IN ARRAY ARRAY['signing_envelopes','signing_parties','signing_attempts','personnel_batches'] LOOP
        EXECUTE format('GRANT SELECT ON workflows.%I TO crm_core_runtime',rel);
        EXECUTE format('CREATE POLICY http_read ON workflows.%I FOR SELECT TO crm_core_runtime USING (%s)',rel,crm_scope);
    END LOOP;
    GRANT SELECT (company_id,id,legal_entity_ref,provider,provider_scope_key,profile_version,valid_from,retired_at,created_at)
        ON workflows.signing_profiles TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_read ON workflows.signing_profiles FOR SELECT TO crm_core_runtime USING (%s)',crm_scope);
    GRANT SELECT ON workflows.signing_register TO crm_core_runtime, crm_core_worker;

    GRANT INSERT (company_id,id,legal_entity_ref,provider,provider_scope_key,profile_version,config_ref,valid_from)
        ON workflows.signing_profiles TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON workflows.signing_profiles FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND retired_at IS NULL)',crm_scope);
    GRANT INSERT (company_id,id,instance_id,route_version,legal_entity_ref,subject_type,subject_id,node_id,revision_kind,
        revision_id,digest,supersedes_id,operation_id) ON workflows.signing_envelopes TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON workflows.signing_envelopes FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND state=''draft'' AND version=1 AND issued_at IS NULL)',crm_scope);
    GRANT UPDATE (registration_scope_id,registration_series,registration_year,registration_no,issued_at,version,updated_at)
        ON workflows.signing_envelopes TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_register ON workflows.signing_envelopes FOR UPDATE TO crm_core_runtime
        USING ((%s) AND issued_at IS NULL) WITH CHECK ((%s) AND issued_at IS NOT NULL)',crm_scope,crm_scope);

    GRANT INSERT (company_id,id,envelope_id,ordinal,identity_ref,authority_ref,required) ON workflows.signing_parties TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON workflows.signing_parties FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND state=''waiting'' AND version=1 AND EXISTS (SELECT FROM workflows.signing_envelopes e
            WHERE e.company_id=signing_parties.company_id AND e.id=signing_parties.envelope_id AND e.state=''draft''))',crm_scope);
    GRANT INSERT (company_id,id,party_id,profile_id,provider_scope_key,process_due_at,provider_expires_at,operation_id)
        ON workflows.signing_attempts TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON workflows.signing_attempts FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND state=''intent'' AND version=1 AND provider_operation_ref IS NULL
            AND sent_at IS NULL AND evidence_id IS NULL)',crm_scope);

    GRANT INSERT (company_id,id,author_id,org_ref,template_revision_id,initiated_by,snapshot_ref,audience_digest,due_at,operation_id)
        ON workflows.personnel_batches TO crm_core_runtime;
    GRANT UPDATE (stopped_at,version,updated_at) ON workflows.personnel_batches TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON workflows.personnel_batches FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND author_id=%s AND stopped_at IS NULL AND version=1)',crm_scope,actor_id);
    EXECUTE format('CREATE POLICY http_stop ON workflows.personnel_batches FOR UPDATE TO crm_core_runtime
        USING ((%s) AND stopped_at IS NULL) WITH CHECK ((%s) AND stopped_at IS NOT NULL)',crm_scope,crm_scope);

    GRANT SELECT ON workflows.personnel_cases TO crm_core_runtime;
    GRANT INSERT (company_id,id,employee_id,draft_ref) ON workflows.personnel_cases TO crm_core_runtime;
    GRANT UPDATE (draft_ref,state,version,updated_at) ON workflows.personnel_cases TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_read ON workflows.personnel_cases FOR SELECT TO crm_core_runtime
        USING ((%s) AND (employee_id=%s OR batch_id=(SELECT NULLIF(current_setting(''workflows.authorized_personnel_batch_id'',true),'''')::uuid)))',
        crm_scope,actor_id);
    EXECUTE format('CREATE POLICY http_insert ON workflows.personnel_cases FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND employee_id=%s AND state=''draft'' AND version=1)',crm_scope,actor_id);
    EXECUTE format('CREATE POLICY http_save_draft ON workflows.personnel_cases FOR UPDATE TO crm_core_runtime
        USING ((%s) AND employee_id=%s AND state=''draft'')
        WITH CHECK ((%s) AND employee_id=%s AND state IN (''draft'',''cancelled''))',crm_scope,actor_id,crm_scope,actor_id);

    GRANT SELECT (company_id,id,envelope_id,attempt_id,party_id,profile_id,source_node_id,source_revision_kind,
        source_revision_id,source_digest,artifact_node_id,artifact_revision_id,artifact_digest,received_at,verdict,receipt_id)
        ON files.signing_evidence TO office_files_runtime;
    EXECUTE format('CREATE POLICY http_evidence_read ON files.signing_evidence FOR SELECT TO office_files_runtime
        USING ((%s) AND company_id=(SELECT NULLIF(current_setting(''vaulter.tenant_id'',true),'''')::uuid))',crm_scope);

    GRANT INSERT (company_id,id,campaign_id,segment_id,segment_version,snapshot,snapshot_digest,destination_key_version,
        scheduled_at,operation_id) ON sales.campaign_runs TO crm_core_runtime;
    GRANT UPDATE (state,version,updated_at) ON sales.campaign_runs TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_insert ON sales.campaign_runs FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND state=''scheduled'' AND version=1)',crm_scope);
    EXECUTE format('CREATE POLICY http_command ON sales.campaign_runs FOR UPDATE TO crm_core_runtime
        USING ((%s) AND state IN (''scheduled'',''running'',''paused''))
        WITH CHECK ((%s) AND state IN (''scheduled'',''paused'',''cancelled''))',crm_scope,crm_scope);

    form_scope := base_scope || $form$
        AND site_id=(SELECT NULLIF(current_setting('sites.active_site_id',true),'')::uuid)
        AND operation_id=(SELECT NULLIF(current_setting('sites.submission_operation_id',true),'')::uuid)
    $form$;
    GRANT SELECT (company_id,id,site_id,release_id,form_version_id,operation_id,payload_digest,state,created_at,updated_at)
        ON sites.submissions TO crm_core_runtime;
    GRANT INSERT (company_id,id,site_id,release_id,release_page_id,page_id,revision_no,form_version_id,
        operation_id,payload_ref,payload_digest) ON sites.submissions TO crm_core_runtime;
    EXECUTE format('CREATE POLICY http_receipt ON sites.submissions FOR SELECT TO crm_core_runtime USING (%s)',form_scope);
    EXECUTE format('CREATE POLICY http_insert ON sites.submissions FOR INSERT TO crm_core_runtime
        WITH CHECK ((%s) AND state=''accepted'' AND payload_ref IS NOT NULL AND request_id IS NULL AND version=1)',form_scope);
END
$http$;

-- Entity ACL подтверждается владельцем до транзакции. Из контекста операции
-- передаётся только разрешённый канал. Старая policy обычного канала сохраняется.
SET LOCAL ROLE messenger_owner;
DO $entity$
DECLARE
    binding_scope text := $scope$
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
        AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid) IS NOT NULL
        AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
        AND entity_channel_id = (SELECT NULLIF(pg_catalog.current_setting('messenger.entity_attachment_channel', true), '')::uuid)
        AND EXISTS (SELECT FROM messenger.entity_channels e WHERE e.company_id = attachment_intents.company_id
            AND e.chatom_channel_id = attachment_intents.entity_channel_id AND e.status = 'active')
        AND EXISTS (SELECT FROM messenger.chatom_ent_messages m WHERE m.channel_id = attachment_intents.entity_channel_id
            AND m.id = attachment_intents.message_id AND m.deleted_at IS NULL)
    $scope$;
    self_actor text := 'actor_id = (SELECT NULLIF(pg_catalog.current_setting(''flexcrm.actor_id'', true), '''')::uuid)';
BEGIN
    EXECUTE format('CREATE POLICY entity_attachment_read ON messenger.attachment_intents FOR SELECT TO messenger_runtime
        USING ((%s) AND (state = ''clean'' OR %s))', binding_scope, self_actor);
    EXECUTE format('CREATE POLICY entity_attachment_insert ON messenger.attachment_intents FOR INSERT TO messenger_runtime
        WITH CHECK ((%s) AND %s)', binding_scope, self_actor);
    EXECUTE format('CREATE POLICY entity_attachment_update ON messenger.attachment_intents FOR UPDATE TO messenger_runtime
        USING ((%s) AND %s) WITH CHECK ((%s) AND %s)', binding_scope, self_actor, binding_scope, self_actor);
END
$entity$;
RESET ROLE;
