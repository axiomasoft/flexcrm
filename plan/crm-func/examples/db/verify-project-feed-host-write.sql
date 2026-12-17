\set ON_ERROR_STOP on
BEGIN;
\ir project-feed-test-context.sql
-- Второй lock после уже завершившегося package commit.
SELECT feed.lock_project_group_write_v1('10000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000001','61000000-0000-7000-8000-000000000002',1);
INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,group_id,kind,author_id)
VALUES ('61000000-0000-7000-8000-000000000003','10000000-0000-7000-8000-000000000001','group.feed',
    '61000000-0000-7000-8000-000000000002','61000000-0000-7000-8000-000000000002','post',
    '20000000-0000-7000-8000-000000000001');
INSERT INTO feed.stream_entries (post_id,company_id,surface_kind,group_id,kind,requires_ack,author_id,title,published_at)
SELECT post_id,company_id,surface_kind,group_id,kind,requires_ack,author_id,'Project fixture',published_at
FROM feed.post_meta WHERE post_id='61000000-0000-7000-8000-000000000003';
INSERT INTO feed.backend_bindings (entity_kind,canonical_id,driver,company_id,external_id)
VALUES ('post','61000000-0000-7000-8000-000000000003','sockit','10000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000003');
INSERT INTO feed.post_subjects (company_id,post_id,subject_company_id,subject_type,subject_id,ordinal)
VALUES ('10000000-0000-7000-8000-000000000001','61000000-0000-7000-8000-000000000003',
    '10000000-0000-7000-8000-000000000001','task',uuidv7(),1);
COMMIT;
