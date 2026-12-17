\set ON_ERROR_STOP on
BEGIN;
SET LOCAL search_path = pg_catalog, pg_temp;
DO $guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19
        OR to_regprocedure('org.resolve_visible_companies(uuid,uuid,text)') IS NULL THEN
        RAISE EXCEPTION 'Проверка ожидает чистый клон FlexCRM PostgreSQL 19 *_test';
    END IF;
END
$guard$;

SET LOCAL flexcrm.account_id='9a000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_mode='system';
UPDATE public.tenant_binding
SET resource_ref='account:9a000000-0000-7000-8000-000000000001',
    incarnation='9a000000-0000-7000-8000-000000000003', recovery_generation=repeat('a',32)
WHERE singleton;

-- Один account. A — корень, A1 — его дочерняя компания, Б — вне ветки A.
INSERT INTO org.companies (id,parent_company_id,label,kind,name,path,is_holding_root)
VALUES
    ('1a000000-0000-7000-8000-000000000001',NULL,'c_1a000000000070008000000000000001',
        'holding_root','Scope fixture A','c_1a000000000070008000000000000001',true),
    ('1a000000-0000-7000-8000-000000000002','1a000000-0000-7000-8000-000000000001',
        'c_1a000000000070008000000000000002','branch','Scope fixture A1',
        'c_1a000000000070008000000000000001.c_1a000000000070008000000000000002',false),
    ('1a000000-0000-7000-8000-000000000003',NULL,'c_1a000000000070008000000000000003',
        'legal_entity','Scope fixture B','c_1a000000000070008000000000000003',false);
INSERT INTO org.users (id,email,full_name)
VALUES ('2a000000-0000-7000-8000-000000000001','scope-owner@example.test','Scope fixture owner'),
    ('2a000000-0000-7000-8000-000000000002','scope-member@example.test','Scope fixture member'),
    ('2a000000-0000-7000-8000-000000000003','scope-sibling@example.test','Scope fixture B');
INSERT INTO org.company_members (company_id,user_id)
VALUES ('1a000000-0000-7000-8000-000000000001','2a000000-0000-7000-8000-000000000001'),
    ('1a000000-0000-7000-8000-000000000002','2a000000-0000-7000-8000-000000000002'),
    ('1a000000-0000-7000-8000-000000000003','2a000000-0000-7000-8000-000000000003');

INSERT INTO org.departments (id,company_id,parent_id,label,name,path)
VALUES ('3a000000-0000-7000-8000-000000000001','1a000000-0000-7000-8000-000000000001',NULL,
    'd_3a000000000070008000000000000001','Scope fixture department','d_3a000000000070008000000000000001'),
    ('3a000000-0000-7000-8000-000000000002','1a000000-0000-7000-8000-000000000001',
        '3a000000-0000-7000-8000-000000000001','d_3a000000000070008000000000000002','Scope fixture team',
        'd_3a000000000070008000000000000001.d_3a000000000070008000000000000002');
INSERT INTO org.department_members (company_id,department_id,user_id,role,is_primary)
VALUES ('1a000000-0000-7000-8000-000000000001','3a000000-0000-7000-8000-000000000001',
    '2a000000-0000-7000-8000-000000000001','head',true);
DO $department_fk$
BEGIN
    BEGIN
        INSERT INTO org.departments (company_id,parent_id,label,name,path)
        VALUES ('1a000000-0000-7000-8000-000000000002','3a000000-0000-7000-8000-000000000001',
            'd_3a000000000070008000000000000003','Invalid parent','d_3a000000000070008000000000000003');
        RAISE EXCEPTION 'Отдел получил родителя другой компании';
    EXCEPTION WHEN foreign_key_violation THEN NULL;
    END;
END
$department_fk$;

INSERT INTO access.roles (id,account_id,company_id,code,name,slug,scope_ceiling)
VALUES ('4a000000-0000-7000-8000-000000000001','9a000000-0000-7000-8000-000000000001',
    '1a000000-0000-7000-8000-000000000001','scope_fixture_admin','Scope fixture admin','scope_fixture_admin','holding_subtree'),
    ('4a000000-0000-7000-8000-000000000002','9a000000-0000-7000-8000-000000000001',
    '1a000000-0000-7000-8000-000000000002','scope_fixture_member','Scope fixture member','scope_fixture_member','company');
