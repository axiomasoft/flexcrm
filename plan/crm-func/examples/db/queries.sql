\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL search_path = pg_catalog, pg_temp;
DO $guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19 THEN
        RAISE EXCEPTION 'Запросы ожидают PostgreSQL 19 и базу *_test';
    END IF;
END
$guard$;

-- Карточка задачи сначала подтверждается владельцем. Курсор задаётся двумя параметрами из последней строки.
PREPARE task_attempt_history(uuid, uuid, integer, uuid) AS
SELECT id, attempt_no, submitted_at, submitted_by, decision, decided_at
FROM tasks.result_attempts
WHERE company_id = $1 AND task_id = $2 AND (attempt_no, id) < ($3, $4)
ORDER BY attempt_no DESC, id DESC
LIMIT 30;

-- Репозиторий Files повторно получает разрешённые узлы и заполняет только безопасные поля.
PREPARE actor_recent(uuid, uuid, timestamptz, uuid) AS
SELECT id, node_id, opened_at FROM files.recent_nodes
WHERE company_id = $1 AND actor_id = $2 AND (opened_at, id) < ($3, $4)
ORDER BY opened_at DESC, id DESC
LIMIT 30;

-- Эффективный результат допуска, который проверяется под ключом адреса до выдачи намерения.
-- Для нескольких контактов одного направления блокировки берутся в едином порядке в операции владельца.
PREPARE exact_consent(uuid, uuid, uuid, text, text, integer, bytea) AS
SELECT EXISTS (
    SELECT FROM sales.marketing_consents current_consent
    LEFT JOIN sales.marketing_suppressions excluded ON excluded.company_id = current_consent.company_id
        AND excluded.recipient_id = current_consent.recipient_id AND excluded.list_id = current_consent.list_id
    CROSS JOIN LATERAL (
        SELECT action, effective_at FROM sales.consent_evidence
        WHERE company_id = $1 AND recipient_id = $2 AND list_id = $3 AND channel = $4 AND purpose = $5 AND destination_key_version = $6 AND destination_key = $7
        ORDER BY revision DESC LIMIT 1
    ) proof
    WHERE current_consent.company_id = $1 AND current_consent.recipient_id = $2 AND current_consent.list_id = $3
      AND current_consent.revoked_at IS NULL AND current_consent.granted_at <= transaction_timestamp()
      AND proof.action = 'grant' AND proof.effective_at <= transaction_timestamp() AND excluded.recipient_id IS NULL
) AS permitted;

-- Attribution использует подтверждённое обращение. Внешняя выдача фильтрует доступ к сделке и полям до суммирования.
PREPARE campaign_attribution(uuid, uuid, uuid[]) AS
SELECT recipient.run_id, deal.currency, count(DISTINCT deal.id) AS deals
FROM sales.deals deal
LEFT JOIN sales.leads lead ON lead.company_id = deal.company_id AND lead.id = deal.source_lead_id
JOIN sales.requests req ON req.company_id = deal.company_id AND req.id = COALESCE(deal.source_request_id, lead.source_request_id)
JOIN sales.campaign_click_receipts click ON click.company_id = req.company_id
    AND click.campaign_recipient_id = req.campaign_recipient_id AND click.id = req.campaign_click_receipt_id
JOIN sales.campaign_recipients recipient ON recipient.company_id = click.company_id AND recipient.id = click.campaign_recipient_id
WHERE deal.company_id = $1 AND recipient.run_id = $2 AND deal.archived_at IS NULL AND deal.id = ANY ($3)
GROUP BY recipient.run_id, deal.currency;

PREPARE campaign_click_counts(uuid, uuid, uuid[]) AS
SELECT count(*) AS confirmed_clicks, count(DISTINCT click.campaign_recipient_id) AS unique_confirmed_recipients
FROM sales.campaign_click_receipts click
JOIN sales.campaign_recipients recipient ON recipient.company_id = click.company_id AND recipient.id = click.campaign_recipient_id
WHERE click.company_id = $1 AND recipient.run_id = $2 AND recipient.id = ANY ($3);

-- Проверенная доменная привязка уже разрешила company/site. Читатель не проецирует форму соседнего выпуска.
PREPARE released_route(uuid, uuid, text) AS
SELECT site.active_release_id, release.manifest_digest, page.id AS release_page_id,
    version.id AS page_version_id, version.schema_version, version.blocks
FROM sites.sites site
JOIN sites.releases release ON release.company_id = site.company_id AND release.site_id = site.id
    AND release.id = site.active_release_id AND release.published_at IS NOT NULL
JOIN sites.release_pages page ON page.company_id = site.company_id AND page.site_id = site.id
    AND page.release_id = release.id AND page.path = $3
JOIN sites.page_versions version ON version.company_id = page.company_id AND version.site_id = page.site_id
    AND version.page_id = page.page_id AND version.revision_no = page.revision_no
WHERE site.company_id = $1 AND site.id = $2 AND site.state = 'active' AND site.domain_claim_id IS NOT NULL;

-- Номер выпуска читается под уже установленным неблокирующим транзакционным замком на серию.
PREPARE last_registration(uuid, uuid, text, smallint) AS
SELECT registration_no FROM workflows.signing_envelopes
WHERE company_id = $1 AND registration_scope_id = $2 AND registration_series = $3 AND registration_year = $4
    AND registration_no IS NOT NULL
ORDER BY registration_no DESC LIMIT 1;

-- Чтение локальной привязки Feed. Писатель блокирует эту строку через lock_project_group_write_v1
-- в транзакции SocKit и повторно при фиксации host post.
PREPARE feed_project_scope(uuid,uuid) AS
SELECT project_id,group_id,acl_epoch,write_state
FROM feed.project_group_scopes WHERE company_id=$1 AND group_id=$2;

SET LOCAL flexcrm.account_id = '90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.visible_company_ids = '{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.actor_id = '20000000-0000-7000-8000-000000000001';
SET LOCAL vaulter.tenant_id = '10000000-0000-7000-8000-000000000001';
SET LOCAL ROLE office_files_runtime;
EXPLAIN (COSTS OFF) EXECUTE actor_recent('10000000-0000-7000-8000-000000000001','20000000-0000-7000-8000-000000000001',
    'infinity','ffffffff-ffff-ffff-ffff-ffffffffffff');
RESET ROLE;
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL ROLE feed_worker;
EXPLAIN (COSTS OFF) EXECUTE feed_project_scope('10000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000002');
RESET ROLE;
ROLLBACK;
