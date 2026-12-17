\set ON_ERROR_STOP on
BEGIN;
SET LOCAL flexcrm.company_mode='system';
INSERT INTO org.companies (id,label,path,kind,name)
VALUES ('10000000-0000-7000-8000-000000000001','c_10000000000070008000000000000001','c_10000000000070008000000000000001','legal_entity','Feed audience fixture');
INSERT INTO org.users (id,email,full_name)
VALUES ('20000000-0000-7000-8000-000000000001','feed-actor@example.test','Feed actor'),
    ('20000000-0000-7000-8000-000000000002','feed-colleague@example.test','Feed colleague');
INSERT INTO org.company_members (company_id,user_id)
VALUES ('10000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001'),
    ('10000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000002');
INSERT INTO org.departments (id,company_id,label,path,name)
VALUES ('62000000-0000-7000-8000-000000000007','10000000-0000-7000-8000-000000000001',
    'd_62000000000070008000000000000007','d_62000000000070008000000000000007','Feed department fixture');
INSERT INTO org.department_members (company_id,department_id,user_id)
VALUES ('10000000-0000-7000-8000-000000000001','62000000-0000-7000-8000-000000000007',
    '20000000-0000-7000-8000-000000000001');
INSERT INTO feed.sck_groups(id,installation,panel,host_type,host_key,surface_kind,surface_digest,surface_incarnation,
    name,visibility,join_policy,revision,membership_generation,created_at,updated_at)
VALUES ('62000000-0000-7000-8000-000000000008','90000000-0000-7000-8000-000000000001','flexcrm.social','group',
    '10000000-0000-7000-8000-000000000001:62000000-0000-7000-8000-000000000008',
    'flexcrm.group-feed',repeat('5',64),1,'Ordinary group','private','invite',1,1,clock_timestamp(),clock_timestamp());
INSERT INTO feed.sck_group_members(id,group_id,actor_ref,actor_digest,state,role,revision,created_at,updated_at)
VALUES (uuidv7(),'62000000-0000-7000-8000-000000000008','user:20000000-0000-7000-8000-000000000001',
    repeat('6',64),'active','owner',1,clock_timestamp(),clock_timestamp());
COMMIT;