INSERT INTO access.role_permissions (role_id,account_id,company_id,permission_key,data_scope)
VALUES ('4a000000-0000-7000-8000-000000000001','9a000000-0000-7000-8000-000000000001',
    '1a000000-0000-7000-8000-000000000001','org.member.edit','holding_subtree');
INSERT INTO access.acc_role_assignments (account_id,user_id,role_id,scope_kind,scope_company_id)
VALUES ('9a000000-0000-7000-8000-000000000001','2a000000-0000-7000-8000-000000000001',
    '4a000000-0000-7000-8000-000000000001','company','1a000000-0000-7000-8000-000000000001'),
    ('9a000000-0000-7000-8000-000000000001','2a000000-0000-7000-8000-000000000002',
    '4a000000-0000-7000-8000-000000000002','company','1a000000-0000-7000-8000-000000000002');
INSERT INTO access.user_role_assignments (principal_type,principal_id,role_id,company_id,department_id)
VALUES ('user','2a000000-0000-7000-8000-000000000001','4a000000-0000-7000-8000-000000000001',
    '1a000000-0000-7000-8000-000000000001','3a000000-0000-7000-8000-000000000001');

INSERT INTO sales.pipelines (company_id,entity_type,code,name)
SELECT id,'both','scope_fixture','Scope fixture' FROM org.companies WHERE name LIKE 'Scope fixture %';
INSERT INTO sales.stages (company_id,pipeline_id,code,name,semantics,win_probability,default_forecast_category)
SELECT company_id,id,'scope_fixture','Scope fixture','open',0,'pipeline' FROM sales.pipelines WHERE code='scope_fixture';
INSERT INTO sales.requests (company_id,pipeline_id,stage_id,intake_channel,subject)
SELECT company_id,pipeline_id,id,'manual','Scope fixture' FROM sales.stages WHERE code='scope_fixture';
INSERT INTO projects.projects (company_id,code,title,kind,visibility,drive_id,chat_space_id,feed_group_id,owner_user_id)
SELECT company_id,'scope_fixture','Scope fixture','project','internal_company',uuidv7(),uuidv7(),uuidv7(),user_id
FROM org.company_members WHERE company_id::text LIKE '1a000000-%';
INSERT INTO projects.projects (company_id,code,title,kind,visibility,drive_id,chat_space_id,feed_group_id,owner_user_id)
VALUES ('1a000000-0000-7000-8000-000000000002','scope_fixture_private','Scope fixture private','project',
    'private',uuidv7(),uuidv7(),uuidv7(),'2a000000-0000-7000-8000-000000000002');
INSERT INTO smart_process.field_schemas (company_id,owner_kind,code,name)
SELECT id,'smart_process','scope_fixture','Scope fixture' FROM org.companies WHERE name LIKE 'Scope fixture %';
INSERT INTO smart_process.custom_entities (company_id,slug,name,field_schema_id)
SELECT company_id,'scope_fixture','Scope fixture',id FROM smart_process.field_schemas WHERE code='scope_fixture';

INSERT INTO files.v_drives (id,tenant_id,owner_id,owner_type,name,profile)
SELECT uuidv7(),id,id,'company','Scope fixture','company_drive' FROM org.companies WHERE name LIKE 'Scope fixture %';
INSERT INTO files.v_nodes (id,tenant_id,drive_id,kind,name,name_key)
SELECT uuidv7(),tenant_id,id,'folder','Scope fixture','scope fixture' FROM files.v_drives WHERE name='Scope fixture';

