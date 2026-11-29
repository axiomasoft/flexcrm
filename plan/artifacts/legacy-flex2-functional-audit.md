# Функциональный и структурный аудит легаси-плана `FLEX-2`

> **Источник аудита:** `/home/vostrikov/.local/share/swissknifeman/workspaces/axioma/projects/flexcrm/plans/FLEX-2/` (строго артефакты планирования: `brief.json`, `plan.json`, `decisions/D1–D51`, `phases/P0–P20`, `knowledge/*`, `artifacts/*`, `workflows/*`, `bundles/*`; исходный код старого FlexCRM не инспектировался).  
> **Охваченный период `FLEX-2`:** `2026-07-11` (консолидация и дизайн-волна `P0–P8`) → `2026-09-10..14` (переход к реализации `P9–P17`, DB-гейт `0.2.2`, backend-only `D49`, интеграция компаний/контактов/M2M) → `2026-10-08` (ребейз `D51` на CoreX `main` `586012eb` из 22 пакетов, исполняемая очередь `P18→P19→P20`).  
> **Назначение документа:** Безошибочный, без потерь (lossless) перенос доменных моделей, 50 safety-инвариантов, решений `D1–D51`, постмортемов и проверенных практик планирования `FLEX-2` в новый Markdown-план FlexCRM при жёстком отсечении устаревшего JSON-формата, фронтенда и DIY-движков.

---

## 1. Контекст и преемственность (`FLEX-2` → Новый FlexCRM)

За три месяца эволюции план `FLEX-2` накопил **21 фазу (`P0–P20`, 112 задач)**, **51 архитектурное решение (`D1–D51`)**, **~182 выбранные таблицы БД (`0.2.2`) + vendor-таблицы** across **26 функциональных доменов**, **50 release-blocker safety-инвариантов**, **23 тарифные квоты** и каталог **~90+ MCP-инструментов**. Код легаси-версии в новом FlexCRM не используется, но доменная проработка `FLEX-2` прошла кросс-модульную сверку по 5 срезам (DB → Flows → Contracts/Events/MCP → Permissions → NFR) и адверсариальный аудит.

### Что берём из `FLEX-2` и что осознанно отбрасываем

```mermaid
flowchart LR
    FLEX2["Наследие FLEX-2 (P0-P20, D1-D51)"]
    KEEP["Carry Forward (Домен + Инварианты + Процесс)"]
    MOD["Modernize (Пакеты Axioma + Ядро Edufy)"]
    DROP["Drop / Defer (Вне Backend MVP)"]

    FLEX2 --> KEEP
    FLEX2 --> MOD
    FLEX2 --> DROP

    KEEP --> K1["2-уровневый тенантинг + Shared Account DB"]
    KEEP --> K2["CRM, Tasks, Calendar, Attendance, Studio, Marketing"]
    KEEP --> K3["50 Safety-инвариантов + H1-H4 + MCP-контракты"]
    KEEP --> K4["Aspect-Slice + Routing + Verifier + Phase Audit"]

    MOD --> M1["Tenant + CoreX + Azguard + AgentHub + SocKit"]
    MOD --> M2["Chatom + Vaulter + Commerz + Billium + Tariffler"]
    MOD --> M3["Закалённый bootstrap/CI/Auth/PG из Edufy"]

    DROP --> D1["JSON-план, bundles/*.json, 1.94 MB context packs"]
    DROP --> D2["Весь UI/Frontend (Inertia, Filament, Nuxt, Naive UI)"]
    DROP --> D3["DIY-движки, Fleet SaaS ops, FLEXID, Wave 3"]
```

- **Извлекаем (Zero Domain Loss):** 2-уровневую топологию тенантинга, кросс-БД нормативы идентичности `Н1–Н4`, модели Core CRM / Tasks / Calendar / Attendance (ТК РФ / Т-13) / Smart Processes / Consent-first Marketing, дизайн AI-native безопасности и MCP-поверхности, все 50 safety-инвариантов, операционные постмортемы (`P11.2`) и дисциплину верификации.
- **Заменяем пакетами (ускорение на 60–70% платформенного кода):** самописные движки `FLEX-2` (`stancl/tenancy` v4 обёртка, `corex/ai`, `flex/social`, `corex/billing`, кастомные квоты, `com_*`, `P9–P13` бутстрап) заменяются существующей экосистемой пакетов Axioma (`CoreX`, `Azguard`, `Tenant`, `Chatom`, `Vaulter*`, `AgentHub`, `Commerz`, `Billium`, `SocKit`, `Tariffler`) и закалённым ядром Edufy.
- **Отбрасываем:** монолитный JSON-план, 350 КБ single-file схему, подписанные `bundles/*.json`, 40+ заглушек `findings-P9.x-downstream-*`, все UI-задачи (`D49`), многокластерный cloud control-plane и отложенные продукты Wave 3.

---

## 2. Полный функциональный инвентарь доменов `FLEX-2`

### 2.1 Продуктовая топология, 2-уровневый тенантинг и профили развёртывания

- **2-уровневый Multi-Tenancy (`D1 master`, `D39`, `B-11`, `B-33`, `B-34`):**
  - **Уровень 1 (Account / Organization):** физическая изоляция **DB-per-account** (PostgreSQL) + фиксированный субдомен на CRM (`<slug>.domain`). Жёсткая граница изоляции данных между аккаунтами.
  - **Уровень 2 (Workspaces):** внутренняя логическая иерархия (`wsp_workspaces` на базе PostgreSQL `ltree`) внутри БД аккаунта. `workspace_id = NULL` означает account-wide область видимости.
- **Solution Applications (`D37`, `D39`):** отраслевые решения (`solutions/construction`, `solutions/property-management` и будущие вертикали) запускаются как независимые Laravel composition roots / Docker-рантаймы с отдельными `APP_KEY`, `vendor`, кешем, сессиями и immutable-образами, **подключённые к той же общей БД аккаунта**, что и базовый FlexCRM. Репликация операционных данных между приложениями отсутствует; отраслевые таблицы добавляются аддитивными миграциями в ту же БД аккаунта.
- **Профили развёртывания (`schema-DATABASE_SCHEMA.json` §8):**
  1. `boxed_baseline` — одна БД аккаунта (tenant foundation, modules, единый `users`/workspace/auth, Laravel/Fortify/Sanctum/AzGuard, базовые Tasks).
  2. `boxed_full_crm` — `boxed_baseline` + CRM, social, calendar, marketing, attendance, workflow, attributes/smart processes, import/export, AI, intl, db-ops, vendor-панели (Vaulter/Chatom).
  3. `cloud_control_plane` — отдельная Root DB (`root_*`, root ops, независимая root-копия `geo_*`/`fx_*`) + tenant-БД, создаваемые из golden template.
- **Запрет публичной саморегистрации внутри CRM (`D40`):** CRM никогда не создаёт аккаунты и членства самостоятельно. Внешний control plane / провижинер создаёт БД аккаунта, первичного владельца и последующих пользователей после оплаты. В boxed/dev используется локальный Fortify `password_hash` с одноразовой установкой пароля (без копирования паролей/хешей между сервисами); в cloud — проекция центрального IdP (`users.id = root_identities.id` логически, без локального fallback пароля/reset/2FA).

### 2.2 Полный каталог 26 функциональных доменов (~182 выбранные таблицы + vendor-таблицы)

