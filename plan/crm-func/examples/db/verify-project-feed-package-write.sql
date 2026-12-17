-- Уже открытая транзакция feed_worker либо feed_runtime. Эквивалент точки recheck до persist.
SELECT feed.lock_project_group_write_v1('10000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000001','61000000-0000-7000-8000-000000000002',1);
INSERT INTO feed.sck_posts (id,installation,panel,host_type,host_key,surface_kind,surface_digest,surface_incarnation,
    author_ref,audience,media_refs,body,revision,privacy_revision,consent_generation,safety_generation,
    content_state,publication_state,visibility,created_at,updated_at)
SELECT id,'90000000-0000-7000-8000-000000000001','fixture','group',
    '10000000-0000-7000-8000-000000000001:61000000-0000-7000-8000-000000000002','flexcrm.group-feed',
    repeat('a',64),1,'user:20000000-0000-7000-8000-000000000001','{}','[]','Fixture',1,1,1,1,
    'retained','published','visible',clock_timestamp(),clock_timestamp()
FROM (VALUES ('61000000-0000-7000-8000-000000000003'::uuid),('61000000-0000-7000-8000-000000000004'::uuid)) v(id);