SET LOCAL SESSION AUTHORIZATION crm_core_runtime;
DO $crm$
DECLARE
    fixture_account_id uuid := '9a000000-0000-7000-8000-000000000001';
    wrong_account_id uuid := '9a000000-0000-7000-8000-000000000002';
    a uuid := '1a000000-0000-7000-8000-000000000001';
    child uuid := '1a000000-0000-7000-8000-000000000002';
    b uuid := '1a000000-0000-7000-8000-000000000003';
    admin uuid := '2a000000-0000-7000-8000-000000000001';
    member uuid := '2a000000-0000-7000-8000-000000000002';
    admin_role uuid := '4a000000-0000-7000-8000-000000000001';
    fixture record;
    visible uuid[];
BEGIN
    IF (SELECT count(*) FROM public.tenant_binding
        WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
        AND resource_ref='account:'||fixture_account_id::text AND incarnation='9a000000-0000-7000-8000-000000000003'
        AND recovery_generation=repeat('a',32)) <> 1
        OR EXISTS (SELECT FROM public.tenant_binding WHERE resource_ref='account:'||wrong_account_id::text) THEN
        RAISE EXCEPTION 'Проверка binding принимает неверный account или отклоняет правильный';
    END IF;
    FOR fixture IN SELECT * FROM (VALUES
        (admin,a,'scoped',ARRAY[a]),
        (admin,a,'holding_subtree',ARRAY[a,child]),
        (admin,a,'holding_all',ARRAY[a,child,b]),
        (member,child,'scoped',ARRAY[child]),
        (member,child,'holding_subtree',ARRAY[child]),
        (member,child,'holding_all',ARRAY[]::uuid[]),
        (member,a,'scoped',ARRAY[]::uuid[]),
        (member,b,'scoped',ARRAY[]::uuid[])
    ) AS cases(actor,root,mode,expected) LOOP
        PERFORM set_config('flexcrm.actor_id', fixture.actor::text, true);
        PERFORM set_config('flexcrm.company_id', fixture.root::text, true);
        PERFORM set_config('flexcrm.active_company_id', fixture.root::text, true);
        PERFORM set_config('flexcrm.company_mode', fixture.mode, true);
        visible := org.resolve_visible_companies(fixture.actor,fixture.root,fixture.mode);
        IF NOT (visible @> fixture.expected AND fixture.expected @> visible) THEN
            RAISE EXCEPTION 'Неверная видимость узлов org: actor %, mode %', fixture.actor, fixture.mode;
        END IF;
        IF cardinality(visible) = 0 THEN
            CONTINUE;
        END IF;
        PERFORM set_config('flexcrm.visible_company_ids', visible::text, true);
        IF (SELECT array_agg(id ORDER BY id) FROM org.companies WHERE name LIKE 'Scope fixture %') IS DISTINCT FROM fixture.expected
           OR (SELECT array_agg(company_id ORDER BY company_id) FROM sales.requests WHERE subject='Scope fixture') IS DISTINCT FROM fixture.expected
           OR (SELECT array_agg(company_id ORDER BY company_id) FROM projects.projects WHERE title='Scope fixture') IS DISTINCT FROM fixture.expected
           OR (SELECT array_agg(company_id ORDER BY company_id) FROM smart_process.custom_entities WHERE name='Scope fixture') IS DISTINCT FROM fixture.expected THEN
            RAISE EXCEPTION 'Неверная область CRM runtime: actor %, mode %', fixture.actor, fixture.mode;
        END IF;
        IF (EXISTS (SELECT FROM projects.projects WHERE title='Scope fixture private'))
            IS DISTINCT FROM (fixture.actor=member AND fixture.root=child) THEN
            RAISE EXCEPTION 'Частный проект должен быть скрыт от администратора родителя и доступен владельцу';
        END IF;
        IF fixture.actor = admin AND fixture.mode = 'holding_subtree' THEN
            UPDATE sales.requests SET subject='denied' WHERE company_id=child AND subject='Scope fixture';
            IF FOUND THEN RAISE EXCEPTION 'Холдинг изменил заявку дочерней компании через область родителя'; END IF;
            UPDATE projects.projects SET title='denied' WHERE company_id=child AND title='Scope fixture';
            IF FOUND THEN RAISE EXCEPTION 'Холдинг изменил проект дочерней компании через область родителя'; END IF;
            UPDATE smart_process.custom_entities SET name='denied' WHERE company_id=child AND name='Scope fixture';
            IF FOUND THEN RAISE EXCEPTION 'Холдинг изменил процесс дочерней компании через область родителя'; END IF;
        END IF;
    END LOOP;
    IF cardinality(org.resolve_visible_companies(admin,a,'holding_all')) <> 0 THEN
        RAISE EXCEPTION 'Функция допускает запрос от чужого actor';
    END IF;

    PERFORM set_config('flexcrm.actor_id', admin::text, true);
    PERFORM set_config('flexcrm.company_id', a::text, true);
    PERFORM set_config('flexcrm.company_mode', 'scoped', true);
    PERFORM set_config('flexcrm.visible_company_ids', ARRAY[a]::text, true);
    IF (SELECT count(*) FROM org.department_members m
        JOIN org.dept_closure c ON c.company_id=m.company_id AND c.ancestor_id=m.department_id
        WHERE m.user_id=admin AND m.role='head') <> 2
        OR NOT EXISTS (SELECT FROM access.acc_role_assignments x JOIN access.role_permissions p ON p.role_id=x.role_id
            WHERE x.user_id=admin AND x.is_active AND x.scope_company_id=a AND x.role_id=admin_role
              AND p.permission_key='org.member.edit' AND p.data_scope='holding_subtree')
        OR EXISTS (SELECT FROM access.acc_role_assignments x JOIN access.role_permissions p ON p.role_id=x.role_id
            WHERE x.user_id=member AND p.permission_key='org.member.edit') THEN
        RAISE EXCEPTION 'Неверно разрешаются ветка отдела и назначения администратора/участника';
    END IF;
    PERFORM set_config('flexcrm.account_id', wrong_account_id::text, true);
    IF EXISTS (SELECT FROM access.acc_role_assignments x WHERE x.user_id IN (admin,member)) THEN
        RAISE EXCEPTION 'Другой account видит назначения AzGuard';
    END IF;
