\set ON_ERROR_STOP on
BEGIN;
\ir verify-standard-feed-context.sql
\if :holding
\set company_id ''
\else
\set company_id 10000000-0000-7000-8000-000000000001
\endif
SELECT operation_id,state FROM feed.enqueue_publication_intent_v1(NULLIF(:'company_id','')::uuid,
    'ordinary-feed-'||:'surface',:'command_key',decode(repeat('12',32),'hex'),decode(repeat('34',48),'hex'),
    'fixture-key',uuidv7(),:'surface',:'target',NULLIF(:'department_path','')::ext.ltree);
COMMIT;