| # | Функциональный домен | Блюпринты / Источник | Плоскость | Физические таблицы (Target `0.2.2`) | Ключевые возможности и доменные нюансы |
|---|---|---|---|---|---|
| 1 | **Control Plane / Fleet / Provisioning** | B-11, B-33, B-34 | Root DB | `root_clusters`, `root_templates`, `root_identities`, `root_identity_accounts`, `root_accounts`, `root_domains`, `root_account_products`, `root_oauth_clients`, `root_idp_sessions`, `root_oauth_refresh_tokens`, `root_impersonation_grants`, `root_plans`, `root_subscriptions`, `root_feature_flags`, `root_usage_snapshots`, `root_migration_batches`, `root_account_schema_state`, `root_account_events`, `root_account_exports`, `root_wfl_wakeups` (20) | Сага авто-провижининга из golden template, шардирование PG-ячеек, кросс-БД идентичность строго по UUID (`identity_id`, никогда по phone/email), мульти-CRM членство и переключатель CRM, центральный OIDC SSO + глобальный logout + impersonation grants, биллинг/тарифы/лимиты/usage, fleet rolling migrations, экспорт при offboarding, центральный кеш wakeup. |
| 2 | **Tenant System Foundation** | B-10, B-31 | Tenant DB | `sys_settings`, `sys_audit_log`, `sys_feature_flags`, `sys_feature_overrides`, `sys_departments` (`ltree`), `sys_department_user`, `sys_saved_views` (7) | Каскадные настройки (`user→workspace→account→manifest`, `is_sensitive` шифруются), append-only журнал аудита (`UUID PK + seq IDENTITY` для polling без допущений о порядке коммита), feature flags + scope-переопределения, оргструктура (`ltree`), Notion-style сохранённые представления по сущностям (`owner_id NULL` = общие). |
| 3 | **Module Lifecycle Registry** | B-10, C-05 | Tenant DB | `mod_modules`, `mod_records`, `mod_lifecycle_log` (3) | Состояние активации модулей, реестр владения записями (обеспечивает безопасный purge), лог жизненного цикла; пайплайн install/uninstall включая публикацию/очистку ассетов (`D32`). |
| 4 | **Tenancy, Workspaces & Unified Identity** | B-11, B-33, B-34, D38, D40 | Tenant DB | `users`, `wsp_workspaces` (`ltree`), `wsp_workspace_members`, `wsp_invitations` (4) | Единая UUIDv7-таблица `users`, объединяющая проекцию CoreX + Fortify (`password_hash` nullable, `email` case-insensitive partial unique, `phone(50)` **не-уникальный**, `locale`, `department_id`, `telegram_username`, `avatar_url`, `settings` jsonb, `is_active`, `synced_at`, колонки Fortify 2FA = `NULL` в cloud). Членство в workspace — только флаг допуска (роли живут отдельно). |
| 5 | **Access Control / RBAC Overlay** | B-11, S4 | Tenant DB | `aut_roles`, `aut_role_matrix`, `aut_role_assignments` (3) + AzGuard vendor (`roles`, `permissions`, `az_guard_role_permissions`, `az_direct_grants`, `model_has_roles`, `model_has_scopes`) | UI-матрица ролей (`role × entity × action × scope`), компилируемая в AzGuard. Универсальная модель принципалов (`user`, `api_key`, `agent`). Компиляция по принципу max-scope-wins + аддитивные глобальные скоупы (`workspace`, `member_of_group`). |
| 6 | **Core CRM — Reference & Pipelines** | B-13, P19 | Tenant DB | `crm_sources`, `crm_lost_reasons`, `crm_pipelines`, `crm_stages` (4) | Мульти-воронки (`entity_type`: `lead\|deal\|both`), семантика стадий (`open\|won\|lost`), вероятность выигрыша `0..100`, i18n `name` jsonb, область `workspace_id NULL` (весь аккаунт) либо конкретный workspace. |
| 7 | **Core CRM — Companies & Contacts (M2M)** | B-13, P15–P17 | Tenant DB | `crm_companies`, `crm_contacts`, `crm_contact_company` (3) | РФ-реквизиты (`inn(12)`, `kpp(9)`, `ogrn(15)` — **явно не-уникальные INN/KPP**), `legal_name`, `domain`, мультиканальные телефоны/email, типизированные M2M-связи контакт↔компания, workspace-scoped выборки и опции. |
| 8 | **Core CRM — Leads & Deals** | B-13, B-24, P19 | Tenant DB | `crm_leads`, `crm_deals`, `crm_deal_items`, `crm_deal_contacts`, `crm_stage_history` (5) | **Режим лидов ВЫКЛ по умолчанию** (`crm.lead_mode`; в простом режиме напрямую создаются deal+contact, но таблица существует всегда). Статусы лида (`open\|converted\|junk`); статусы сделки (`open\|won\|lost`) + `forecast_category` (`pipeline\|best_case\|commit\|omitted`). Позиции сделки со снапшотом `product_name`/`unit_price`/логическим `product_ref` + один тип скидки. Неизменяемая история переходов стадий. |
| 9 | **Core CRM — Relations, Timeline, Activities, Docs** | B-13, B-24 | Tenant DB | `crm_relations`, `crm_tml`, `crm_tml_targets`, `crm_activities`, `crm_activity_targets`, `crm_doc_templates` (6) | Полиморфные связи сущностей (`crm_relations`, очистка по `RecordDeleted`). Partition-ready `crm_tml` (>20M opt-in) с multi-entity fan-out (`crm_tml_targets`: 1 звонок → контакт+сделка+компания), запись **исключительно** через `TimelineWriter` (sync для комментариев/заметок/активностей, async queue для системных событий). Активности (`call\|email\|meeting`, `planned\|done\|canceled\|missed`, `in\|out`), шаблоны генерации документов (`docx\|pdf`). |
| 10 | **Core CRM — Analytics, Forecast & Account Health** | B-13, B-24, DB-09/10 | Tenant DB | `crm_deal_metrics_daily`, `crm_owner_pipeline_daily`, `crm_activity_rollups`, `crm_conversion_funnel_daily`, `crm_rotten_queue`, `crm_forecast_rollup` (matview), `crm_account_health`, `crm_health_overrides` (8) | Детерминированные дневные агрегаты (upsert/UQ), детектор «протухших» сделок (`crm_rotten_queue`, ежечасный sweep), материализованное представление прогноза, enterprise CSM-снапшоты здоровья аккаунтов (вовлечённость из CRM + опциональный коммерческий адаптер) с ограниченными по времени ручными переопределениями. |
| 11 | **Core CRM — Conversations Inbox** | B-13 | Tenant DB | `crm_conversations` (1) | Слой омниканальной маршрутизации (`email\|chat\|messenger\|form\|call\|sms`), статусы (`unassigned\|assigned\|pending_review\|linked\|closed\|spam`), `match_confidence` (`exact\|fuzzy\|none`). Сами сообщения хранятся в `crm_tml` (`type=conversation_message`) без дублирования; защищённое действие `conversation.convert_to_lead`. |
| 12 | **Tasks (Base + Collaboration Delta)** | B-13, B-27, P12, P14 | Tenant DB | База (8): `tsk_projects`, `tsk_stages`, `tsk_sprints`, `tsk_tasks`, `tsk_task_targets`, `tsk_task_watchers`, `tsk_time_logs`, `tsk_timers`. Дельта B-27 (7): `tsk_task_coassignees`, `tsk_checklist_items`, `tsk_task_templates`, `tsk_task_template_children`, `tsk_recurrence_rules`, `tsk_task_dependencies`, `tsk_user_performance_daily` (15 всего) | Канбан-стадии (`auto_status`), спринты, FSM задачи (`open\|in_progress\|waiting\|review\|done\|cancelled`), приоритеты (`low\|normal\|high\|urgent`), полиморфные цели (сделки/лиды и др.), наблюдатели vs соисполнители, гейт приёмки (`author` или `tsk.task.accept`), чек-листы, иерархические шаблоны (`manual\|vertical`), instance-first RRULE-повторы (окно 30 дн.), DAG-зависимости (`FS\|SS\|FF\|SF`, отказ на циклах), таймеры/таймлоги, дневной KPI строго по `assignee_id` (никогда по соисполнителю). |
| 13 | **Social Contour (Digital Office Feed & Groups)** | B-28 | Tenant DB | `soc_posts`, `soc_post_reads`, `soc_reactions`, `soc_mentions`, `soc_post_attachments`, `soc_polls`, `soc_poll_options`, `soc_poll_votes`, `soc_groups`, `soc_group_members` (10) | Лента компании/отдела/группы/пользователя (`post\|announcement\|poll`), обязательное подтверждение прочтения (`requires_ack` только на `announcement`, ленивый идемпотентный `soc_post_reads`, исключение из дайджестов уведомлений), анонимные опросы (ID голосовавших не покидают `PollService`), реакции, асинхронный fan-out упоминаний, рабочие группы (owner/moderator/member) со связью к `tsk_projects.group_id` и групповым календарям. |
| 14 | **Calendar & Resource Booking** | B-29 | Tenant DB | `cal_calendars`, `cal_calendar_shares`, `cal_events`, `cal_event_overrides`, `cal_event_instances`, `cal_attendees`, `cal_reminders`, `cal_resources`, `cal_resource_bookings`, `cal_sync_connections`, `cal_sync_event_map`, `cal_booking_types` (12) | Личные/групповые/workspace-календари + ACL-шаринг (`view_busy < view < edit`), RFC 5545 RRULE master+overrides (`this_only\|this_and_following\|all`, материализация 12 мес., сохранение DST wall-clock), участники (`user\|contact\|email`, RSVP `partstat`), free-busy sweep-line, бронирование переговорок/ресурсов с PostgreSQL `EXCLUDE USING gist` полуоткрытого `[)` против double-booking, слоты бронирования (`cal_booking_types`), шифрованный CalDAV sync (`sabre/dav` v1; Google/MS Graph v1.1), атомарная пара встреча↔CRM-активность (`MeetingPairService`). |
| 15 | **Marketing (Email Campaigns & Attribution)** | B-30, D22 | Tenant DB | `mkg_segments`, `mkg_segment_members`, `mkg_message_templates`, `mkg_senders`, `mkg_campaigns`, `mkg_campaign_recipients`, `mkg_message_events`, `mkg_consents`, `mkg_consent_events`, `mkg_suppressions`, `mkg_touchpoints`, `mkg_campaign_stats` (12) | Динамические/статические сегменты (`SegmentPredicateProvider`), санитизированные Blade-like шаблоны, отправители (`unisender\|smtp`), кампании со снапшотом на момент отправки (FSM), жёсткие инварианты consent & suppression (атомарный suppress+revoke, необратимая автоматикой блокировка по bounce/complaint, только ручной unblock, RFC 8058 POST-only one-click unsubscribe), лог multi-touch атрибуции (`mkg_touchpoints`), first/last-touch поля через `Extend\EntityField` (`cf_*`), без прямых `ALTER` на таблицах CRM (`D27`). |
| 16 | **Time & Attendance (RU Compliance / ТК РФ)** | B-36, P7 | Tenant DB | `att_production_calendar_years`, `att_work_schedules`, `att_schedule_assignments`, `att_day_sessions`, `att_correction_requests`, `att_absences`, `att_timesheet_daily` (7) | Сессии рабочего дня start/pause/resume/stop (`open\|auto_closed\|pending_confirmation\|confirmed\|rejected`), 4 типа графиков (`fixed\|shift\|summed\|part_time`) на юзера/отдел, `control_mode` (`both_marks\|start_only`), автозакрытие через 16ч по wakeup, grace-окно правок 72ч, отсутствия (`vacation\|sick_leave\|day_off\|business_trip`) с `EXCLUDE USING gist` анти-overlap, версионируемый производственный календарь РФ, ночной расчёт табеля + **экспорт Т-13**, read-only сводка с `tsk.timelog.added`. Строгие запреты: гео/IP default OFF (+ ЛНА-дисклеймер), **нулевой surveillance (никаких скриншотов/кейлоггеров)**. |
| 17 | **Workflow Engine & Process Studio** | B-12, B-31 | Tenant DB | `wfl_definitions`, `wfl_versions`, `wfl_instances`, `wfl_steps`, `wfl_tasks`, `wfl_task_participants`, `wfl_timers`, `wfl_subscriptions`, `wfl_signals`, `wfl_incidents`, `wfl_logs`, `wfl_usage`, `wfl_drafts`, `wfl_process_templates` (14) | Версионируемый DAG/BPMN-like рантайм (бегущие инстансы привязаны к своей версии), шаги человеческих согласований, единый платформенный `WakeupDriver` (все таймеры/повторы/напоминания/sweep), гейт публикации `GraphValidator`, черновики визуальной студии, библиотека шаблонов процессов (никогда не авто-публикуется при установке), AI prompt-to-draft (`wfl.create_draft_from_prompt`), универсальные `entity.*` действия. |
| 18 | **Custom Fields & Smart Processes (EAV/DDL)** | B-15, B-31 | Tenant DB | `fld_entities`, `fld_field_groups`, `fld_fields`, `fld_options`, `fld_sets`, `fld_set_fields`, `fld_values`, `fld_indexes`, `fld_ddl_ops`, `fld_schema_state` (10) + динамические runtime-таблицы `cst_<slug>` | Гибрид EAV + управляемый DDL (`cf_*` колонки через очередь `fld_ddl_ops`), группы/наборы полей/опции/индексы, визард Smart Process, создающий динамические сущности `cst_<slug>` с воронками, канбан-представлениями, сохранёнными видами, динамическими правами `sp.<slug>.move_stage` и авто-регистрируемыми REST-эндпоинтами (`EntityActivated`). |
| 19 | **AI Runtime & Agentic Surface (MCP)** | B-32, R-29 | Tenant DB | `ai_agents`, `ai_agent_versions`, `ai_agent_triggers`, `ai_threads`, `ai_turns`, `ai_messages`, `ai_tool_calls`, `ai_tool_dedupe`, `ai_usage`, `ai_budgets`, `ai_models`, `ai_knowledge_sources`, `ai_chunks` (`pgvector(1024)` HNSW), `ai_pii_map` (14) | Версионируемые агенты (`system\|vertical\|custom`), триггеры (`chat\|voice\|entity_event\|schedule\|webhook\|workflow_step`), единый `ToolRegistry` (обход архитектурно невозможен), **~90+ MCP-инструментов** (`tsk.*`, `cal.*`, `soc.*`, `mkg.*`, `wfl.*`, `sp.*`, `att.*` + control plane `tenancy.*`/`identity.*`/`intl.*`), 2-фазный `ConfirmationGate` (TTL 5 мин), JCS-идемпотентность `at1:` (dedupe 24ч), обязательное **маскирование ПДн по 152-ФЗ** (`ai_pii_map` не покидает БД), бюджеты токенов (soft/hard), RAG (`USER-bge-m3` + воркер переиндексации). |
| 20 | **Intl, Geo & Multi-Currency** | B-35, D24 | Tenant + Root copy | `geo_countries`, `geo_regions`, `geo_cities` (trgm + канонический ключ ГАР), `fx_rates` (4) | Резолюция локали (0 запросов к root в hot path), переводы UI/сущностей (`spatie/laravel-translatable` jsonb), `LocalizedSearchable` хук Meilisearch, гео-справочник (страна→регион→город, ГАР, DaData suggest, **ODbL-датасеты запрещены**), ежедневный FX-синк + иммутабельный FX-снапшот на финализированных финансовых документах, `brick/money` (`bigint` минорные единицы + ISO-валюта). |
| 21 | **Import/Export & Competitor Migrators** | B-18 | Tenant DB | `ie_connections`, `ie_field_map_templates`, `ie_jobs`, `ie_job_chunks`, `ie_mappings`, `ie_errors`, `ie_migrations`, `ie_bp_migrations`, `ie_bp_nodes`, `ie_export_jobs` (10) | Чанковый импорт/экспорт, шаблоны маппинга полей, реестр ошибок, миграторы сущностей и узлов бизнес-процессов из Bitrix24/amoCRM (`ie_bp_migrations`/`ie_bp_nodes`). Подмножество 1С/CommerceML/склад (`ie_sync_*`) явно исключено из базы. |
| 22 | **DB Operations & Data Integrity** | B-26 | Tenant + Root | `archive_manifest`, `integrity_sweep_relations`, `integrity_sweep_findings`, `tenant_health_snapshots` (tenant); `ops_maintenance_jobs` (root) (5) | Очистка «сирот» для полиморфных/логических связей, манифест архивации, метрики здоровья тенантов, операции партиционирования и autovacuum. |
| 23 | **Satellites, Panels, Files & Notifications** | B-16, DB-07/08 | Tenant DB | `pnl_panel_types` (1); Laravel `media` (MediaLibrary) & `notifications` (вытеснили `med_*`/`ntf_*`); Vaulter `v_*` (версионные документы/диск); Chatom `chatom_*` (чат/мессенджер) | Унифицированный `TenantStorage::disk()` (изоляция local vs S3; MinIO отклонён из-за AGPL и архивации репо). Vaulter отвечает за версионные документы/файлы; MediaLibrary — за простые вложения; Chatom — за реалтайм-мессенджер и каналы. |
| 24 | **Vertical Presets** | B-24 | Tenant DB | `vrt_installs`, `vrt_records` (2) | Декларативные отраслевые шаблоны (`preset\|composer`), отслеживающие созданные записи для чистой установки/деактивации/обновления. |
| 25 | **Deferred Quartet (`R-30`, Bookmarks Only)** | P1.7, D7 | Future Wave 3 | Только закладки (напр. `Q29` partial unique index на `crm_activities.email_meta->>'message_id'`) | 1) Полноценный IMAP/SMTP-почтовый клиент в CRM; 2) HR-контур (рекрутинг/оргструктура сверх `sys_departments`/attendance); 3) Интерактивная доска (Whiteboard); 4) Мастер слияния дублей (Duplicate Merge Master). |
| 26 | **Explicitly Excluded / Separate Products** | D4, §113 | Outside Baseline | `com_*` (~50 таблиц коммерции), `cms_*` (FlexCMS), `mkt_*` (внешний маркетплейс `mkt_apps`/`mkt_webhook_*`), `ie_sync_*` (1С/склад), `stc_*` (БД-графы состояний), `cns_*` (отраслевые таблицы строительства) | Вынесены в отдельные продуктовые планы или будущие дельты схемы. |

