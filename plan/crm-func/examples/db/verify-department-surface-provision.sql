\set ON_ERROR_STOP on
\set namespace 90000000-0000-7000-8000-000000000001/flexcrm.social/feed.surfaces/sockit.surfaces.create
\set lifecycle_key fixture-ensure-dept-surface
\set lifecycle_digest sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
\set surface_instance 64000000-0000-7000-8000-000000000001

BEGIN;
\ir verify-standard-feed-context.sql
DO $no_permission$
BEGIN
    BEGIN
        INSERT INTO feed.sck_surface_instances (id,installation,panel,kind,host_type,host_key,incarnation,lifecycle,revision,
            source_generation,privacy_generation,created_at,updated_at)
        VALUES (uuidv7(),'90000000-0000-7000-8000-000000000001','flexcrm.social','flexcrm.department-feed','department',
            '62000000-0000-7000-8000-000000000007',1,'live',1,1,1,clock_timestamp(),clock_timestamp());
        RAISE EXCEPTION 'Писатель публикации получил lifecycle без отдельного допуска';
    EXCEPTION WHEN insufficient_privilege THEN NULL;
    END;
END
$no_permission$;
ROLLBACK;

BEGIN;
\ir verify-standard-feed-context.sql
SET LOCAL feed.department_provision_id=:'target';
SET LOCAL feed.department_provision_path=:'department_path';
SET LOCAL feed.department_provision_key=:'lifecycle_key';
SET LOCAL feed.department_provision_digest=:'lifecycle_digest';
DO $absent$
BEGIN
    IF EXISTS (SELECT FROM feed.sck_surface_instances WHERE host_type='department'
        AND host_key=current_setting('feed.department_provision_id')) THEN
        RAISE EXCEPTION 'Новая поверхность отдела уже существует';
    END IF;
END
$absent$;
COMMIT;

-- Отдельная owner-транзакция, SQL-предпосылки SurfaceInstances::create().
BEGIN;
\ir verify-standard-feed-context.sql
SET LOCAL feed.department_provision_id=:'target';
SET LOCAL feed.department_provision_path=:'department_path';
SET LOCAL feed.department_provision_key=:'lifecycle_key';
SET LOCAL feed.department_provision_digest=:'lifecycle_digest';
DO $scope_check$
BEGIN
    IF EXISTS (SELECT FROM feed.sck_tombstones WHERE installation=current_setting('flexcrm.account_id')
        AND panel='flexcrm.social' AND kind='flexcrm.department-feed' AND host_type='department'
        AND host_key=current_setting('feed.department_provision_id')) THEN
        RAISE EXCEPTION 'У нового отдела неожиданно найден tombstone';
    END IF;
    IF feed.matches_department_provision_scope_v1(current_setting('flexcrm.account_id'),'flexcrm.social','department',
        uuidv7()::text,'flexcrm.department-feed') THEN
        RAISE EXCEPTION 'Scope supervisor раскрыл другой отдел';
    END IF;
END
$scope_check$;
INSERT INTO feed.sck_receipts(id,namespace,command_key,digest,actor_ref,actor_kind,on_behalf_of,guard_context)
VALUES(uuidv7(),:'namespace',:'lifecycle_key',:'lifecycle_digest','service:feed-surface-provisioner','service',
    'user:20000000-0000-7000-8000-000000000001',
    jsonb_build_object('surface',jsonb_build_object('host','department:'||:'target'))::text)
ON CONFLICT(namespace,command_key) DO NOTHING RETURNING id AS receipt_id \gset
INSERT INTO feed.sck_surface_instances (id,installation,panel,kind,host_type,host_key,incarnation,lifecycle,revision,
    source_generation,privacy_generation,created_at,updated_at)
VALUES (:'surface_instance','90000000-0000-7000-8000-000000000001','flexcrm.social','flexcrm.department-feed','department',
    :'target',1,'live',1,1,1,clock_timestamp(),clock_timestamp())
ON CONFLICT(installation,panel,kind,host_type,host_key) DO NOTHING;
SELECT id AS locked_surface FROM feed.sck_surface_instances WHERE host_type='department' AND host_key=:'target'
    AND lifecycle='live' AND incarnation=1 AND revision=1 FOR UPDATE NOWAIT \gset
INSERT INTO feed.sck_outbox (id,event_id,installation,panel,kind,host_type,host_key,incarnation,source_generation,digest,envelope,deliveries)
VALUES (uuidv7(),uuidv7(),'90000000-0000-7000-8000-000000000001','flexcrm.social','flexcrm.department-feed',
    'department',:'target',1,'1','sha256:'||repeat('5',64),'{}','{}');
UPDATE feed.sck_receipts SET outcome='confirmed',resource=jsonb_build_object('panel','flexcrm.social','kind','surface_instance','id',:'locked_surface'),
    revision=1 WHERE id=:'receipt_id' RETURNING id AS lifecycle_receipt \gset
COMMIT;

BEGIN;
\ir verify-standard-feed-context.sql
SET LOCAL feed.department_provision_id=:'target';
SET LOCAL feed.department_provision_path=:'department_path';
SET LOCAL feed.department_provision_key=:'lifecycle_key';
SET LOCAL feed.department_provision_digest=:'lifecycle_digest';
SELECT id AS replay_receipt FROM feed.sck_receipts WHERE namespace=:'namespace' AND command_key=:'lifecycle_key'
    AND outcome='confirmed' AND resource->>'id'=:'surface_instance' FOR UPDATE \gset
DO $terminal$
BEGIN
    BEGIN
        UPDATE feed.sck_surface_instances SET lifecycle='archived' WHERE host_key=current_setting('feed.department_provision_id');
        RAISE EXCEPTION 'Одноразовый supervisor получил UPDATE lifecycle';
    EXCEPTION WHEN insufficient_privilege THEN
        IF SQLERRM NOT LIKE '%row-level security%' THEN RAISE; END IF;
    END;
    BEGIN
        UPDATE feed.sck_receipts SET outcome='rejected',resource=NULL,revision=NULL,problem='fixture_wrong'
        WHERE command_key=current_setting('feed.department_provision_key');
        RAISE EXCEPTION 'Переписана подтверждённая lifecycle-квитанция';
    EXCEPTION WHEN insufficient_privilege THEN
        IF SQLERRM <> 'publication_receipt_terminal' THEN RAISE; END IF;
    END;
END
$terminal$;
COMMIT;
\echo Подтверждены отдельный supervisor scope, SQL первичного lifecycle и replay квитанции.
