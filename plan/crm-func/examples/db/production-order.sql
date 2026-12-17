-- Вариант порядка для непустой sales.requests. Каталожная проверка не выполняет этот файл.
-- Первую секцию регистрируют в expand, индекс в отдельной нетранзакционной миграции,
-- последнюю секцию в validate. Composer migrations поставщиков сюда не подключаются.
\set ON_ERROR_STOP on
DO $guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19 THEN
        RAISE EXCEPTION 'Пример ожидает PostgreSQL 19 и базу *_test';
    END IF;
END
$guard$;
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '30s';
ALTER TABLE sales.requests
    ADD COLUMN campaign_recipient_id uuid,
    ADD COLUMN campaign_click_receipt_id uuid,
    ADD COLUMN campaign_attributed_at timestamptz,
    ADD CONSTRAINT requests_campaign_pair
        CHECK (num_nonnulls(campaign_recipient_id, campaign_click_receipt_id, campaign_attributed_at) IN (0, 3)) NOT VALID,
    ADD CONSTRAINT requests_campaign_recipient_fk
        FOREIGN KEY (company_id, campaign_recipient_id, campaign_click_receipt_id)
        REFERENCES sales.campaign_click_receipts(company_id, campaign_recipient_id, id) NOT VALID;
COMMIT;

CREATE INDEX CONCURRENTLY requests_campaign_recipient_idx
    ON sales.requests (company_id, campaign_recipient_id, id)
    WHERE campaign_recipient_id IS NOT NULL;

-- Между expand и validate под контролем Sales выполняется идемпотентный backfill.
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '300s';
ALTER TABLE sales.requests VALIDATE CONSTRAINT requests_campaign_pair;
ALTER TABLE sales.requests VALIDATE CONSTRAINT requests_campaign_recipient_fk;
COMMIT;

-- F2.2. Новый код Messenger допускается после READY индекса и validate.
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '30s';
\ir project-channel-expand.sql
COMMIT;
SET ROLE messenger_owner;
CREATE UNIQUE INDEX CONCURRENTLY channel_scopes_company_project_uidx
    ON messenger.channel_scopes (company_id, project_id) WHERE project_id IS NOT NULL;
RESET ROLE;
BEGIN;
SET LOCAL ROLE messenger_owner;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '300s';
ALTER TABLE messenger.channel_scopes VALIDATE CONSTRAINT channel_scopes_project_private;
COMMIT;
