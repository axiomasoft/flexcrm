\set ON_ERROR_STOP on
BEGIN READ ONLY;
\ir verify-standard-feed-context.sql
SELECT set_config('feed.audit_post',:'command_key',true) AS audit_post,
    set_config('feed.audit_package_post',:'package_post',true) AS audit_package_post,
    set_config('feed.audit_surface',:'surface',true) AS audit_surface \gset
DO $read$
DECLARE
    host_post uuid := current_setting('feed.audit_post')::uuid;
    package_post uuid := current_setting('feed.audit_package_post')::uuid;
    expected_surface text := current_setting('feed.audit_surface');
BEGIN
    IF SESSION_USER<>'feed_runtime' OR NOT EXISTS (SELECT FROM feed.stream_entries s
        WHERE s.post_id=host_post AND s.surface_kind=expected_surface) THEN
        RAISE EXCEPTION 'Авторизованный runtime не читает host проекцию';
    END IF;
    IF (EXISTS (SELECT FROM feed.sck_post_revisions r WHERE r.post_id=package_post AND r.revision=1
        AND r.publication_state='published' AND r.visibility='visible'))
        IS DISTINCT FROM (expected_surface<>'dept.feed') THEN
        RAISE EXCEPTION 'Граница package revision у runtime отличается от прежнего scope';
    END IF;
END
$read$;
COMMIT;
\echo Проверены runtime host projection и доступ к package revision поверхности :surface