### 2.3 Критические доменные правила и системные инварианты

1. **Не-уникальные РФ-реквизиты и телефоны (`B-13`, `D23`, `Н3`):** `crm_companies.inn(12)` и `kpp(9)` **явно не имеют `UNIQUE`** (несколько филиалов/контрагентов/карточек в разных воронках); `users.phone(50)` **явно без `UNIQUE`** (корпоративные/семейные номера, смена владельца SIM). `users.email` имеет case-insensitive partial unique index.
2. **Опциональный `crm.lead_mode` (`B-13`, `P19`):** флаг `crm.lead_mode` выключен по умолчанию (упрощённый режим — лид пропускается, сделка и контакт создаются напрямую), при этом таблица `crm_leads` всегда присутствует в схеме без условных миграций.
3. **Инвариант `TimelineWriter` (`B-13`, `S5 #8`):** единственная точка записи в `crm_tml` и `crm_tml_targets` — сервис `TimelineWriter` (синхронная запись для комментариев, заметок и логов активностей; асинхронная очередь для системных событий). Прямая запись из соц-ленты (`soc_*`) и сторонних модулей запрещена.
4. **Единый планировщик `WakeupDriver` (`S2 §1`):** все отложенные и периодические задачи работают через `WakeupDriver` (запрет per-module cron):
   - `tsk_recurrence_rules.materialized_until` (окно 30 дней);
   - `cal_reminders.next_fire_at`;
   - расширение горизонта `cal_event_instances` (12 месяцев по запросу);
   - sweep просроченных броней `cal_resource_bookings.held_until`;
   - reconciliation-sweep ошибок `cal_sync_connections`;
   - 16-часовой auto-close sweep для `att_day_sessions`.
   - В `boxed`-режиме тот же код прозрачно деградирует в `local_sweep`.
5. **Задачи — DAG, соисполнители и приёмка (`B-27`, `S4`, `S5 #1–#4`):** зависимости (`FS|SS|FF|SF`) проверяются на ацикличность до записи; `task.submit` и `task.complete` разрешены **только `assignee_id`** (соисполнитель может взять в работу и отмечать пункты чек-листа, но не сдавать/закрывать задачу); приёмка требует `author_id ∨ tsk.task.accept`; KPI (`tsk_user_performance_daily`) считается исключительно по `assignee_id`; правки повторяющихся задач — строго `instance-first` без перезаписи прошлого.
6. **Календарь — RFC 5545, GIST и `MeetingPairService` (`B-29`, `S5 #9–#13`):** master+overrides (`this_only|this_and_following|all`), материализация на 12 месяцев с сохранением локального настенного времени при переходах DST; анти-double-booking на уровне PostgreSQL `EXCLUDE USING gist` с полуоткрытым интервалом `[)`; валидатор запрещает бронирование ресурсов на recurring-серии в v1; клиентская встреча создаётся атомарно (`cal_event` + `crm_activity`) через `MeetingPairService`.
7. **Учёт времени РФ — ТК РФ, Т-13 и анти-слежка (`B-36`, `S5 #44–#50`):** 4 типа графиков (`fixed|shift|summed|part_time`), режим подтверждения `control_mode` (`both_marks|start_only`), автозакрытие через 16ч, 72ч grace-окно коррекций, `EXCLUDE USING gist` против пересечения согласованных отсутствий, экспорт формы Т-13, неподтверждённый день не попадает в табель, отсутствия не порождают `att_day_sessions`; гео/IP выключены по умолчанию и требуют ЛНА-дисклеймера; **surveillance-функции (скриншоты, кейлоггеры) не реализуются архитектурно** (не прячутся за флагом).
8. **Smart Processes `cst_<slug>` и Process Studio (`B-15`, `B-31`, `S5 #19–#23`):** любой пользовательский DDL проходит строго через очередь `fld_ddl_ops`; публикация workflow-схемы — строго через `GraphValidator`; запущенные инстансы не мигрируют на новую версию; установленные шаблоны никогда не авто-публикуются; MCP-мутации стадий обязаны проходить `StageTransitioner`.
9. **Consent-first Маркетинг (`B-30`, `D22`, `D27`, `S5 #14–#18`):** **Consent ≠ Permission** — `mkg_consents`/`mkg_suppressions` принадлежат контакту и проверяются безусловно вне зависимости от роли/агента; suppress+revoke исполняются в одной транзакции; реактивная блокировка по bounce/complaint не снимается автоматикой (только ручной unblock); RFC 8058 one-click unsubscribe — только `POST`, не `GET`; агенты v1 не имеют права запускать/шедулить кампании; поля атрибуции добавляются через `Extend\EntityField` (`cf_*`), без прямых `ALTER` CRM-таблиц.
10. **AI-native и каталог ~90+ MCP-инструментов (`B-32`, `S3`, `S4`, `S5 #24–#28`):** единый `ToolRegistry` (обход провайдером невозможен), нейминг `module.verb_noun` (wire-проекция `.` → `_`), 4 lint-правила JSON Schema; состав каталога: ~61+ волновых тулз (`tsk`: 14, `cal`: 12, `soc`: 14, `mkg`: 8, `wfl/sp`: 13) + `att`: 13 + ядро CRM + control plane (`tenancy.*`, `identity.*`, `intl.*`); 2-фазный `ConfirmationGate` (TTL 5 мин), JCS-идемпотентность `at1:` (dedupe 24 ч), обязательное маскирование ПДн по 152-ФЗ (`ai_pii_map` не покидает контур БД).

### 2.4 Роли, 28 дельта-позиций прав волны, скоупы и авторизация агентов (`S4_permissions`)

- **Принципалы:** `user`, `api_key`, `agent` (общая таблица `aut_role_assignments`). Системные базовые роли: `owner`, `admin`, `employee` + пользовательская UI-матрица (`aut_role_matrix`), компилируемая в AzGuard.
- **28 новых дельта-позиций прав волны (все `workspace/account`-scoped, если не указано иное; мульти-действия `mkg.*` сгруппированы в 6 позиций / 18 атомарных ключей):**
  - *Tasks (1):* `tsk.task.accept` (OR-авторизатор: `author_id ∨ permission`).
  - *Social (5):* `soc.group.create`, `soc.group.manage` (`∨` group owner), `soc.post.moderate` (`∨` owner/moderator), `soc.post.publish_company` (governance `requires_ack`), `soc.post.create` (проверка членства в группе); одобрение заявок на вступление = доменная роль `soc_group_members.role` (не permission key).
  - *Calendar (1):* `cal.resource.manage`; `cal.calendar.share` — self-service для владельца/носителя `edit`.
  - *Marketing (6 групп / 18 ключей):* `mkg.segment.{view,create,edit,archive}`, `mkg.campaign.{view,create,edit,launch,pause,cancel}` (`launch` строго отделён от `edit`), `mkg.template.{view,create,edit}`, `mkg.consent.{view,manage}`, `mkg.sender.{view,manage}`, `mkg.report.view`.
  - *Smart Processes & Views (4):* `sp.entity.create` (high-stake), `sp.entity.manage`, динамический `sp.<slug>.move_stage`, `core.view.manage_shared`.
  - *AI (4):* `ai.agent.view`, `ai.agent.manage`, `ai.agent.publish` (разделение обязанностей: publisher ≠ editor), `ai.ledger.view`. **Запрещён супер-ключ `ai.*` для HITL-одобрения** — подтверждение требует `capability` целевого доменного инструмента.
  - *Tenancy / Identity (1 tenant-side + control-plane):* `wsp.member.remove` (проверяется на стороне тенанта до вызова центрального revoke API). Control-plane права (`tenancy.*`, `storage.*`, `tls.*`, `identity.*`) работают через staff/ops/impersonation вне тенантного AzGuard.
  - *Attendance (6):* `att.day_session.confirm`, `att.correction.approve`, `att.absence.approve`, `att.schedule.manage`, `att.timesheet.view_others`, `att.timesheet.export` (собственный день/правки/отсутствия/табель — self-service `principal.userId == target.userId`).