END
$crm$;
RESET SESSION AUTHORIZATION;

SET LOCAL flexcrm.account_id='9a000000-0000-7000-8000-000000000001';
SET LOCAL SESSION AUTHORIZATION office_files_runtime;
DO $files$
DECLARE
    a uuid := '1a000000-0000-7000-8000-000000000001';
    child uuid := '1a000000-0000-7000-8000-000000000002';
    b uuid := '1a000000-0000-7000-8000-000000000003';
    fixture record;
BEGIN
    FOR fixture IN SELECT * FROM (VALUES
        (a,a,'holding_subtree',ARRAY[a,child],ARRAY[a]),
        (a,child,'holding_subtree',ARRAY[a,child],NULL::uuid[]),
        (child,child,'scoped',ARRAY[child],ARRAY[child]),
        (b,b,'scoped',ARRAY[b],ARRAY[b])
    ) AS sessions(company_id,vaulter_id,mode,visible,expected) LOOP
        PERFORM set_config('flexcrm.company_mode',fixture.mode,true);
        PERFORM set_config('flexcrm.visible_company_ids',fixture.visible::text,true);
        PERFORM set_config('flexcrm.active_company_id',fixture.company_id::text,true);
        PERFORM set_config('flexcrm.company_id',fixture.company_id::text,true);
        PERFORM set_config('vaulter.tenant_id',fixture.vaulter_id::text,true);
        IF (SELECT array_agg(tenant_id ORDER BY tenant_id) FROM files.v_drives WHERE name='Scope fixture') IS DISTINCT FROM fixture.expected
            OR (SELECT array_agg(tenant_id ORDER BY tenant_id) FROM files.v_nodes WHERE name='Scope fixture') IS DISTINCT FROM fixture.expected THEN
            RAISE EXCEPTION 'Vaulter допустил чтение вне активной компании или потерял верный tenant';
        END IF;
    END LOOP;
END
$files$;
RESET SESSION AUTHORIZATION;
ROLLBACK;
\echo Проверены account binding, рабочие области и дерево, назначения ролей и отделов, RLS заявок/проектов/процессов, компания Vaulter.