- **Аддитивные скоуп-предикаты (после разрешения конфликта ролей):**
  - `member_of_group`: `group_id IS NULL OR group_id IN (SELECT group_id FROM soc_group_members WHERE user_id = :u AND status = 'active')` (применяется к проектам, постам, групповым календарям).
  - Эффективный доступ к календарю: `MAX(owner | workspace | group membership | cal_calendar_shares)` при порядке `view_busy < view < edit`.
- **FSM Guards:** `task.submit`/`task.complete` = только `assignee`; `campaign.launch` = явное право; переход `day.stop → pending_confirmation|confirmed` определяется `control_mode` графика.
- **4-слойное пересечение прав ИИ-агента (`AND`):**
  1. Роль агента в AzGuard (`principal_type='agent'`).
  2. Allowlist версии агента (`ai_agent_versions.tools`).
  3. `capability` целевого инструмента (`∩` права инициировавшего пользователя при impersonation).
  4. `ConfirmationGate` для мутаций/необратимых действий (**агентам v1 запрещён запуск/шедулинг маркетинговых кампаний**).

### 2.5 7 эталонных потоков, доменные события, API-контракты и техпины (`S2`, `S3`, `P11–P19`)

- **7 эталонных кросс-модульных потоков (`S2 §2`):**
  1. Workflow создаёт задачу из шаблона → ждёт `entity_event`/сигнал `tsk.task.accepted`.
  2. Governance-объявление (`requires_ack`) → ленивый `soc_post_reads` + исключение из дайджестов уведомлений.
  3. Маркетинговая кампания → снапшот сегмента → rate-limited отправка → bounce/complaint → атомарный suppress+revoke.
  4. Клиентская встреча → атомарный `MeetingPairService` (`cal_event` + `crm_activity`) → синхронный `TimelineWriter` в сделку → wakeup-напоминание.
  5. Мутационный вызов инструмента агентом (напр., `cal.book_resource`) → `ConfirmationGate::prepare` (TTL 5 мин) → HITL-подтверждение → `at1:` идемпотентный commit.
  6. Сага визарда Smart Process → `fld_`-DDL пайплайн → воронка/стадии → канбан saved view + авто-REST.
  7. Рабочий день Attendance + `tsk.timelog.added` read-only сводка («над чем сотрудник работал сегодня»).
- **Реестр пространств имён доменных событий (`S3 §2`, 0 коллизий):**
  - `crm.*` (lead, deal, contact, company, activity, record, doc, onboarding)
  - `tsk.*` (`created/assigned/status_changed/completed/overdue`, `timelog.added`, дельта: `coassignee_added/removed`, `submitted_for_review`, `accepted/rejected`, `reassigned`, `checklist_item.toggled`, `materialized_from_template`, `recurrence.instance_created`, `dependency.linked/unlinked`)
  - `soc.*` (`post.published/acknowledged/mentioned`, `poll.voted`, `group.created/join_requested/member_joined/member_left`)
  - `cal.*` (`event.created/updated/cancelled`, `attendee.invited/responded`, `resource.booked/booking_released`, `reminder.fired`, `sync.completed/failed`)
  - `mkg.*` (`segment.entered/left`, `campaign.launched/paused/completed/blocked`, `message.bounced/complained/clicked`, `consent.confirmed/revoked`, `suppression.added`)
  - `wfl.*` / `sp.*` / `cst.*` / `core.*` (`draft.saved`, `template.installed/saved`, `sp.<slug>.created`, `cst.<slug>.stage_changed`, `core.saved_view.created/deleted`)
  - `ai.*` (`thread.started`, `turn.completed/waiting_approval`, `tool_call.prepared/committed/rejected`, `budget.soft_exceeded/hard_exceeded`, `agent.version_published`)
  - `att.*` (`day.started/paused/resumed/stopped/auto_closed/confirmed/rejected`, `correction.requested/approved/rejected`, `absence.requested/approved/rejected`, `schedule.assigned`)
  - Control plane: `tenancy.account.{activated,moved,export_ready}`, `identity.membership.{granted,revoked}`, `intl.fx_rates.updated`.
- **API & Wire-контракты (`P11–P19`, `D49`, `D51`):**
  - Auth: Sanctum stateful browser sessions + CSRF (запрет PAT в `localStorage`), Fortify headless login/logout/password-setup/reset (anti-enumeration `200`)/email-verification/2FA (QR + recovery codes), `/api/v1/auth/me`, `SwitchWorkspace`, строгое разделение JSON-ответов Fortify и конверта `/api/v1`, явные коды `401/403/419/422/429` и именованные rate-limiters, ноль `/register` и invitation-эндпоинтов внутри CRM.
  - Operations/Transport (`D51`): `CoreX\Invocation` (`OperationHandler`, `RequestContext`, default-deny guards) + `axiomasoft/corex-operations` + OpenAPI (`contracts/api/v1/openapi.json`) + генерация типизированного TS-клиента.
  - Поставленные/запланированные бэкенд-срезы: Tasks CRUD + идемпотентный complete + scoped form options + фильтры (`P12`/`P14`); Companies + Contacts + типизированный M2M + scoped reads/options (`P17`); Sales Pipelines & Stages → Lead → Convert (Contact/Company/Deal) → Deal Stage Transitions & Outcomes → Activities & Timeline (`P19`).
- **Зафиксированные внешние интеграции и техпины в `FLEX-2`:** `stancl/tenancy` v4 (dev-master + fork mirror — **заменяется в новом плане**), `laravel/fortify`, `laravel/sanctum`, `spatie/laravel-medialibrary`, `spatie/laravel-translatable`, `brick/money`, `symfony/intl`, `rlanvin/php-rrule`, `sabre/dav` (CalDAV RFC 6578), Unisender + SMTP (RFC 8058), DaData (suggest, 10k/day), Meilisearch (`LocalizedSearchable`), `pgvector` (`vector(1024)` + TEI `USER-bge-m3`), `laravel/ai` + `laravel/mcp` (v0.8.2), `Reverb`, RU S3-провайдеры (Yandex/VK/Selectel — **MinIO дисквалифицирован** из-за AGPL и архивации), AzGuard, Vaulter, Chatom, AgenTools, RegHub.

### 2.6 Реестр 23 тарифных квот (`root_plans.limits`), операционные пороги и Edition Gating (`S5_nft-ac`)

#### 23 ключа `root_plans.limits` (21 волновой ключ + 2 ключа `att.*` из `P7`)

| # | Ключ | Модуль | Default | Класс (`D-005 §3`) | Точка Enforcement |
|---|---|---|---|---|---|
| 1 | `tasks.max_coassignees` | B-27 | `20` | C | `TaskService::addCoassignee` |
| 2 | `tasks.max_checklist_items` | B-27 | `200` | C | `ChecklistService::addItem` |
| 3 | `tasks.dependency_graph_max_edges` | B-27 | `500 / проект` | C | `DependencyService::link` |
| 4 | `tasks.recurrence_window_days` *(ops)* | B-27 | `30` | C | `RecurrenceService` |
| 5 | `soc.groups_max` | B-28 | `50` | A | `GroupService::create` |
| 6 | `soc.post_attachments_max` | B-28 | `10 / пост` | C | `PostService::publish` |
| 7 | `soc.poll_options_max` | B-28 | `20` | C | `PollService` / `PostService::publish` |
| 8 | `soc.fanout_batch_size` *(ops)* | B-28 | `500 / чанк` | — | fan-out очередь |
| 9 | `calendar.max_sync_connections` | B-29 | `5` | A | `CalendarSyncAdapter` |
| 10 | `calendar.max_attendees_per_event` | B-29 | `50` | C | `AttendeeService::invite` |
| 11 | `calendar.max_freebusy_participants` | B-29 | `20` | C | `FreeBusyService` |
| 12 | `mkg.emails_month` | B-30 | `50 000` (pro) | A | rate-limited queue |
| 13 | `mkg.senders_max` | B-30 | `3` | A | `SenderHealthService` |
| 14 | `mkg.daily_send_limit` | B-30 | `5 000 / сутки` | A | rate-limited queue |
| 15 | `mkg.chain_steps_month` | B-30 | `200K` (pro) / `1M` (ent) | A | action `mkg.email.send` |
| 16 | `ai.mcp_calls_per_hour` | B-32 | `1000` (per PAT) | A | `ToolRegistry::call` |
| 17 | `ai.tool_calls_per_day` | B-32 | `5000` (per PAT) | A | `ToolRegistry::call` |
| 18 | `ai.agents_max` | B-32 | `5` (v1) | A | `AgentRuntime` |
| 19 | `ai.confirm_token_ttl_minutes` *(ops)* | B-32 | `5 мин` | C | `ConfirmationGate::prepare` |
| 20 | `ai.tool_dedupe_ttl_hours` *(ops)* | B-32 | `24 ч` | C | `ai_tool_dedupe` sweep |
| 21 | `intl.dadata_requests_per_day` | B-35 | `10 000` | C | `AddressSuggestProvider` |
| 22 | `att.work_schedules_max` | B-36 | `20` | C | `WorkScheduleService::createSchedule` |
| 23 | `att.timesheet_history_months` | B-36 | `12` (std) / `36` (pro) / `unlim` (ent) | A | `TimesheetService::getPeriod` |

> **Примечание:** `B-31` (Studio/SP) переиспользует квоты `flex/attributes` (`B-15 §7.2`); `B-33`/`B-34` относятся к control-plane и лежат вне tenant-тарифной сетки.

#### Операционные пороги (вне `root_plans.limits`, ops-конфиг)

| Параметр | Модуль | Норматив |
|---|---|---|
| Autovacuum-профиль ячейки | B-33 | `autovacuum_max_workers >= 10`, `vacuum_scale_factor=0.02` на горячих таблицах, алерт лага >24ч |
| Перенос тенанта между ячейками | B-33 | `<=50 ГБ`: `pg_dump`/`pg_restore -j` (даунтайм `<=30 мин`); `>50 ГБ`: logical replication v2 |
| Учёт `storage_mb` | B-33 | инкрементальный ledger + ночная реконсиляция, допустимый дрейф `<=1%` |
| Resume provisioning saga | B-33 | `<=15 мин` (алерт `>1ч`) |
| Очистка tenant-сессий при revoke | B-34 | `<=60 с` с момента `Identity\MembershipRevoked` |
| Ротация sync-credentials календаря | B-29 | `180 дней` (soft), алерт при возрасте `>365 дней` |
| FX-синк retention и ретраи | B-35 | retention `>=3 года`; 3 ретрая backoff `5/15/60 мин` → алерт |
| Объём `geo_cities` (budget клонирования) | B-35 | целевой потолок `<=200 000` строк *(требует PoC-замера)* |
| Автозакрытие рабочего дня (`att.auto_close_threshold_hours`) | B-36 | `16 часов` (глобальная ops-константа, не параметр графика) |
| Grace-окно правок задним числом (`att.correction_grace_hours`) | B-36 | `72 часа` |

#### Матрица Edition Gating

| Тариф / Тир | Включённые модули и возможности |
|---|---|
| **Standard** | Tasks: coassignees, checklists, templates; Social: feed, groups; Calendar: events, RSVP; Intl: read-only geo/locale; Attendance: `timesheet_history=12 мес.` (при включённом модуле). |
| **Pro** | Tasks: recurrence, dependencies, KPI; Social: governance announcements (`requires_ack`); Calendar: resource booking, external sync; Marketing: segments, campaigns, chains (`200K/мес`), reports; Process Studio + Smart Processes (`attributes.entities.custom_create`); Attendance: `att.core` (`36 мес.`); Intl: `intl.multicurrency`. |
| **Enterprise** | Marketing: multi-touch атрибуция, multi-sender, `1M` chain steps/мес.; Attendance: безлимитная история табеля; Core CRM: Account Health CSM; AI/MCP: декларативный per-tool гейтинг через `Tool::editions()`. |

### 2.7 Инженерные стандарты БД и разрешения коллизий (`DB-01..DB-15`)

- **Ключи и аудит:** PK — генерируемые приложением **UUIDv7** (исключения: ISO natural keys `geo_countries`/`geo_regions` и natural keys `ai_tool_dedupe`/`ai_pii_map`); поле `ACTOR` jsonb на мутациях; `sys_audit_log` использует `(created_at, seq IDENTITY)` для детерминированного polling (`DB-11`).
- **Масштабирование и расширения PG:** `pg_partman` opt-in на 6 append-only таблицах волны + `crm_tml` (>20M строк); ленивое подключение расширений по модулям (`pg_trgm`, `btree_gist`, `ltree`, `vector`; **`citext` запрещён**).
- **Связи и политики удаления:** кросс-пакетные FK выносятся в финальный интеграционный этап миграций (`D20–D21`); нулевые кросс-БД FK; soft-delete только на конфиг/мастер-сущностях, FSM-статус на транзакционных, hard-delete на M2M-связках; `updated_at` в append-only добавляется только при наличии изменяемых после вставки колонок.
- **Решённые коллизии схемы (`DB-01..DB-15`):** единая таблица `users` (`password_hash` + Fortify-адаптер); согласование UUIDv7 PK против vendor `bigint` morphs (`DB-05`); живые префиксы vendor `v_*`/`chatom_*` вместо бумажных `vlt_*`/`cht_*` (`DB-07`); использование стандартных Laravel `media`/`notifications` вместо дублирующих `med_*`/`ntf_*` (`DB-08`).

---

## 3. Реестр 50 Safety-инвариантов и кросс-БД принципов идентичности (`Н1–Н4`)

Нарушение любого из 50 инвариантов (`S5_nft-ac` §3 + дельта `P7.3`) классифицируется как **безусловный блокер релиза**.

### 3.1 Кросс-БД нормативы идентичности (`Н1–Н4`, канон `B-11 §7.3`, решение `D23`) и Красная зона (`К1–К5`)

| Код | Норматив | Инженерный смысл |
|---|---|---|
| **Н1** | Единственный ключ связки `root ↔ tenant` = `identity_id` (`root_identities.id`) | Логический `users.id = root_identities.id`; никакие внешние поля не используются как join/lookup-ключ идентичности. |
| **Н2** | 🔴 **Жёсткий запрет авто-merge / авто-привязки identity по телефону или email** | Предотвращает кросс-тенантную коллизию и угон учёток (юридический/security инцидент). |
| **Н3** | Колонка `phone` **без `UNIQUE`-ограничения** | Один телефон может встречаться у нескольких контактов/пользователей и переходить между владельцами. |
| **Н4** | Email приглашения = **транспорт доставки, не ключ связки** | Принятие инвайта привязывает текущую аутентифицированную `identity_id`, а не совпавший адрес почты. |
| **К1–К5** | Красная зона `tenant-isolation` | Ни один поток не нарушает изоляцию аккаунтов; резолюция `locale` делает **0 запросов к Root DB** в hot path. |

### 3.2 Полный чек-лист 50 Safety-инвариантов (`#1–#50`)

#### Tasks (`B-27`, `#1–#4`)
- [ ] **#1** DAG-инвариант: цикл в `tsk_task_dependencies` отклоняется до записи.
- [ ] **#2** Единственный путь записи статуса — `StateMachine::fire` *(канон, переиспользуется всеми 10 FSM-модулями волны)*.
- [ ] **#3** КПД считается исключительно по `assignee_id`, никогда по соисполнителю (`coassignee`).
- [ ] **#4** Правка повторяемости (`recurrence`) строго `instance-first` — прошлые экземпляры не переписываются.

#### Social Contour (`B-28`, `#5–#8`)
- [ ] **#5** Абсолютная анонимность опроса — `voterIds` никогда не покидают `PollService`.
- [ ] **#6** Governance-CHECK: `requires_ack` допустим только при `kind = 'announcement'`.
- [ ] **#7** Подтверждение прочтения (`ack`) идемпотентно (`UPSERT`, не дублирует строку).
- [ ] **#8** Социальная лента никогда не пишет в `crm_tml` напрямую.

#### Calendar & Resource Booking (`B-29`, `#9–#13`)
- [ ] **#9** Анти-double-booking ресурсов — PostgreSQL `EXCLUDE USING gist`, гонка = constraint violation.
- [ ] **#10** Идемпотентность внешнего sync (`UPSERT` по `connection + cursor`).
- [ ] **#11** DST-инвариант: экспансия RRULE не сдвигает локальное настенное время (`wall-clock`) при переходах часового пояса.
- [ ] **#12** Секреты внешней синхронизации никогда не хранятся в открытом виде в `cal_sync_connections`.
- [ ] **#13** Бронирование ресурса на recurring-событие запрещено валидатором (в v1, не на уровне БД).

#### Marketing (`B-30`, `#14–#18`)
- [ ] **#14** Consent-инвариант: письмо не покидает конвейер отправки без активного `consent`.
- [ ] **#15** Атомарность `suppress + revoke` (строго в одной транзакции).
- [ ] **#16** Реактивная защита (bounce/complaint) необратима автоматикой — снятие только вручную.
- [ ] **#17** One-click unsubscribe (RFC 8058) — только `POST`, никогда не `GET`.
- [ ] **#18** ИИ-агент v1 не может запускать или шедулить маркетинговые кампании.

#### Process Studio & Smart Processes (`B-31`, `#19–#23`)
- [ ] **#19** Smart Processes не генерируют DDL в обход `fld_`-пайплайна (`fld_ddl_ops`).
- [ ] **#20** Публикация процесса проходит строго через канонический `GraphValidator`.
- [ ] **#21** MCP-мутации стадий не обходят `StageTransitioner`/statecraft.
- [ ] **#22** Бегущие инстансы процессов не мигрируют на новую версию после `publish`.
- [ ] **#23** Установка шаблона процесса никогда не выполняет авто-публикацию.

#### AI Runtime & Agentic / MCP (`B-32`, `#24–#28`)
- [ ] **#24** `ConfirmationGate`: мутационный инструмент не исполняется без подтверждения.
- [ ] **#25** Идемпотентность commit по JCS-ключу `at1:`.
- [ ] **#26** Маскирование ПДн (152-ФЗ) обязательно для всех вызовов LLM; таблица `ai_pii_map` не покидает контур БД.
- [ ] **#27** HITL-одобрение требует `capability` целевого инструмента, а не супер-permission `ai.*`.
- [ ] **#28** Обход `ToolRegistry` провайдером архитектурно недостижим.

#### Tenancy, Provisioning & Storage (`B-33`, `#29–#33`)
- [ ] **#29** Stateless app-контейнеры: durable-файлы никогда не хранятся на локальном диске app-ноды в cloud.
- [ ] **#30** `tenant_id` берётся исключительно из `TenantContext`, никогда из пользовательского ввода.
- [ ] **#31** Идемпотентность регистрации/провижининга по `signup_key`.
- [ ] **#32** Компенсация саги: сбой сидирования после 3 ретраев → `DROP` + новая чистая БД из болванки (не «доснашивание»).
- [ ] **#33** Единая storage-обвязка: MediaLibrary и Vaulter работают только через `TenantStorage::disk()`.

#### Cross-DB Identity & Access (`B-34`, `#34–#38`)
- [ ] **#34** `Н1` — единственный ключ связки `root ↔ tenant` = `identity_id`.
- [ ] **#35** `Н2` — 🔴 запрет авто-merge / авто-привязки identity по телефону или email.
- [ ] **#36** `Н4` — email приглашения = транспорт доставки, не ключ связки.
- [ ] **#37** Красная зона `К1–К5` (`tenant-isolation`) не нарушается ни одним потоком.
- [ ] **#38** SSO закрывается немедленно при revoke, независимо от задержки fan-out.

#### Intl, Geo & FX (`B-35`, `#39–#43`)
- [ ] **#39** Иммутабельный FX-снапшот — курс не пересчитывается задним числом после финализации финансового документа.
- [ ] **#40** Красная зона `К1–К5`: резолюция `locale` делает **0 запросов к Root DB** в hot path.
- [ ] **#41** Инвариант денег `B-14` (`bigint` + ISO `currency`) не нарушен ни одним новым контрактом.
- [ ] **#42** Идемпотентность FX-синка гарантирована `UNIQUE`-четвёркой.
- [ ] **#43** ODbL-датасеты (share-alike) запрещены в гео-справочнике.

#### Time & Attendance (`B-36`, `#44–#50`)
- [ ] **#44** Единственный путь записи статуса рабочего дня — `StateMachine::fire` (наследование `#2`).
- [ ] **#45** Гео/IP-контроль выключен по умолчанию; включение per-tenant требует ЛНА-дисклеймера.
- [ ] **#46** Функции слежки (скриншоты, кейлоггеры) не реализуются в v1 — не скрываются feature-флагом.
- [ ] **#47** Анти-overlap согласованных отсутствий — `EXCLUDE USING gist`, гонка = constraint violation.
- [ ] **#48** Tenant-isolation: 0 кросс-аккаунтных утечек по всем 7 таблицам `att_*`.
- [ ] **#49** Неподтверждённый рабочий день не попадает в табель (`att_timesheet_daily`).
- [ ] **#50** Отсутствие (`att_absences`) не создаёт запись `att_day_sessions` (два домена не смешиваются).

---

## 4. Ключевые архитектурные решения (`D1–D51`) и постмортемы

### 4.1 Сводный реестр решений `D1–D51` (по тематическим кластерам)

| Кластер | Решения | Суть зафиксированных архитектурных решений |
|---|---|---|
| **Управление планом и консолидация** | `D1–D11` | `D1–D3`: один мастер-план на продукт (`FLEX-2` объединил `FLEXCRM-W2`, `FLEX-IMPL`, `FLEX-CODE`), канонические артефакты остаются в `plans/flex/`. `D4`: периметр = только FlexCRM + нужные модули CoreX; порядок продуктов `CRM → CMS → Store`. `D5`: разделение моделей по ролям (Sonnet-оператор, frontier-архитектор, `opus/xhigh` адверсариальный аудит, `sonnet/low` закрытие). **`D6` (Interrupt Policy):** некардинальные вопросы фиксируются в `open-questions.md` без остановки; кардинальные триггеры (`tenant-isolation`, `money/billing`, `load-bearing arch`, канон `D1–D17`) дают жёсткий `🔴 Blocked`. `D7/D9/D10/D11`: Deferred Quartet (`R-30`) — только закладки; тезисы `§A–§F` влиты в волну; поиск сотрудников по Root DB (`§E`) — roadmap; дельты канона собираются и арбитрируются в `P4.2` без скрытых правок. `D8`: ранний стек-снапшот (позже вытеснен `D37`/`D49`). |
| **Домены, 3-Tier Reuse и 4-слойная доктрина пакетов** | `D12–D29` | `D12`: **Правило 3-Tier Reuse** (100% совпадение → как есть; частичное → пакет-обёртка; иначе → минимальная своя реализация). `D13`: добавлен модуль Attendance (`P7`, `B-36`, ТК РФ/Т-13). `D14–D19`: программная фаза `P6` (26 вех), запрет `plan-exec` на кросс-репо делегатах, заморозка `DB_SCHEMA.md` до кода (`D17`). `D20–D21`: `DB_SCHEMA.md` v1.0, разрешение `C1–C6` (кросс-пакетные FK в финальной интеграционной миграции). `D22`: маркетинг — OSS-пакет с монетизацией строго через edition-флаги (без форков кодовой базы). `D23`: канонизация `Н1–Н4` в `B-11 §7.3`. `D24`: единый `corex/intl` для i18n+locale+geo+FX+money. **`D29` (заменил `D25`) — 4-слойная доктрина пакетов:** `L0` (`corex/*` агностичные примитивы) → `L1` (`corex/*` доменные основы типа `corex/tasks`) → `L2` (`flex/*` тематические модули экосистемы) → `L3` (`packages/flexcrm/<name>/` продуктовая композиция); кросс-экосистемные пакеты (`AzGuard`, `Vaulter`, `Chatom`, `AgenTools`) живут снаружи. `D26–D27`: атрибуция маркетинга через `Extend\EntityField` (`cf_*`), без `ALTER` CRM-таблиц. `D28`: центральный IdP (`id.flex.ru`) выделен в отдельный план `FLEXID`. |
| **Архитектура кода, Solution Apps, Schema Gate и Auth** | `D30–D40` | `D30/D32/D33`: фаза `P8` (`B-37/B-38/C-07`), публикация/очистка ассетов в `C-05`, **полный запрет `app/Modules/**`** (L3 только в `packages/flexcrm/<name>/`, L2 — внешние репо по единой анатомии `C-02`). `D31/D34–D36`: машиночитаемые колонки `Model/effort` и `Exec` в Routing table; паттерн **committed GREEN pin carrier** (`findings-P6.x-*-green.json` с пинами коммита/тега/тестов). `D37`: отказ от Inertia-монолита в пользу Laravel API + Nuxt SPA + независимых composition roots `solutions/<industry>/` (отрасли не наследуют `final`-классы ядра). `D38`: обязательное утверждение владельцем полной физической схемы (`schema-DATABASE_SCHEMA.json` + точный SHA-256) до миграций (`P9.3`). `D39`: общая БД аккаунта между базовым FlexCRM и solution-приложениями. `D40`: нулевая саморегистрация/создание доступов внутри CRM. |
| **Реальность исполнения, Backend-Only и Rebase на CoreX** | `D41–D51` | `D41–D48`: разделение паритета внешних пакетов CoreX и локальных бэкенд-срезов FlexCRM (`P14` Tasks options/filters, `P15` CRM readiness matrix, `P16` спецификация паритета CRM). **`D49` (Backend-Only Mandate):** UI/дизайн выведены за периметр; поставка = типизированные доменные/API контракты, Actions, валидация/authz, read-запросы, композиция тенантинга/идентичности/модулей, квалификация схемы/установки, API/integration/security тесты. `D50`: интеграция `P17.1` строго на реальном физическом адаптере аккаунта/сессии/workspace (запрет boxed-фейков, pass-through Actions и грязных path-repo хаков). **`D51` (Rebase на CoreX `main` `586012eb`, Oct 2026, 22 пакета):** стоп переписыванию существующих движков; потребление строго через публичный `Api`/`Spi` (запрет `Internal`); разрывы CoreX фиксируются в отдельном блоке обсуждения; очередь пересобрана в `P18` (CoreX migration baseline) → `P19` (Sales backend) → `P20` (qualified installed delivery). |

### 4.2 Постмортем исполнения `P11.2` (`findings-P11.2-execution-postmortem.json`)

5 жёстких инженерных правил, оплаченных реальными инцидентами на реализации Auth/Session-среза:

1. **Гард против уничтожения dev-БД:** запуск `php artisan migrate:fresh --env=testing --force` внутри работающего app-контейнера сохранил переменную окружения контейнера `DB_DATABASE=axioma_crm` и **стер рабочую dev-БД**.
   - *Обязательный guardrail:* preflight-проверка перед любой деструктивной командой БД, утверждающая одновременно `APP_ENV=testing` **И** точное имя `DB_DATABASE=<test_db>`.
2. **Правило канонического Compose:** запрещён ad-hoc `docker compose run/up` в обход канонического `Make`-таргета и зафиксированных env-файлов.
3. **Circuit Breaker цикла исполнения и ревью:** жёсткий бюджет на задачу: `1 проход реализации → 1 фокусный прогон тестов → 1 risk-scoped полный прогон → 1 независимое ревью → максимум 1 раунд фиксов/перепроверки`. Появление второго крупного цикла = немедленный стоп и эскалация владельцу.
4. **Security Matrix до написания кода:** полная матрица состояний авторизации (новый логин, активная сессия, PAT, незавершённая 2FA, альтернативный guard, деактивация пользователя, регистронезависимая уникальность email) перечисляется *до* старта кодирования, а не ловится на ревью.
5. **Changed-Scope Verification:** бэкенд-правки по итогам ревью не должны запускать несвязанные прогоны (например, фронтенд-сборки).

### 4.3 Постмортем раздувания контекста (`1.94 MB`) и хрупкости JSON-бандлов (`P17.1`)

В `findings-corex-rebase-20261008.json` зафиксирован критический провал монолитного JSON-планирования: скомпилированный контекстный пакет задачи `P17.1` раздулся до **1.94 MB**, поскольку неограниченная история, полная 350 КБ JSON-схема и подписанные бандлы тянули всё в каждый промпт. Более того, любая мелкая правка `plan.json` инвалидировала SHA-256 хеши всех нижестоящих бандлов.  
**Вывод для нового плана:** компактные доменно-разделённые Markdown-файлы, короткие секционные якоря в `Required Reads` и отказ от подписанных монолитных контекст-бандлов.

### 4.4 Остаточные риски CoreX (`RDY-01..RDY-10`, Oct 2026) и 4 стадии готовности

Аудит `P15–P18` доказал критическое инженерное различие 4 стадий, которые запрещено путать при приёмке пакетов:  
`Producer source readiness ≠ Local candidate ≠ Cold-installed consumer qualification ≠ Stable release`.

Зафиксированные остаточные дефекты CoreX (`findings-corex-discussion-20261008.json`), требующие отслеживания на стороне продюсера:
- `RDY-02`: устаревшие source/digest релизные квитанции;
- `RDY-04`: коллизия ключа бюджета актора user vs agent в `corex-operations` (нужен ключ с учётом `principal_type`);
- `RDY-05`: повреждённый `installed.json` обязан отказывать fail-closed;
- `RDY-08`: маркеры отложенных тестов возвращали успех без фактического выполнения;
- `RDY-01/03/06/07/09/10`: гигиена релизов, обратной совместимости (BC), сканеров и документации.

---

## 5. Паттерны организации плана и ревью, переносимые в Markdown-план FlexCRM

### 5.1 Три взаимодополняющих паттерна фаз

1. **Design Synthesis Pipeline (`P1→P5`, мини-пайплайны `P7`, `P8`):**
   - `Research` (верифицированные паттерны с явной секцией `→ inputs`) → `Blueprint Drafts` (архитектура модулей) → **5-осевая Aspect-Slice Verification (`DB → Flows → Contracts/Events/MCP → Permissions/Scopes → NFR/Quotas/Safety/AC`)** → `Adversarial Consistency Audit & Arbitration` → `Canonical Commit`.
   - *Почему Aspect-Slice сработал безотказно:* одновременный проход по всем модулям вдоль одной оси выловил дубли событий, конфликты семантики повторов, пропущенные scope-предикаты и противоречия safety-инвариантов **до написания первой строки кода**.
2. **Program Capability Coverage Map (`P6.1–P6.26`):**
   - Карта покрытия сквозных возможностей по внешним пакетам/делегатам с явным `Exec = manual`, кросс-репо командами запуска и **committed GREEN pin carriers** (`delegate_head`, `tags`, `composer_test`, `phpstan`, `contract_checks`). Никогда не смешивается с локальными задачами реализации.
3. **Incremental Executable Delivery Queue (`P9–P20`):**
   - Строгий DAG ограниченных вертикальных бэкенд-срезов (1 видимый сценарий на задачу: `Schema Gate → Compatibility/Deps → Auth/Physical Context → Base Module → Core Domain Scenarios → Cold Installed Qualification`).
   - **Deliberate Skeleton Phases:** нижестоящие фазы намеренно остаются крупнозернистыми до приёмки базового слоя, исключая спекулятивные контракты поверх устаревших допущений.

### 5.2 Анатомия контракта задачи (Шаблон для Markdown-плана)

Каждая исполняемая задача обязана содержать 8 жёстких блоков:
1. **Header:** `ID`, `Title`, `Status` (`⬜ Not started` / `🟡 In progress` / `🟢 Done` / `🟠 Done with deviations` / `🔴 Blocked` / `⛔ Paused`), `Depends On` (DAG), `Route` (`Model/effort` + `Exec: manual | plan-exec`), `Review Mode` (`self | requested | adversarial`), `Authority` (`routine | owner_gate | external_gate`).
2. **Intent & Why:** 2–3 строки с прямой привязкой к решению владельца (`D#`) и целевому сценарию.
3. **Required Reads (Scoped):** упорядоченный список `path + #anchor + why` с жёстким запретом читать вне списка.
4. **Scope Included / Scope Excluded:** жёсткий забор против расползания; всё «полезное сверх» уходит в `Pending`.
5. **Files (Candidate / Touched):** точные пути с пометками `new` / `edit` / `read-only`.
6. **Implementation Rules:** конкретные инварианты (запрет `Internal`-импортов, запрет pass-through Actions, preflight-гард БД).
7. **Validation / Acceptance Criteria (`V1..Vn`):** исполняемые команды (`cmd` + точный `expect`) и поведенческие проверки с **обязательными negative / security / tenant-isolation тестами**.
8. **Deliverables & Evidence Receipt:** артефакты, логи, хеши, счётчики тестов и явный блок **Exclusions** (что *не* заявлено GREEN).

### 5.3 Таблица маршрутизации ролей и контур анти-false-positive ревью (`Routing Table`)

| Роль | Тир модели / Effort | Режим `Exec` | Зона ответственности и ограничения |
|---|---|---|---|
| **Driver / Operator** | `economy / medium` | loop orchestrator | Читает статус-доску и `DRIVER`, диспетчеризует шаги, соблюдает гейты и стоп-условия. **Запрещено менять контент или решения.** |
| **Scout** | `economy / low` | automated | Read-only сканирование статусов фаз для вычисления готового DAG-фронтира. |
| **Architect / Designer / Researcher** | `frontier / high–xhigh` | `manual` | Внешние исследования, доменные спецификации, 5-осевые Aspect Slices, дельты схемы, арбитраж открытых вопросов. |
| **Implementer (Backend Slice)** | `implementation / high` | `plan-exec` / `manual` | Реализует один ограниченный срез строго в рамках `Scope Included` + `Files`, запускает фокусные и risk-scoped тесты. |
| **Mechanical Executor** | `implementation / medium` | `plan-exec` | Применяет уже арбитрированные правки, обновления документации и синхронизацию контрактов. |
| **Adversarial Reviewer (Parallel Lenses)** | `frontier / high` *(на линзу)* | automated | Read-only ревью параллельными линзами под тип артефакта (*Spec & Scope Fidelity*, *Canon/Schema/Security Consistency*, *Evidence Discipline*). Вывод: `Blocker / Major / Minor / Nit`. |
| **Adversarial Verifier (Anti-False-Positive)** | `implementation / high` | automated | Пытается **опровергнуть** каждый `Blocker`/`Major` по первичным файлам до запуска раунда правок (`isReal: true/false`). Радикально режет ложный шум и лишние циклы. |
| **Fixer** | как у Executor | automated (`≤2` раунда) | Исправляет **только** верифицированные `Blocker`/`Major`; `Minor`/`Nit` уходят в `Pending`. Незакрытый `Blocker` после 2 раунда → стоп на владельца. |
| **Close Agent** | `implementation / low` | automated | Обновляет статус задачи, Phase Status Board, Update Log (`≤300` символов), перезаписывает `handoff.md`, запускает линтер плана, коммитит. |
| **Phase GREEN Auditor** | `frontier / xhigh` *(fresh ctx)* | automated | Независимый аудит всей закрытой фазы в чистом контексте: перепрогоняет проверки/тесты, ловит no-op, дрейф скоупа и потерянные вопросы. `RED` → 1 раунд фиксов → повторный аудит. |

```mermaid
flowchart TD
    EXEC["Implementer / Architect (1 Bounded Slice)"] --> LENSES["Parallel Review Lenses (Read-Only)"]
    LENSES --> VER["Adversarial Verifier (Disprove Blocker/Major)"]
    VER -- "isReal = false (All)" --> CLOSE["Close Agent (Board + Handoff + Lint)"]
    VER -- "isReal = true" --> FIX["Fixer (Verified Blocker/Major Only, max 2 rounds)"]
    FIX --> CHECK{"Verified Blocker left after Round 2?"}
    CHECK -- "Yes" --> STOP["HARD STOP -> Owner Escalation"]
    CHECK -- "No" --> CLOSE
    CLOSE --> PHASE{"Last task in Phase?"}
    PHASE -- "No" --> NEXT["Next DAG Frontier Task"]
    PHASE -- "Yes" --> AUDIT["Phase GREEN Auditor (Fresh Context)"]
    AUDIT -- "GREEN" --> DONE["Phase Closed"]
    AUDIT -- "RED" --> PFIX["1 Phase Fix Round -> Re-Audit"]
    PFIX -- "Still RED" --> STOP
```

### 5.4 Автоматические гейты, стоп-условия и анти-паттерны JSON-эпохи

- **Исполняемые инвариант-чекеры (`workflows/check-*.py`):** лёгкие Python-скрипты валидации структуры и контрактов плана + собственные unit-тесты (`test_*.py`) для самих чекеров.
- **Byte-Bound Approval Gates:** утверждение критических схем/контрактов привязано к точной паре `version + SHA-256`; любая правка требует версионированной дельты.
- **5 триггеров жёсткой остановки (Hard Stop):**
  1. Кардинальная эскалация по `D6` (`tenant-isolation`, `money/billing`, `load-bearing arch`, нарушение канона).
  2. Неустранённый верифицированный `Blocker` после 2 раундов ревью.
  3. Вердикт `RED` от `Phase GREEN Auditor` после раунда исправлений.
  4. Отсутствие обязательного `owner_gate`-утверждения.
  5. Исчерпание бюджета токенов/задач (чистая возобновляемая пауза через `handoff.md`).
- **Что запрещено переносить из JSON-эпохи `FLEX-2`:** подписанные монолитные `bundles/*.json`, единый 350 КБ JSON-файл схемы, мегабайтные context packs (`1.94 MB`) и десятки заглушек `findings-P9.x-downstream-*`.

---

## 6. Стратегическая матрица классификации: Carry Forward / Modernize / Drop or Defer

> **Якорь целевого видения:** AI-native модульный **Цифровой офис + CRM**, 2-уровневый тенантинг (Account DB + логическая оргструктура/Workspaces), экосистема пакетов `~/projects/packages/*` (**CoreX, Azguard, Tenant, Chatom, Vaulter\*, AgentHub, Commerz, Billium, SocKit, Tariffler**) + **закалённое ядро Edufy**, строго **Backend/API-first** MVP.

### 6.1 Carry Forward (Доменные модели, инварианты и инженерная дисциплина)

| Модуль / Решение | Ссылка `FLEX-2` | Почему переносим и как встраивается в новый FlexCRM |
|---|---|---|
| **2-Level Multi-Tenancy + Shared Account DB для отраслевых решений** | `D1`, `D37`, `D39`, `B-11` | Структурный фундамент: физическая DB-per-account (изоляция аккаунта) + `wsp_workspaces` (`ltree`) внутри аккаунта + независимые отраслевые runtime-приложения на той же БД аккаунта без репликации. |
| **Кросс-БД инварианты идентичности (`Н1–Н4`) и нулевая саморегистрация в CRM** | `D23`, `D40`, `B-34` | `identity_id` как единственный кросс-БД ключ, 🔴 запрет авто-merge по телефону/email, не-уникальный телефон, внешний провижининг (`flex1.ru`) + IdP-проекция (cloud) / Fortify setup (boxed). Исключает критические баги безопасности и мульти-CRM. |
| **4-слойная доктрина пакетов и запрет `app/Modules/**`** | `D29`, `D33`, `B-38`, `C-07` | Чёткая стратификация `L0/L1` (платформа/примитивы) → `L2` (тематические модули Flex) → `L3` (продуктовые path-пакеты `packages/flexcrm/*`) → кросс-экосистемные пакеты. Единая анатомия модулей, отсутствие теневого дерева `app/Modules`. |
| **Ядро CRM (Companies, Contacts, M2M, Leads, Deals, Items, Pipelines, Stage History, Relations, Timeline, Activities, Doc Templates, Inbox Routing)** | `B-13`, `B-24`, `P15–P19` | Проверенная аудитом модель CRM: опциональный `crm.lead_mode`, РФ-реквизиты (не-уникальные INN/KPP/OGRN), снапшоты позиций сделки, `crm_relations`, partition-ready `crm_tml` + multi-target `crm_tml_targets` + инвариант `TimelineWriter`, маршрутизация `crm_conversations`, витрины прогноза и rotten-сделок. |
| **Модель задач и коллаборации (Projects, Stages, Sprints, Co-assignees, Checklists, Templates, Recurrence, Dependency DAG, Timers, Daily KPI)** | `B-13`, `B-27`, `P12`, `P14` | Полноценный таск-движок цифрового офиса со строгими инвариантами: ациклический DAG, сдача/закрытие и KPI только по `assignee_id`, instance-first повторы, scoped form options. |
| **Домен календаря и бронирования ресурсов** | `B-29` | Опорный модуль цифрового офиса: личные/групповые/workspace-календари, ACL-шаринг, RFC 5545 master+overrides + DST wall-clock, `EXCLUDE USING gist` анти-double-booking, booking links, `MeetingPairService` (атомарная пара встреча↔активность), CalDAV (`sabre/dav`). |
| **Учёт рабочего времени (RU ТК РФ / Т-13 Compliance)** | `B-36`, `P7` | Сильный РФ-дифференциатор: FSM рабочего дня, 4 типа графиков, 16ч wakeup auto-close, 72ч grace-окно правок, `EXCLUDE USING gist` отсутствий, экспорт Т-13, инварианты анти-слежки и opt-in гео/ЛНА. |
| **Process Studio & Smart Processes (Динамические сущности + Saved Views)** | `B-31`, `D27` | Ядро гибкости («Flex»CRM): визард создания `cst_<slug>` + воронки + динамические права + `sys_saved_views` + prompt-to-workflow draft + библиотека шаблонов без авто-публикации. |
| **Домен маркетинга (Consent-first Email-кампании и Multi-Touch атрибуция)** | `B-30`, `D22`, `D27` | Чистый post-MVP/Pro модуль: сегменты, снапшот-кампании, жёсткие инварианты consent/suppression (атомарный suppress+revoke, POST-only RFC 8058, реактивный auto-block), атрибуция через `cf_*`, OSS-пакет с edition-гейтированием. |
| **AI-native безопасность и контракт MCP-инструментов (Dual-Narrowing Authz, `ConfirmationGate`, `at1:` Dedupe, 152-ФЗ PII Masking)** | `B-32`, `S3`, `S4`, `S5` | Эталонное AI-native управление: каталог `module.verb_noun` по всем доменам, пересечение `роль ∩ allowlist ∩ impersonation`, HITL = capability тулзы (без `ai.*` обхода), 2-фазное подтверждение + JCS-идемпотентность, маскирование ПДн внутри БД. *(Сам рантайм переезжает в `AgentHub` — см. §6.2.)* |
| **Все 50 Safety-инвариантов, `TimelineWriter`, единый `WakeupDriver` и DB-стандарты** | `S1`, `S2`, `S5`, `DB-01..15` | App-generated UUIDv7 PK, деньги `bigint+currency` (`brick/money`), partition-ready append-only таблицы, ленивые расширения PG, `StateMachine::fire` как единственный мутатор статуса, 0 root-запросов в hot path, запрет ODbL гео-данных. |
| **Строгий Backend-Only фокус, Byte-Bound Schema Gates и операционные гарды** | `D38`, `D49`, `D50`, `D51`, `P11.2 PM` | API-first OpenAPI контракты, тесты на реальных аккаунт-БД, квитанции холодной установки, preflight-гард деструктивных DB-команд, circuit breaker ревью, `D6` interrupt policy и Markdown-процесс `Routing / Lenses / Verifier / Phase GREEN Audit`. |

### 6.2 Modernize / Replace (Замена на пакеты экосистемы Axioma или закалённое ядро Edufy)

| Планируемый модуль / DIY-спека `FLEX-2` | Легаси-подход в `FLEX-2` | Замена / Модернизация | Заметки по миграции |
|---|---|---|---|
| **Multi-DB Tenancy & Provisioning (`corex/tenancy`, `B-11`, `B-33`, `D12`)** | Кастомная обёртка над нестабильным `stancl/tenancy` v4 (`dev-master` + fork mirror) | **`Tenant`** (`~/projects/packages/tenant`) + **`axiomasoft/corex-tenancy`** + **закалённое ядро Edufy** | Снимает риск цепочки поставок `stancl/tenancy` v4 (`A1`/`A2`). Сохраняем семантику 2-level account-DB + `wsp_workspaces` (`ltree`), `TenantStorage::disk()` и инварианты `Н1–Н4` поверх пакета `Tenant`. |
| **Core-примитивы, модули, транспорт/API, Workflow, Wakeup, Custom Fields, Transfer, Recurrence, Intl, Search, Webhooks, Tools (`B-10`, `B-12`, `B-15`, `B-18`, `B-35`)** | Планировались отдельные новые репо `flex/workflow`, `flex/attributes`, `flex/import-export`, `corex/api`, `corex/rrule`, `corex/intl` и др. | **Текущая линейка пакетов `CoreX`** (`core`, `operations`, `workflow`, `wakeup`, `custom-fields`, `transfer`, `recurrence`, `intl`, `search*`, `webhooks`, `tools`, `tasks`, `tasks-workflow`, `panels`, `media`, `notifications`) | Подтверждено `D51` (22 пакета уже существуют). Потребление строго через публичные `Api`/`Spi` (`CoreX\Invocation`, schema registry, module lifecycle). Остаточные дефекты `RDY-02/04/05/08` ведутся как отдельные правки продюсера. |
| **Auth / RBAC / Role Matrix / Scopes (`corex/auth`, `aut_*`, `B-11`, `S4`)** | Кастомный оверлей `corex/auth` + ранний мост AzGuard + ручная настройка Fortify | **`Azguard`** (`~/projects/packages/azguard`) + `corex-access` / `corex-access-azguard` + **закалённое auth/Sanctum/Fortify ядро Edufy** | Забираем проверенный security/auth/session базис Edufy и актуальный RBAC/scope/direct-grant движок `Azguard`; сохраняем матрицу прав, скоуп `member_of_group` и 4-слойное пересечение агентов из `FLEX-2`. |
| **AI Agent Runtime, Threads, Turns, Tool Calls, RAG, Budgets (`corex/ai`, `ai_*`, `B-32`)** | Написание `corex/ai` с нуля (14 таблиц `ai_*`, кастомный AgentRuntime/RAG/confirm gate) | **`AgentHub`** (`~/projects/packages/agenthub`) + `corex-tools` / `corex-operations` | **Ключевой выигрыш модернизации:** замена DIY-движка агентов/тредов/RAG/бюджетов на `AgentHub`. Каталог ~90+ MCP-тулз, dual-narrowing права, HITL = capability, `at1:` идемпотентность и 152-ФЗ PII-маскирование переносятся как требования интеграции и политик `AgentHub`. |
| **Реалтайм-чат, Inbox-сообщения и каналы (`cht_*`, `B-16`)** | Бумажная схема `cht_*` + ручная интеграция | **`Chatom`** (`~/projects/packages/chatom`, таблицы `chatom_*`) | Уже решено в `DB-07`. `Chatom` закрывает корпоративный мессенджер и контекстные чаты; `crm_conversations` остаётся тонким слоем CRM-маршрутизации и конверсии в лид. |
| **Файлы, диск и версионный документооборот (`vlt_*`, `med_*`, `B-16`)** | Бумажные таблицы `vlt_*`/`med_*` + кастомная файловая абстракция | **`Vaulter*`** (`~/projects/packages/vaulter*`, таблицы `v_*`) + Laravel MediaLibrary (простые вложения) | Уже решено в `DB-07`/`DB-08`. Сохраняем единый контракт изоляции хранилища `TenantStorage::disk()` (local + RU S3, без MinIO). |
| **Социальный контур / Корпоративная лента и группы (`flex/social`, `soc_*`, `B-28`)** | Написание `flex/social` (10 таблиц `soc_*`) с нуля | **`SocKit`** (`~/projects/packages/sockit`) | `SocKit` выступает базовым движком ленты/постов/реакций/упоминаний/опросов/групп/подтверждений; требования `B-28` (`requires_ack`, анонимность опроса `#5`, `member_of_group`, привязка к проектам и календарям) передаются как AC или тонкий адаптер. |
| **Биллинг, подписки и учёт потребления (`corex/billing`, `root_subscriptions`, `root_usage_snapshots`)** | Самописный `corex/billing` внутри Root DB | **`Billium`** (`~/projects/packages/billium`) | Замена DIY-биллинга и реестра подписок на `Billium`; стыковка через триггер провижининга по факту оплаты (`D40`). |
| **Тарифы, Edition Gating и квоты (`root_plans`, `root_plans.limits`, `licensed_features`, `D22`, `S5`)** | Кастомный `root_plans.limits` jsonb + ручные матрицы `B-22`/`B-24` | **`Tariffler`** (`~/projects/packages/tariffler`) | Прямой маппинг всех 23 квот `FLEX-2` (классы A/C) и тиров `base/standard/pro/enterprise` (`mkg`, `att.core`, `intl.multicurrency`, Process Studio и др.) в центральное ядро `Tariffler`. |
| **Коммерция / Каталог / Заказы (`com_*`, `B-14`, `P6.19`)** | ~50 таблиц `com_*` внутри FlexCRM или будущего FlexStore | **`Commerz`** (`~/projects/packages/commerz`) | Замена DIY-коммерции на `Commerz`; `crm_deal_items.product_ref` остаётся чистой логической ссылкой со снапшотом цены/названия, а коммерческие метрики опционально питают `crm_account_health`. |
| **Бутстрап хост-приложения, CI, Docker, тесты и security-гейты (`P9–P13`)** | Инкрементальная сборка с нуля с болезненными ошибками (`P11.2` постмортем) | **Закалённое ядро Edufy** | Переиспользование готового Laravel/PostgreSQL/Docker/CI/Auth/PHPStan/Pint/security-gate фундамента вместо повторения `P9–P11`. |

### 6.3 Drop / Out of Scope for Backend MVP (Отбрасываем или откладываем)

| Элемент / Допущение в `FLEX-2` | Ссылка `FLEX-2` | Причина отказа / переноса |
|---|---|---|
| **Все Frontend / UI / Design задачи** (Inertia 3+Vue, Filament 5, Nuxt 3 + Naive UI оболочки, экраны Tasks/CRM, визуальный редактор `@vue-flow/core`, `corex/ui-kit`) | `D8`, `D30`, `D37`, `B-37`, `P10.2–P10.4`, `P11.3`, `P12.3`, `P14.2` UI, `Q89` | Прямо противоречит мандату Backend/API-first (`D49` + новый бриф). В MVP остаётся только OpenAPI-контракт и минимальная проверка auth/health; ноль UI-разработки. |
| **Монолитный JSON-план / подписанные бандлы / 350 КБ единая схема / заглушки downstream-пропагации** | `bundles/*.json`, `findings-P9.x-downstream-*`, `schema-DATABASE_SCHEMA.json` | Породили контекст-паки на 1.94 MB и каскадную поломку SHA-256 хешей при каждой правке. Заменяются модульным Markdown-планом, доменно-разделёнными спеками и лёгкими валидаторами. |
| **Исторический скаффолдинг `P0–P17` и устаревшие сентябрьские пин-чекеры CoreX** | `P0–P17`, `check-crm-install-gates.py`, `check-crm-backend-plan.py`, пины `0.3.2-alpha` | Историческая археология; полностью вытеснена чистой архитектурой поверх актуальных пакетов и ядра Edufy. |
| **Полноценный SaaS Fleet Control-Plane и автономный центральный IdP** (`root_*` шардирование, ACME TLS fleet, cell mover, `FLEXID`) | `P6.25`, `P6.26`, `B-33` cloud fleet | Сохраняем **чистые контракты и границы** (Account DB isolation, логический `identity_id`, внешний хук провижининга из `flex1.ru`, запрет локальной саморегистрации), чтобы cloud подключался без переделок, но не строим мультикластерный fleet ops и IdP в Backend MVP. |
| **Отраслевая бизнес-логика и вертикальные таблицы** (`cns_*` дневники стройки, процессы ЖКХ, пресеты `vrt_*`) | `D38`, `D39`, `P10.5`, `B-24` | Точка модульного расширения доказывается тонким хуком/пакетным швом; конкретная отраслевая логика уходит в post-MVP. |
| **Отложенные non-MVP модули и периметр Wave 3** | `P1.7`/`R-30`, `§113` | Вне MVP: полноценный IMAP/SMTP-клиент, HR-контур, Whiteboard, Duplicate Merge Master, 1С/CommerceML/склад (`ie_sync_*`), внешний маркетплейс (`mkt_*`), поиск сотрудников по Root DB (`§E`/`D10`), свой MTA (`Q20`), миграторы БП Bitrix24/amoCRM (`ie_bp_*`), FlexCMS (`cms_*`), FlexStore, Enterprise Account Health CSM (`crm_account_health`), Passkeys, БД-графы состояний (`stc_*`). |
| **Легаси-стратегия форка `stancl/tenancy` v4 и воркэраунды пинов PHP 8.3/8.4** | `D12`, `A1`/`A2`, `OQ-5` | Устарело после замены на собственный пакет `Tenant` и актуальный стек PHP/Laravel из ядра Edufy. |

### 6.4 Итоговые инженерные ориентиры для нового Markdown-плана FlexCRM

1. **Zero Domain Loss:** вся проверенная бизнес-логика `FLEX-2` (2-уровневый тенантинг, Shared Account DB, `Н1–Н4`, Core CRM + Leads/Deals/Timeline/Inbox, Tasks + Collab, Calendar + GIST Booking, Attendance ТК РФ/Т-13, Smart Processes/Studio, Consent-first Marketing, ~90+ MCP-инструментов, 50 safety-инвариантов) сохранена и чисто отделена от исторического долга реализации.
2. **Ускорение за счёт экосистемы пакетов (60–70% кода):** опора на существующие пакеты Axioma (`CoreX`, `Azguard`, `Tenant`, `Chatom`, `Vaulter*`, `AgentHub`, `Commerz`, `Billium`, `SocKit`, `Tariffler`) + закалённое ядро Edufy снимает основной объём платформенного строительства, в котором буксовали фазы `P6.3–P6.16` и `P9–P18`.
3. **Проверенный процесс планирования и контроля качества:** в новый Markdown-план переносятся 5-осевая `Aspect-Slice Verification`, явная `Routing Table` с `Parallel Review Lenses` + `Adversarial Verifier` (анти-false-positive, `≤2` раунда правок) + `Phase GREEN Auditor` в чистом контексте, политика `D6`, preflight-гард деструктивных DB-команд и лёгкие Python-чекеры инвариантов без хрупких JSON-бандлов.
