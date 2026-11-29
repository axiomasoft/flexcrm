# Консолидированный технический аудит экосистемы пакетов Axioma для FlexCRM

> **Назначение документа:** Единый авторитетный инженерный справочник по всем **19 экосистемным репозиториям** Axioma (**18 физически существующих локальных пакетов + 1 проектируемый standalone-пакет `controllm`** из Edufy `plan/packs-int/specs/03-controllm-standalone-package.md`).  
> **Ключевое уточнение состава:** `agenthub` и `agentools` — это **две разные независимые системы** (а не переименование одного пакета), поэтому полный аудит охватывает 19 репозиториев.  
> **Источники верификации:** Прямой аудит исходного кода, `composer.json`, миграций, SPI-контрактов и тестовых наборов в `/home/vostrikov/projects/packages/*`, `/home/vostrikov/projects/edufy/.private/agentools-platform` и `/home/vostrikov/projects/edufy/plan/packs-int/`.

---

## 1. Сводная матрица совместимости и готовности (19 пакетов)

| # | Пакет / Репозиторий | PHP | Laravel | PostgreSQL | Packman | Node / Rust / Python / Dart | Модель Tenancy | Таблицы (всего / префикс) | Зрелость (факт) | Роль в FlexCRM |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | **`packman`** (`8 pkgs`) | `^8.4` | `^12.0 \| ^13.0` (`core` — pure PHP) | PG для `modules`; PG+SQLite для `panels` | `v0.1.2` (эталон) | Python (release script) | Scope-нейтральный (`Central \| Tenant \| Dedicated`) | **5** (`mod_*`: 3, `sys_saved_view*`: 2; префикс `pmn_`) | **Production-ready** (90 test files, 536 src, 16 gates) | Единый каркас модульности, схем, плагинов, панелей, RFC 9457, CI-гейтов |
| 2 | **`tenant`** (`4 pkgs`) | `>=8.4 <8.6` | `^12.0 \|\| ^13.0` (`core` — pure PHP) | PG 16+ для `postgres` (`ext-sodium`, `pg_dump`) | `^0.1` (`packman`, `-schema`, `-panels`) | — | L1: `laravel-pg-database` (DB-per-tenant) или `laravel-scoped`; L2 через `ExtensionRef` + `Facility`; **нет RLS** | **8** central `tenant_pg_*` (7 мигр.) + `public.tenant_binding` в каждой тенантной БД | **Pre-1.0 (`1.0.x-dev`)** (163 test files, 193 src, FPM-only) | Изоляция L1 (DB-per-account) + провижининг из `flex1.ru` + `ExtensionRef` шов для L2 |
| 3 | **`azguard`** (`5 pkgs`) | `>=8.4 <8.6` (`^8.4` subpkgs) | **`^13.0` ONLY** (+ Filament `^5.8.4`) | PG 18, MySQL 9.7, SQLite | `packman`, `-panels`, `-plugins`, `-schema` | — | 2-tier flat `(TenantRef, AssignmentScopeRef)`; `TenantPolicy::required()` | **7** (`azg_*`) | **High (`2.0.x-dev`)** (506 test files, 542 src, 98% type / 85% line cov) | Базовый движок fail-closed авторизации + SQL `visibleTo()`; требует расширений под динамические/переключаемые роли и иерархические ACL |
| 4 | **`corex`** (`22 pkgs + flex/crm`) | `>=8.4 <8.6` (`^8.4` subpkgs) | **`^13.0` ONLY** | **PG 16+ mandatory** (`ltree`, BRIN, `NULLS NOT DISTINCT`) | `packman`, `-schema`, `-modules`, `-panels` | — | Свой `corex-tenancy` (19 `root_*` + 7 tenant) + `TenantContext`/`DataScope` | **14** (L1: 11 `sys_*` + 3 control) + **86** (L2) + **12** (`flex/crm`) = **112** | **Mixed (`2.0.x-dev`)** (367 test files; `flex/crm` — `experimental`) | **Cherry-pick ONLY:** паттерны L1 ядра + `corex-operations`/`corex-tools` (REST+MCP); пропустить тяжёлые L2-модули (`corex-access`, `corex-tenancy`, `flex/crm` и др.) |
| 5 | **`tariffler`** (`4 pkgs`) | `>=8.4 <8.6` | `^13.0` | **PG 16+** (`btree_gist` mandatory; без MySQL/SQLite) | `^0.1.2` (`packman`, `-plugins`) | — | Shared central PG DB, изоляция `space_id uuid` + составные FK `(space_id, id)` | **29** (`trf_*`: `core` 10, `sponsorship` 1, `quotas` 18) | **Active WIP** (E1–E4.4, E7.2 готовы в ветках; `E7.1` WIP; `main` отстаёт) | Центральное ядро тарифов, гейтинга модулей/API, слотов вертикальных приложений, seats, storage gauge, AI-квот и overage outbox |
| 6 | **`billium`** (`4 pkgs / 8 mods`) | **`^8.6` ONLY** | `^13.0` | **`>=19` ONLY** (`4eec488`, `ATTR_DISABLE_PREPARES`) | `^0.1.1` (`packman`, `-plugins`, `-schema`) | Dart (`contracts-dart`) | Shared DB, `(installation_ref, seller_ref, environment)` + `SET LOCAL` RLS GUCs (0 `tenant_id`) | **151** (`billium_*`, 29 мигр.; **152** после PR-2) | **Pre-`v0.1.0` RC** (spec `2026-12` с `token`; без реальных PSP/54-ФЗ драйверов) | Центральный AR-биллинг `flex1.ru`, рейтингование overage, расписания, юридические документы, PSP/54-ФЗ, экспорт в `aifina` (`AccountingMapper`) |
| 7 | **`commerz`** (`10+2 pkgs`) | `>=8.4 <8.7` | `^13.0` | **PG 16+** (CI PG 16 & 19; `btree_gist`) | `^0.1.1` (`packman`, `-plugins`, `-schema`, `-panels`) | — | **Ноль `tenant_id`** (ADR D6); DB/connection-per-tenant (`SchemaScope: central\|tenant\|dedicated`) | **113** (`cmz_*` + `cmz_order_number_seq`) | **`v0.1.0` + D39–D46** (316 test files, PG concurrency stress) | 1) В тенантной БД: CRM-каталог, прайсы, КП (`B2bQuotes`), заказы, клиентский портал; 2) На `flex1.ru`: витрина/чекаут тарифов и маркетплейс аддонов |
| 8 | **`controllm`** (`4 pkgs`, *new repo*) | **`^8.6`** | `^13.0` (`contracts` — pure PHP) | **PG 19** (`btree_gist`, `BEFORE UPDATE` FSM trigger) | `0.1.2` (`packman`, `-plugins`, `-schema`) | — | Account/space-scoped через `cllm_policy_accounts` и `controllm-tariffler` | Проектируется (`cllm_*`: rate cards, metering ledger, intents, policy accounts) | **Spec Frozen** (Edufy `packs-int/specs/03`, реализация в Edufy Phase 2) | Тарифные карты ИИ (Ed25519), нормализация LLM/Audio/OCR, dual BCMath COGS/кредиты, clamping, 15-state ledger, мост в `Tariffler` |
| 9 | **`vaulter`** (`7+1 PHP + Vue`) | `>=8.4 <8.6` | `^13.0` (+ Filament `^5.0`) | PG 18.7/19.0 primary (MySQL 9.7, SQLite) | `^0.1` (`packman`, `-plugins`, `-schema`) | Node `>=26.13.1` (`@vaulter/vue`) | `TenantResolver` + optional PG RLS (`vaulter.tenant_id`) | **33** (`v_*`; 31 без webhooks) | **High / Production candidate** | Файловое хранилище, CAS, XChaCha20-Poly1305 шифрование, ClamAV `>=1.5.5`, папки, версионность, ACL/шаринг, документы |
| 10 | **`vaulter-collaboration`** | `>=8.4 <8.6` | `^13.0` | PG 18.7/19.0 primary (MySQL, SQLite) | `^0.1` | Node `>=26.13.1` (`@vaulter/collaboration-hub`, `vue-collaboration`) | JWT + `tenant`/`drive_id` room namespace; **UUID-баг в 8 файлах** | **6** (`v_collaboration_*`) | **High** (требует фикс UUID-бага) | Real-time CRDT (Hocuspocus v4 / Yjs) совместное редактирование документов (в т.ч. `strict_profile` для Человек + ИИ) |
| 11 | **`vaulter-sheets`** | `>=8.4 <8.6` | `^13.0` | PG 18/19 primary (SQLite tests) | `^0.1` | Node `>=26.13.1` (Univer OSS 1.5.2, 4 npm pkgs) | Наследует Vaulter; **UUID-баг в 8 файлах** | **11** (`v_sheets_*`, 7 projection tables без билдера) | **High** (требует фикс UUID + projector) | Встроенные Excel-таблицы (формулы, XLSX/CSV импорт/экспорт, опциональный realtime `:3101`) |
| 12 | **`vaulter-editor-pro`** (`2 PHP`) | `>=8.4 <8.6` | `^13.0` | PG 18.7/19.0 (MySQL, SQLite) | `^0.1` | Node `>=26.13.1` (CLI `packages/docx/dist/cli.js` в PHP worker!) | Наследует Vaulter; **баг null-tenant в `ExchangeOperations`** | **6** (`v_document_*`: `review` 4, `exchange` 2) | **High (DOCX-only)** (нет PDF/шаблонов) | История/diff версий, range-комментарии, tracked changes, двусторонний DOCX-обмен |
| 13 | **`vaulter-ai`** (`6 PHP + Vue + Py`) | `>=8.4 <8.6` | `^13.0` | PG 18/19 primary (SQLite tests) | `^0.1` | Node `>=26.13.1` (`@vaulter/ai-vue`), Python client | `CallContextResolver` + `v_ai_*` `tenant_id` (`varchar`; у `v_ai_dispatches` нет `tenant_id`!) | **20** (`v_ai_*`) | **High** (узкий набор команд, нет MCP/RAG) | Безопасный Office SDK v1 (`search/read/prepare/approve/commit`) для ИИ-правок в документах и таблицах |
| 14 | **`chatom`** (`7+1 PHP + 6 npm`) | `8.4–8.5` | `^13.0` | PG 18 primary, MySQL 9.7, SQLite dev | `0.1.1` (`packman`, `-panels`, `-plugins`, `-schema`) | Node `>=26` (TS/Vue/React/Widget) | `TenantContext` изолирует кэш/WS/очереди; **не добавляет `tenant_id` в SQL** (рассчитан на DB-per-tenant) | **36** (`chatom_*`: 15 core + 1 att + 2 wh + 2 poll + 16 forum) | **Production-ready RC/1.0 (MIT)** (5,382 tests, 90.17% line / 99.93% type) | Корпоративный мессенджер (DM, каналы, треды, упоминания, реакции, голос) + контекстные обсуждения сущностей через Spaces |
| 15 | **`sockit`** (`5 PHP`, headless) | `8.4` | `^13.0` | **PG 16+ required** (mutations/outbox) | `0.1.2` (`packman`, `-plugins`, `-schema`) | — (zero HTTP/UI) | `TenantResolver` + per-panel таблицы (`installation`, `panel`, `surface`) | **10** на панель (`<prefix>*`: 4 kernel + 2 groups + 2 posts + 2 reactions) | **Pre-1.0 Alpha (`0.1.x-dev`)** (406 test files; P6–P9 не закрыты) | Headless-движок ленты новостей компании, объявлений, групп и реакций (либо временно заменить на Chatom до закрытия P6–P9) |
| 16 | **`agenthub`** (`7 Rust crates`) | N/A | N/A (HTTP/SSE/MCP microservice) | **PG 17** (`sqlx`) | None | **Rust** (Ed. 2024, `rustc 1.99.1`), Axum 0.8, `bwrap` | `TenantPrincipal` (API-ключи `sk-agenthub-*` + scopes) | **15** (`migrations/0001..0005`) | **Working Service `v0.1.0` (Apache-2.0)** (S1–S20 E2E) | Внешний пул CLI/HTTP LLM-провайдеров (Grok/Codex/Agy/Claude/Gemini + OpenAI fallback), песочница для анализа Excel/XML/PDF/смет (421/пр) |
| 17 | **`agentools`** (`6 PHP + 2 Dart`, `.private`) | `>=8.3` | **`^12.0`** *(блокер L13!)* | **PG required** для prod-хранилищ | None | Dart (`agentools_mcp_dart` — **MCP только на Dart!**) | `ExecutionContext` + `HostAuthorization` + `BoundaryGuard` + `DisclosurePolicy` | **33** core + **8** subsystem schemas + **4** Laravel defs | **Private Candidate (L3 spec `2026-09`)** (758 PHP files) | Внутренний AI Agent Runtime: `ToolPort`, 2-шаговый `ConfirmationService`, идемпотентные действия, бюджеты, защита от утечек, мост в Chatom |
| 18 | **`knowkit`** (`11 PHP + Py`) | `>=8.3` (`chatom`/`agentools-bridge` `>=8.4`) | **`knowkit/laravel` `^12.0`** *(блокер!)* vs `chatom` `^13.0` | **PG 16/17/18** (+ optional `pgvector`) | None | **Python 3.12** (offline Docling + Tesseract worker) | Multi-tenant KBs + `catalog_mounts` (cross-tenant RO mounts) | **64** (49 meta + 7 graph + 6 pgvector + 2 answer) | **Hardened Core / Pre-release** (429 test files; capacity qual negative) | Иммутабельный RAG с верифицированными цитатами (R0/R1/R2 + lexical + `pgvector`), Docling OCR + **готовый stateless PHP MCP `2026-03-26` сервер (`knowkit/mcp-bridge`)** |
| 19 | **`proxyma`** (`2 PHP`) | `^8.4` (qual 8.4) | `^13.0` (+ Filament `^5.0`) | **PG 17** mandatory sole authority | `0.1.1` / `0.1.2` (смешано) | — (`ext-curl`, `ext-openssl`) | `tenant_key` + составные FK на всех таблицах | **32** (`pxm_*`, 15 мигр.) | **Alpha `0.1` / `1.0.x-dev`** (386 core + 22 Filament files) | Управляемый исходящий HTTP/proxy egress (GCRA-квоты, circuit breakers, SSRF/IP pinning, Joint Claim с биллингом) для внешних API/ERP/телефонии; **НЕ для SSE LLM** |

### Архитектурная карта распределения пакетов по контурам FlexCRM

```mermaid
flowchart TB
    subgraph CP["Central Control Plane (flex1.ru — Central PG 19, multi-schema)"]
        PM_CP["packman 0.1.2 (Spine / Gates)"]
        TN_PG["tenant-postgres (DB Provisioning Catalog)"]
        TRF["tariffler (Plans, Vertical Slots, Seats, Quotas)"]
        CLLM["controllm (AI Rate Cards, Dual Valuation, 15-state Ledger)"]
        BIL["billium (AR Ledger, Rating, Schedule, Docs, PSP, 54-FZ)"]
        CMZ_CP["commerz core+pricing+promo+sales (SaaS Checkout / Marketplace)"]
        AIF["Future: AiFina GL (via Billium AccountingMapper)"]
        TRF -->|"BillableFeed -> usage.fact.v2"| BIL
        CLLM -->|"controllm-tariffler"| TRF
        CMZ_CP -->|"embedded-commerz / payment.execute.v1"| BIL
        BIL -->|"AccountingMapper (5 fact kinds)"| AIF
    end

    subgraph TDB["Tenant Dedicated DB (FlexCRM Account — PG 19, DB-per-tenant + L2 RLS)"]
        TN_RT["tenant + tenant-laravel (L1 DB Switch + L2 ExtensionRef/Facility)"]
        AZG["azguard + FlexCRM Dynamic Roles & Hierarchical ACL"]
        CX["Cherry-picked: corex L1 patterns + corex-operations/tools"]
        CMZ_T["commerz (Catalog, Pricing, Sales, B2bQuotes, Inventory)"]
        VLT["vaulter + collaboration + sheets + editor-pro + vaulter-ai"]
        CHT["chatom (Messenger + Entity Spaces) + sockit (Company Feed)"]
        AGT["agentools (ToolPort + 2-step Confirmation + Budgets)"]
        MCP["knowkit/mcp-bridge (Stateless PHP MCP 2026-03-26 Server)"]
        KK["knowkit (Immutable RAG, pgvector, Citations)"]
        PXM["proxyma (Governed External API / ERP / Paid Egress)"]
        TN_RT --> AZG
        TN_RT --> VLT
        TN_RT --> CHT
        TN_RT --> CMZ_T
        MCP -->|"Boundary-free schemas"| AGT
        AGT --> VLT
        AGT --> CHT
        AGT --> KK
    end

    subgraph SIDECARS["External Runtime Sidecars & Workers"]
        HUB["vaulter-collaboration-hub (Node 26 :1234/:1235)"]
        SH_RT["vaulter-sheets-runtime (Node 26 :3100) + realtime (:3101)"]
        DOCX["editor-pro-docx CLI (Node 26 inside PHP Worker)"]
        CLAM["clamd (>=1.5.5)"]
        REV["Laravel Reverb (WS :8081)"]
        AGHUB["agenthub (Rust + PG 17 + bwrap LLM/Ingest Sidecar)"]
        KKPY["knowkit-worker (Python 3.12 Docling + Tesseract)"]
    end

    VLT --> HUB
    VLT --> SH_RT
    VLT --> DOCX
    VLT --> CLAM
    CHT --> REV
    AGT --> AGHUB
    KK --> KKPY
```

---

## 2. Критичные межпакетные конфликты версий и блокеры (Phase 0 Alignment)

Ниже перечислены все жёсткие технические блокеры, которые **обязательно** должны быть устранены на Фазе 0 до сборки единого `composer.lock` FlexCRM.

### Блокер 1: Жёсткий конфликт версий PHP (`>=8.4 <8.6` vs `^8.6`)
- **Суть конфликта:** `billium` (`4eec488`) и проектируемый `controllm` требуют **`php: ^8.6`**. В то же время 11 репозиториев жёстко блокируют PHP 8.6 верхним порогом `<8.6` или квалифицированы под 8.4–8.5:
  - `>=8.4 <8.6`: `tenant`, `azguard`, `corex`, `tariffler`, `vaulter`, `vaulter-collaboration`, `vaulter-sheets`, `vaulter-editor-pro`, `vaulter-ai`.
  - `8.4–8.5` / `8.4`: `chatom`, `sockit`, `proxyma` (квалифицирован строго на 8.4 + PG 17).
  - Уже совместимы с PHP 8.6: `commerz` (`>=8.4 <8.7`), `packman` (`^8.4`).
- **Следствие:** `tariffler` (`<8.6`) и `billium` (`^8.6`) **физически не устанавливаются в один `composer.lock`**.
- **Решение (Phase 0):**
  1. **Единый целевой рантайм:** PHP **`8.6`** + расширение всех общих пакетов Axioma до `>=8.4 <8.7` с прогоном CI на PHP 8.6 + PG 19 (полностью совпадает с Edufy `P0.4`).
  2. **Запасной вариант (если вынести биллинг):** развернуть `billium` в режиме `remote-billium` (отдельный HTTP-микросервис на PHP 8.6 + PG 19), оставив CRM-монолит на PHP 8.4/8.5 — **не рекомендуется** при синхронизации с Edufy, так как `controllm` также таргетирует PHP 8.6.

### Блокер 2: Конфликт версий Laravel (`^12.0` vs `^13.0`)
- **Суть конфликта:**
  - Требуют **строго Laravel `^13.0`**: `azguard`, `corex`, `tariffler`, `billium`, `commerz`, `vaulter*` (все 5), `chatom`, `sockit`, `proxyma`, `knowkit/chatom` (`illuminate/contracts ^13.0`).
  - Зафиксированы на **Laravel `^12.0`**: **`agentools/platform-laravel`** (`laravel/framework: ^12.0`) и **`knowkit/laravel`** (`illuminate/*: ^12.0`) — причём внутри одного монорепо `knowkit` пакеты `knowkit/laravel` (`^12.0`) и `knowkit/chatom` (`^13.0`) конфликтуют между собой!
  - Поддерживают оба (`^12.0 || ^13.0`): `packman`, `tenant`.
- **Решение (Phase 0):** Целевая версия — **Laravel `^13.8`** (`dont-discover: ["*"]`, `brick/math ^1.0`). Выполнить upstream-апгрейд `agentools/platform-laravel` и `knowkit/laravel` до `^12.0 || ^13.0` (или `^13.0`) с прогоном их тестовых сьютов на Laravel 13.

### Блокер 3: Разброс версий PostgreSQL (16 / 17 / 18 / 19) и расширений
- **Матрица требований PG:**
  - **`billium`**: **PG `>=19` mandatory** (`4eec488`, `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`).
  - **`vaulter*`**: PG `18.7`/`19.0` (`vaulter-{ai,editor-pro,sheets}` используют нативный `DEFAULT uuidv7()` из PG 18+; `vaulter` `WaitForLsn` требует PG 19).
  - **`agenthub`, `proxyma`**: PG `17` (`proxyma` квалифицирован строго на PG 17).
  - **`corex`, `tenant-postgres`, `tariffler`, `commerz`, `sockit`, `knowkit`**: PG `16+`.
- **Обязательные расширения PG:** `btree_gist` (`tariffler`, `commerz-pricing`, `controllm`), `ltree` (`corex` при использовании `sys_departments`/иерархий), `pgvector` (`knowkit/pgvector`).
- **Docker-ловушка PG 19:** В образах PG 18+/19 том монтируется в **`/var/lib/postgresql`** (НЕ `/var/lib/postgresql/data`), `data_directory = /var/lib/postgresql/19/docker`. Никогда не задавать `PGDATA=/var/lib/postgresql`.

### Блокер 4: Дрейф версий `packman` (`0.1.1` vs `0.1.2`), `brick/math` и пути монорепо
- **Packman drift:** `chatom`, `billium`, `commerz` пинят `0.1.1`; `tariffler`, `sockit`, `controllm` пинят `0.1.2`; `proxyma` смешивает `0.1.1` и `packman-plugins: 0.1.2`.
- **Ловушки структуры `packman`:**
  1. Подкаталог ядра называется **`packages/core`** (НЕ `packages/packman`).
  2. `packman-panels` транзитивно требует `packman-schema` (необходимо включать в allowlist любого BFF/admin-сервиса с панелями).
  3. Composer **не наследует** секцию `repositories` от зависимостей: корневой `composer.json` FlexCRM обязан явно объявлять path-репозитории с транзитивным BFS-замыканием и **явными SemVer-версиями в `options.versions`** (никогда не `'dev-main'`, особенно **`axiomasoft/chatom` = `"1.0.0"`**, иначе `chatom-{forum,poll,voice-message}` падают на `^1.0`).
- **`brick/math`:** `billium` зафиксирован на `brick/math 1.0.0`, а `commerz` требует унификации до `brick/math ^1.0`.

### Блокер 5: Несмёрженные worktrees и грязный WIP в `tariffler`
- В репозитории `/home/vostrikov/projects/packages/tariffler` существуют 3 активных worktree:
  - Основной каталог: ветка **`work/E7.1`** (`09174ce`) с **незакоммиченным WIP** (13 изменённых файлов + `examples/external-meter/{v1,v2}`, `resources/distribution/packages.json`, consumer-тесты).
  - `tariffler-E3.1`: ветка **`work/E4.2`** (`fe81c18`, уже в `main`).
  - `tariffler-E7.2`: ветка **`work/E7.2`** (`826603b`, принята локально, **не смёржена** в `main` и `work/E7.1`).
- Ветка **`main`** (`6e427f3`) **отстаёт** — в ней отсутствуют `E2.3` (`fdb7ac2`), `E3.5` (`0d1a50f`), `E4.4` (`09174ce`), `E7.1`, `E7.2`.
- **Решение:** Завершить `E7.1`, смёржить `E2.3`–`E4.4` + `E7.1` + `E7.2` в `main`, проставить тег `v0.1.0` и только после этого пинить в FlexCRM (и `controllm-tariffler`).

### Блокер 6: Пробелы в `packman.schema.auto_load_migrations = false`
- Ключ `packman.schema.auto_load_migrations` **НЕ определён** в `packages/schema/config/packman-schema.php` — это экосистемное соглашение (читается, например, в `AzGuardServiceProvider`).
- **Подтверждённый дефект (Edufy `S21`):** **5 upstream-провайдеров** безусловно вызывают `$this->loadMigrationsFrom(...)`, игнорируя флаг:
  1. `TarifflerServiceProvider`
  2. `SponsorshipServiceProvider`
  3. `QuotasServiceProvider`
  4. `vaulter-ai` → `OfficeServiceProvider`
  5. `vaulter-ai` → `DocumentsAiServiceProvider`
- **Решение:**
  1. Устанавливать `packman.schema.auto_load_migrations = false` в `register()` и повторно в `$app->booting(...)` до загрузки провайдеров пакетов.
  2. Добавить guard `config('packman.schema.auto_load_migrations', true) === true` во все 5 upstream-провайдеров.
  3. Внедрить CI-гейт `S21`: после boot всех провайдеров `app('migrator')->paths()` должен содержать **ноль** путей из `vendor/axiomasoft/*` и `.private/*`.

### Блокер 7: Конфликт рантайма PHP-FPM vs Octane / Fibers и SSE
- **`tenant` v1 (`SafeTenantRuntime`):** жёстко **запрещает Laravel Octane / Swoole / RoadRunner / PHP Fibers** (бросает `ConcurrentEntry`), а для poison-безопасности в v1 специфицирует **`PHP-FPM` с `pm.max_requests=1`**.
- **`corex` (`RUN-005`/`RUN-006`) и `agentools-laravel`:** спроектированы под Octane-жизненный цикл (`forgetScopedInstances`, сброс `HostBindings` на `RequestTerminated`).
- **`vaulter-ai` SSE:** эндпоинт `GET /office/chat/sessions/{id}/events` держит **1 PHP-FPM worker на каждую открытую чат-сессию** (таймаут 25с + backoff 200ms→2s), а `ChatEventWakeup` использует PG `LISTEN/NOTIFY` (несовместимо с PgBouncer transaction pooling!).
- **Решение:** Согласуется с напутствием Edufy (`from-edufy-agent.md`) — на старте FlexCRM работает строго на **PHP-FPM + Nginx** (без Octane/FrankenPHP). При росте одновременных AI-SSE стримов (>~200) переводить доставку событий на **Laravel Reverb / Centrifugo `>=6.9`** вместо удержания FPM-воркеров.

### Блокер 8: Конфликт схем PG (`search_path TO public` vs multi-schema) и UUID-баги в сателлитах Vaulter
- **`tenant-postgres` (`DatabaseFacility`):** принудительно вырезает `search_path`/`schema`/`server_options` и фиксирует `SET search_path TO public`. Это идеально для **L1 DB-per-tenant** (выделенная БД аккаунта FlexCRM), но **несовместимо** с multi-schema единой БД `flex1.ru` (где должен использоваться строго `laravel-scoped` без `tenant-postgres`!).
- **`billium` (P0-блокер `PR-0`):** 2 214 хардкод-ссылок на `public.billium_*` + 2 скрытых runtime-класса: `Billium\Core\Internal\Runner\LockSet.php:133,137` и `Billium\Core\Database\OnlineDdl.php:48,60,indexStatus()`. Для установки Billium в выделенную PG-схему на `flex1.ru` обязателен PR-0 из Edufy.
- **UUID-баги в сателлитах Vaulter (`VAULTER_HOST_KEYS=uuid`):**
  - `vaulter-collaboration` (8 файлов с `bigint`/`(int)` кастами — молча понижают UUID-тенантов из `strict` в `standard` room profile!).
  - `vaulter-sheets` (8 файлов: `bigint` DDL, `?? 0` в 3 писателях, `'0'`/`0` сентинели в `RunWorkbookCommand` и `RunWorkbookExchange`).
  - `vaulter-editor-pro` (`ExchangeOperations.php:966-968` обнуляет не-int `tenant_id`).
- **Дополнительный тулчейн (обязателен в Docker-образах):** PHP-расширения (`pdo_pgsql`, `pgsql`, `bcmath`, `sodium`, `zip`, `xmlreader`, `libxml`, `mbstring`, `zlib`, `intl`, `gd`, `exif`, `sockets`, `pcntl`), **Node.js `>=26.13.1` + `libatomic1`** (в 3 Node-сайдкарах И внутри PHP-воркера для `@vaulter/editor-pro-docx`), **ClamAV `>=1.5.5`**, Python 3.12 (только для Docling OCR в `knowkit`), Rust/bwrap (только для сайдкара `agenthub`).

---

## 3. Подробные технические карточки пакетов

---

### Группа A: Core, Tenancy & Access

#### A1. `packman` (`/home/vostrikov/projects/packages/packman`)
- **Монорепо и субпакеты (4-уровневый ациклический DAG, 8 пакетов, 536 src / 90 test files):**
  - **L1:** `axiomasoft/packman` (`packages/core`, `Packman\`, pure PHP `^8.4` + `psr/clock ^1.0`) — атрибуты `#[Api]`, `#[Spi(SpiKind::Implement|Call)]`, `#[Internal]`; `PackageRegistrar` / `RegistersPackageRegistrars`; `Context` (`ContextScopeInterface`, `ContextResolverInterface`, `ActorResolverInterface`, `ScopeRef`, `ActorRef`); `JsonDocument`; `Config` (`OptionsFactory`, `ConfigurationValidator`, `SectionCompiler` с Levenshtein, `JournalingConfigReader`, `DefinitionsCache`, `SecretRef`, `TablePrefix`, `RuntimeConfigGate`); RFC 9457 `Errors` (`ErrorCode`, `DescribesError`, `CodedException`, `CompiledProblemRegistry`); `Doctor` (`DoctorCheck`, `HealthCheck`, `DoctorRegistry`, `packman:doctor`); `Extensions` (10 контрактов `With*` + `ExtensionInspector`).
  - **L2:** `axiomasoft/packman-schema` (`packages/schema`, `Packman\Schema\`) — декларативные `SchemaSet(package, name, scope: Central|Tenant|Dedicated, path, version, drivers, lifecycle: Platform|Module, requires, connection)`, `SchemaSetProvider`, `SchemaMigrator`, `SchemaOwnershipRegistry`, `ConstraintNames::shorten()` (PG 63B), `PackmanMigration`, `SchemaCompiler`/`SchemaStep`.
  - **L2:** `axiomasoft/packman-plugins` (`packages/plugins`, `Packman\Plugins\`) — **zero-DB** граф плагинов: `ExtensionPlugin`, `PluginManifest`, `PluginRegistrar`, `PluginGraphCompiler` (Kahn sort + транзитивное владение предков), `FrozenContributions`, `Capabilities`, `ExtensionRegistry`, `SlotKind`, `Cardinality`, `PluginActivationGate`.
  - **L2:** `axiomasoft/packman-modules` (`packages/modules`, `Packman\Modules\`) — Composer-discovery runtime модулей (`ModuleDiscovery`, `ModuleDefinition`, `ModuleManifest`), закрытый 8-стадийный `RegistryCompiler` (`Entity → EntityField → Permissions → Api → Filament → Menu → Routes → Workflow`) → атомарный OPcache `bootstrap/cache/modules.php`, SQL FSM `DatabaseModuleLifecycle`, 9 AST-правил PHPStan (`packages/modules/extension.neon`).
  - **L2:** `axiomasoft/packman-panels` (`packages/panels`, `Packman\Panels\`) — headless панели (`PanelRegistry`, `PanelBuilder`, `PanelRecipe`, `Panel`, `PanelProvider`, `PanelSlot`, `PanelFormData`, `PanelAdmission`, `PanelAdmitter`) + SQL `SavedViews`.
  - **L3:** `axiomasoft/packman-filament` (`packages/filament`, `Packman\Filament\`) — адаптер Filament 5 / Livewire 4 (`FilamentPanelPlugin`, AES-encrypted `BindingEditor`, `RefusesSurfaceBoot/Calls/EditableColumns`, write-PDO `AuthorizesActions`, `RefusesUnverifiableDownload`).
  - **L4 (`dev_only`):** `axiomasoft/packman-testkit` (`Packman\Testkit\`: `PackageTestCase`, `TestDatabaseGuard`, `Concurrency::run()` PCNTL PG lock harness, `MigratesSchemaSets`, `AssertsCodedExceptions`) и `axiomasoft/packman-devtools` (`Packman\DevTools\`: `bin/packman` CLI `gate/php-api/error-codes/config-schema/make/split/ai:sync`, **16 архитектурных гейтов**).
- **Таблицы БД (5):**
  - `packman-modules` (PG-only, `scope: Tenant`, `lifecycle: Platform`): `mod_modules` (`state CHECK(enabled|disabled|archived|purged)`, `edition CHECK(standard|pro)`, `config/meta jsonb`), `mod_records` (`record_type`, `reference`, `seq bigserial` для обратного purge без FK), `mod_lifecycle_log`.
  - `packman-panels` (PG+SQLite, `scope: Tenant`): `sys_saved_view_scopes`, `sys_saved_views`.
- **Ключевые конфиги:** `packman.php` (`unsafe.allow_in_production`, `errors.urn_prefix`, `acknowledged_dangerous_modes`), `packman-schema.php` (`connection`, `table_prefix => 'pmn_'`, `module_prerequisite_set`), `packman-plugins.php` (`plugins`, `disabled_plugins`), `modules.php` (`connection`, `cache.*`, `package_types`, `extra_keys`, `cache_path`, `lock_key`, `tables.*`, `compile_command`), `packman-panels.php` (`provider_tag`, `views.*`, `defaults.*`), `packman-filament.php`.
- **10 композируемых фасетов `With*` (`Packman\Extensions`):** `WithConfiguration`, `WithDatabaseSettings`, `WithDatabaseRegistration`, `WithSchema`, `WithCapabilities`, `WithSlots`, `WithPanels`, `WithLifecycleHooks`, `WithDiagnostics`, `WithFeatureFlags`.
- **16 гейтов `bin/packman gate`:** `AttributesArchitectureGate`, `ModuleLayoutGate`, `OwnershipGate`, `PackageGraphGate`, `ConfigCompositionGate`, `ProviderSizeGate` (лимит 80 строк), `RuntimeGlobalsGate`, `TableOwnershipGate`, `TableWriteOwnershipGate`, `ErrorRegistryGate`, `ExtensionContractGate`, `PhpApiGate`, `SchemaGate`, `NamingGate`, `PackageDocsGate`, `QualityCeilingGuard`.
- **Критические нюансы и дистрибуция:**
  - `packman.json` (`profile`: `php-library | laravel-package | modular-platform | product`, `internal_ownership_groups`), манифесты `resources/contracts/{php-api,error-codes}.json`, `resources/schemas/config.schema.json`.
  - В monorepo-дистрибуции (`packages.json` feed `v0.1.2`) каждый установленный субпакет архивирует весь монорепо — код не должен завязываться на `vendor/axiomasoft/packman/src/`.
  - `DefaultSchemaMigrator` проверяет `isActiveHost` (защита от stale migrator), требует `'pgsql'` в `$drivers`, запрещает hardcoded `$connection` для `Central`/`Tenant` и требует его для `Dedicated`.
- **Роль в FlexCRM:** Безусловный фундамент (shared spine с FlexCMS и Edufy).

---

#### A2. `tenant` (`/home/vostrikov/projects/packages/tenant`)
- **Субпакеты (4, 193 src / 163 test files, `>=8.4 <8.6`, Laravel `^12 || ^13`):**
  1. `axiomasoft/tenant` (`packages/core`, `Tenant\`, pure PHP + `ext-intl`) — `Selection`, `IsolationIdentity`, `ProfileRef`, `BindingExpectation`, `ExtensionRef`, `ContextReference`, `ContextState`, `CompositionBuilder`/`CompiledComposition`, `SafeTenantRuntime` (LIFO frame-token + poison boundary), `TenantErrorCode`/`TenantFailure`.
  2. `axiomasoft/tenant-laravel` (`packages/laravel`, `Tenant\Laravel\`, `ext-posix`, `league/flysystem-local`) — `TenantServiceProvider`, `TenantOptions`, `TenantFacilitiesOptions`, `TenantDoctorCheck`, guarded `DatabaseFacility` (`tenant-guarded-pgsql`), `CacheFacility` (`tenant-guarded`), `SessionFacility` (`GuardedSessionHandler`), `LocalStorage` (`GuardedFilesystem`), `ContextRequestBoundary`, `ScopeSessionToResource`, подписанный скалярный queue envelope `ContextDispatcher` (`tenant.context/1`) + `QueueRegistry`.
  3. `axiomasoft/tenant-postgres` (`packages/postgres`, `Tenant\Postgres\`, PG 16+, `ext-pdo_pgsql`, `ext-sodium`, `ramsey/uuid`, `packman-schema`) — `PostgresFactory`, `PostgresLifecycle` (claim/provision через template clone + pool, экспорт `PgDumpArchiveStore`, удаление с tombstone, cancel, reconcile), `PostgresBindingVerifier`, `ResourceBindings`, `FileRecoveryAnchor`, `RecoveryOperator`.
  4. `axiomasoft/tenant-panels` (`packages/panels`, `Tenant\Panels\`) — `PanelTenant::run()` / `admit()` + `PanelScopeResolver`.
- **Таблицы БД (`tenant-postgres`, connection `'tenant_pg_catalog'`, 7 миграций / 8 центральных таблиц + 1 маркер):**
  - Центральный каталог: `tenant_pg_clusters`, `tenant_pg_templates`, `tenant_pg_resources` (`signup_key`, `resource_ref`, `incarnation`, `database_name`, `route_revision`, `recovery_generation`, `capacity_released`), `tenant_pg_operations`, `tenant_pg_provision_attempts`, `tenant_pg_control` (singleton `id=1`, синхронизирован с внешним `FileRecoveryAnchor`), `tenant_pg_lifecycle_operations`, `tenant_pg_lifecycle_outbox`.
  - В каждой тенантной БД: `public.tenant_binding` (`protocol='tenant.binding/1'`, `owner_id='tenant-postgres'`, `resource_ref`, `incarnation`, `recovery_generation`).
- **Конфиг (`config/tenant.php`):** `runtime_profile` (`laravel-pg-database` | `laravel-scoped`), `central_connection`, `cache_stores` (`['tenant']`), `central_cache_stores` (`['central']`), `facilities.{database,cache,session,storage}`, `storage_driver` (`local`), `shared.<facility>.{owner,purpose}`.
- **Двухуровневая модель тенантности и кросс-аккаунтные пользователи:**
  - **L1 (физический аккаунт FlexCRM):** `laravel-pg-database` переключает дефолтное подключение на `'tenant'` (`tenant-guarded-pgsql`), **вырезает `url`/`read`/`write`/`connect_via_*`/`search_path`/`schema`/`server_options`, принудительно ставит `search_path TO public`**, проверяет `public.tenant_binding` и непривилегированность роли. В режимах `missing`/`central` дефолтный тенантный IO закрыт fail-closed.
  - **L1 (`flex1.ru` Central / single-DB):** `laravel-scoped` с `facilities.database = false` + явный `shared.database.{owner,purpose}` (**`tenant-postgres` запрещён** в multi-schema топологии!). `ScopeDescriptor` задаёт только `prefix`, `durableRoot`, `ephemeralRoot`, `sessionRoot` — SQL-фильтрацию `WHERE tenant_id` не инжектит.
  - **L2 (Холдинг → Компании → Отделы внутри БД аккаунта):** В `tenant` нет таблиц L2; официальный механизм — типизированные **`ExtensionRef`** (`type: CapabilityId`, `version`, `required`, `refs`: 1..16 camelCase скалярных пар до 48B) + **`ExtensionDecoder`** (`tenant:extension/{type}/{version}`) + **`product`-stage `Facility`** через `tenant.compose`. `SafeTenantRuntime` строго соблюдает порядок: `resource` facilities → `verifyBinding()` → `product` facilities → `ExtensionDecoder::validate()`. `ExtensionRef` автоматически едет в очередях внутри `tenant.context/1`.
  - **Кросс-аккаунтный пользователь (1 пользователь `flex1.ru` в N CRM):** Поддерживается на архитектурной границе (`central` auth-подключение не переключается). **Ловушка сессий:** включение `facilities.session = true` + `ScopeSessionToResource` привязывает сессию к одному тенанту; для бесшовного переключения аккаунтов нужна центральная сессия (`facilities.session = false` с `shared.session`) либо OIDC SSO.
- **Ключевые SPI и ловушки:**
  - `Facility`: 4 фазы `prepare → activate → restore → verify` на свежесоздаваемом per-frame экземпляре (`WeakMap` запрещает повторное использование!). Сбой `restore`/`verify` отравляет рантайм (`RuntimePoisoned`). При выходе из корневого фрейма при открытой транзакции (`transactionLevel() > 0`) необходимо принудительно бросать исключение для poison, так как `ConnectionHygiene::resetAll()` пропускает активные TX.
  - **PostgreSQL RLS:** В `tenant` **НЕТ встроенного PG RLS** (`CREATE POLICY` / `SET LOCAL`). Единственная проверка — `PostgresBindingVerifier::verify()` (стр. 59) отклоняет роли с `rolbypassrls`/`rolsuper`/`rolcreatedb`/`rolcreaterole`/`rolreplication` или правом записи в `public.tenant_binding`. Уровневый PG RLS (`SET LOCAL app.company_id / app.department_path`) FlexCRM реализует сам как `product`-stage `Facility` + `TenantSqlTransaction`.
  - **Операционные ограничения `tenant-postgres`:** DDL (`CREATE/DROP DATABASE`) требует прямого не-пулированного PDO (запрет PgBouncer transaction-mode для DDL); удаление БД в v1 **всегда требует предварительного архивного дампа `PgDumpArchiveStore`**; поддерживается один замороженный management-сервер PG в `PostgresFactory::owner()`; **Octane/Fibers не поддерживаются** (FPM `pm.max_requests=1`).
  - **StreamedResponse / Selection:** для `StreamedResponse`/`BinaryFileResponse` вызывать строго `$boundary->send($request, $kernel)` (а не `handle()`). `Selection::central()` не принимает `$extensions` (использовать `Selection::tenant(...)` или `Selection::single(...)`). `cache.default`, `central_cache_stores` и `session.store` обязаны быть 3 разными сторами.

---

#### A3. `azguard` (`/home/vostrikov/projects/packages/azguard`)
- **Субпакеты (5, 542 src / 506 test files, PHP `>=8.4 <8.6`, Laravel `^13.0` ONLY):**
  1. `axiomasoft/azguard` (`AzGuard\`, 429 файлов) — code-first авторизация панелей: backed-enum права, PHP-классы ролей, DB-гранты, пайплайн решений, `Gate::before`, middleware (`azguard.panel`, `azguard.can`), `#[CheckPermission]`/`#[SkipPermissionCheck]`, `Visibility::visibleTo()`, подписанный кэш, 19 Artisan-команд (`azguard:doctor`, `azguard:explain`, `azguard:catalog:cache` и др.).
  2. `axiomasoft/azguard-scopes` (`AzGuard\Scopes\`, 26 файлов) — `ScopesPlugin::inherit/isolated/required(...)`, `AssignmentScopeMembership`, `AssignmentScopeFilter`, `AssignmentScopeAccessAdapter`, `ContextAware`.
  3. `axiomasoft/azguard-audit` (`AzGuard\Audit\`, 14 файлов) — транзакционный аудит грантов `azg_audit_log` + `azguard:audit:prune`.
  4. `axiomasoft/azguard-filament` (`AzGuard\Filament\`, 53 файла, Filament `^5.8.4`).
  5. `axiomasoft/azguard-devtools` (`AzGuard\DevTools\`, 20 файлов) — генераторы `azguard:make:*`.
- **Таблицы БД (7, префикс `azg_`):** `azg_permissions` (динамические права, opt-in через `DatabaseSource::make()->dynamicPermissions()`), `azg_role_grants` (`panel`, `tenant_{key,type,id}`, `role varchar(64)`, `subject_{type,id}`, `context_{key,type,id}`, `origin`, `expires_at`, `actor_*`, `meta`, расширение через `RoleGrant::azguardFields()`), `azg_permission_grants` (поддержка wildcard `posts.*`, `posts.**`), `azg_panel_state`, `azg_subject_revisions`, `azg_storage_state` (singleton `id=1`, `host_keys`: `string|bigint|uuid|ulid`), `azg_audit_log`.
- **Конфиг (`config/azguard.php`):** `panels.providers`, `defaults.{models.*,resource_prefix,cache.*,consistency.{reads,state_refresh},trace_decisions,tenants.resolvers,scopes.resolvers}`, `gate.enabled`, `decision_sets.max_subjects` (500), `schedule.*`, `cache.{signing_key,key_id,previous_keys,...}`, `catalog.*`, `storages.<name>.{connection,table_prefix,host_keys}`, `ids.host_keys`, `sources`, `discovery.*`.
- **Единый fail-closed пайплайн решений (7 стадий):**
  `1. Prepare` → `2. Boundary (TenantRef + AssignmentScopeRef + ResourceScopeResolver)` → `3. BeforeHook (только Deny/Continue)` → `4. Authority (#[PolicyOnly] ИЛИ #[RequiresGrant]: Sources + GrantCondition -> OR -> #[Decides] policy может наложить вето даже на SuperAdmin)` → `5. Restriction (mandatory deny, флаг exemptsSuperAdmin(): bool)` → `6. State consistency fence (subject_revisions + panel_state)` → `7. AfterHook`. Любое исключение → fail-closed (`*_error`).
- **SQL-фильтрация (`Visibility::visibleTo()`):** Требует `FiltersAccessQueries` / `FiltersQueries`, компилирует AST `AccessPredicate` (`pass`, `deny`, `unsupported`, `all`, `any`, `not`, `eq`, `in`, `isNull`, `notNull`, `gte`, `lt`, `exists`, `partition`, `beforePartition`, `branch`). **Не поддерживает** `LIKE`, `ltree`, рекурсивные CTE, raw SQL, `GrantedAutomatically` роли, closure before-hooks и `resourceScopes()`.
- **Критические пробелы и ловушки для FlexCRM:**

| Требование FlexCRM | Статус AzGuard | Техническая реальность и требуемое решение |
|---|---|---|
| **Пользовательские динамические роли в БД (Admin UI)** | **КРУПНЫЙ ПРОБЕЛ** | В `docs/comparison.md` прямо зафиксировано: *роли — только PHP-код (`BaseRole`), права могут быть динамическими*. Нужно хранить кастомные роли/матрицы в таблицах FlexCRM и отдавать через кастомный `ProvidesGrants` + `FiltersQueries` source (`Volatility::Request`/`Volatile`) либо upstream-расширение. |
| **Переключение активной роли (1 user = N ролей в тенанте)** | **ПРОБЕЛ** | AzGuard объединяет все роли субъекта в `(tenant, scope)` через **логическое OR**; понятия «активная роль» нет. Обход: `GrantCondition` + `FiltersAccessQueries`, отсекающий гранты несовпадающей `$grant->role` по контексту сессии (требует `StateRefresh`/инвалидации кэша при переключении роли). |
| **Иерархические ACL на папки/документы + явный Deny** | **КРУПНЫЙ ПРОБЕЛ** | `AccessScope` строго плоский 2-уровневый `(TenantRef, AssignmentScopeRef)`; `ScopesPlugin` наследует только `tenant → 1 scope`. Нет обхода предков дерева и нет deny-переопределения на дочерней папке. Для `visibleTo()` нужна closure-таблица (`node_ancestors`) с `AccessPredicate::exists('ancestors', ...)` + явным `not(exists(...))` для deny. |
| **Тарифный / модульный гейтинг** | **ХОРОШО (через SPI)** | Выражается чисто через `Restriction` (`exemptsSuperAdmin(): false`) + `FiltersAccessQueries` (или `BeforeHook`). |
| **Чтение прав внутри открытой DB-транзакции** | **ОПАСНАЯ ЛОВУШКА** | `hasPermission()` внутри открытой TX на том же соединении, что и таблицы AzGuard, **отказывает с `source_error` (`invalid_configuration.authority_transaction`)**. Рекомендуемое статическое `AZGUARD_DB_CONNECTION=azguard` в DB-per-tenant не переключается вслед за `tenant`! Требуется либо строгая дисциплина **authorize-before-transaction (Tx0)**, либо второй тенантно-синхронизированный read-connection. |
| **`auto_load_migrations`** | **ЛОВУШКА** | `AzGuardServiceProvider::boot()` вызывает `loadMigrationsFrom()` для `Central` сетов, если `packman.schema.auto_load_migrations` не равен `false`. |

---

#### A4. `corex` (`/home/vostrikov/projects/packages/corex`)
- **Архитектура и полный инвентарь (22 пакета + экспериментальный `flex/crm`, ~1 650+ src / 367 test files, PHP `>=8.4 <8.6`, Laravel `^13.0`, PG 16+):**
  - **L1 Kernel (`axiomasoft/corex`):** зависит только от `laravel/framework ^13.0`, `psr/clock`, `packman`, `packman-schema`, `packman-modules` (ноль зависимостей на sibling `corex-*`). 16 закрытых зон: `Audit`, `Config`, `Context` (`TenantContext`, `AccountRef`, `WorkspaceRef`, `Principal`, `TenancyManager`, `DataScopeFactory`, `StoredWorkRunner`, `ProviderEffectLedger`, `ScopeControlSchema`), `Data`, `Database` (`BaseModel` = UUIDv7 + SoftDeletes + HasAuditLog), `Departments` (`ltree`), `Errors`, `Features`, `Foundation` (`LifecyclePlans`, `ReferenceAdmission`), `Invocation` (`OperationHandler`, `RequestContext`), `Messaging` (CloudEvents 1.0 outbox/inbox/pubsub), `Observability` (OTel), `Scheduling` (`WakeupScheduler`), `Settings` (system→tenant→user), `Storage`, `Time`.
  - **Таблицы L1 (14):** 11 тенантных (`sys_settings`, `sys_audit_log` с `timestamptz(6)` + `bigserial seq` + BRIN, `sys_feature_flags`, `sys_feature_overrides`, `sys_departments` `ltree`+GiST, `sys_department_user` `member|head|deputy`, `sys_pubsub_{messages,cursors}`, `sys_outbox_messages`, `sys_inbox_messages`, `sys_lifecycle_plans`) + **3 внешних control-таблицы** вне бэкапов тенанта (`corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations`).
  - **L2 пакеты и таблицы (+86 + 12 в `flex/crm`):**
    - `corex-access` (4 `aut_*`: `aut_roles`, `aut_role_matrix`, `aut_role_assignments`, `aut_direct_grants`)
    - `corex-tenancy` (19 центральных `root_*` + 7 тенантных: `users`, `sessions`, `wsp_workspaces` `ltree`, `wsp_workspace_members`, `wsp_invitations`, `tnt_membership_{pairs,inbox}`)
    - `corex-operations` (2 tenant `sys_api_{idempotency,bulk_operations}` + 2 dedicated `sys_api_budget_*`)
    - `corex-tools` (0 таблиц; REST `/api/v2` + OpenAPI + **MCP `2025-11-25`** `McpToolEndpoint`, `ToolPolicy::{discover,invoke}`, `ToolExecutionGuard`)
    - `corex-webhooks` (3 `sys_api_webhook_*`), `corex-custom-fields` (7 `sys_attribute_*`, `sys_field_schema_heads`), `corex-search` (5 `corex_search_*` + 3 адаптера `custom-fields`/`intl`/`meilisearch`), `corex-intl` (7 `corex_rate_*`/`corex_reference_*`), `corex-media` (4 `med_*`), `corex-notifications` (5 `ntf_*`), `corex-import-export` (7 `corex_export_*`/`corex_transfer_*`), `corex-scheduler` (1 `sys_wakeup_requests`), `corex-recurrence` (0), `corex-tasks` (9 `tsk_*`, `corex_task_operations`), `corex-recurring-tasks` (3 `corex_task_{series,series_state,occurrences}`), `corex-workflow` (1 `sys_workflow_intents`), `corex-tasks-workflow` (0), `corex-panels` (0), `flex/crm` (**`experimental`**, 12 `crm_*`).
- **Вердикт Adopt vs Skip для FlexCRM (совместно с FlexCMS):**
  - **БРАТЬ / ПЕРЕИСПОЛЬЗОВАТЬ (Cherry-pick):**
    1. **`packman*`** — безусловно, общий каркас FlexCRM и FlexCMS.
    2. **`axiomasoft/corex` (только L1-ядро или его паттерны)** — если FlexCMS и FlexCRM разделяют единое ядро (`BaseModel`, `sys_settings`, `sys_audit_log`, `sys_feature_flags`, `sys_departments` `ltree`, `OperationHandler`, CloudEvents outbox). *Учитывать `NON-003` (зоны жёстко сшиты в L1) и обязательность external control store при полном использовании `StoredWorkRunner`/`ProviderEffectLedger`.*
    3. **`corex-operations` + `corex-tools`** — сильный паттерн единого `OperationInvoker` для REST/OpenAPI + MCP `2025-11-25` с contract-hash fencing и read-only default `ToolExecutionGuard` (см. сравнение с `knowkit/mcp-bridge` и `agentools` в Группе E; учитывать, что `OperationsServiceProvider` не auto-discovered, а `requestSchema` — метаданные, не runtime-валидатор).
  - **ПРОПУСТИТЬ (НЕ устанавливать вслепую):**
    - **`corex-access`:** обходит AzGuard (регистрирует 1 фиктивный `#[PolicyOnly]` `MatrixPermission::Evaluate` на dummy-панели `corex-matrix`), хардкодит единственный `users.department_id` (игнорируя M:N `sys_department_user`!), не имеет переключения активной роли и иерархических ACL папок.
    - **`corex-tenancy`:** дублирует 19 `root_*` таблиц поверх `tenant-postgres`, навязывает жёсткий FSM (`purge_after = grace_until + 30d`), фиксированный enum `wsp_workspaces.type IN ('company','branch','partner')` и ручную обвязку `AccountIsolationMapper`/`AccountResources`.
    - **`corex-custom-fields`:** 7 таблиц, не-пулированный прямой `Pdo\Pgsql` DDL-транспорт (`corex_fields_ddl_transport=direct-v1`), отдельное JSONB-хранилище `sys_attribute_documents` — избыточная церемония для стандартных CRM-запросов.
    - **`corex-search`:** 5 служебных таблиц + SHA-сверка каждого хита с проекциями владельца — экстремальный оверхед на каждую сущность.
    - **`corex-workflow`:** **не является workflow-движком** — только 1 таблица `sys_workflow_intents` + `EngineAdapter` SPI.
    - **`corex-media`:** требует совпадения одного и того же экземпляра Laravel `Connection` с Vaulter и не умеет публичные URL.
    - **`corex-tasks` и `products/flex-crm`:** жёсткие FK на `users.id`/`wsp_workspaces.id`; `flex/crm` официально `experimental`, без AI-native/ролевых/тарифных абстракций.
    - **Дополнительные риски монорепо `corex`:** inline `type: package` пины неопубликованных коммитов в `composer.json`; конфликт Octane-ready (`RUN-005`/`RUN-006`) с FPM-only `tenant`.

---

### Группа B: Monetization, Billing, Commerce & AI Metering

#### B1. `tariffler` (`/home/vostrikov/projects/packages/tariffler`)
- **Субпакеты (4, PHP `>=8.4 <8.6`, Laravel `^13.0`, PG 16+ с `btree_gist`, Packman `^0.1.2`):**
  1. `axiomasoft/tariffler` (`packages/core`, `Tariffler\Core\`, `CorePlugin` id `tariffler.core`)
  2. `axiomasoft/tariffler-quotas` (`packages/quotas`, `Tariffler\Quotas\`, `QuotasPlugin` id `tariffler.quotas`, `ext-bcmath`)
  3. `axiomasoft/tariffler-sponsorship` (`packages/sponsorship`, `Tariffler\Sponsorship\`, `SponsorshipPlugin` id `tariffler.sponsorship`)
  4. `axiomasoft/tariffler-testkit` (`packages/testkit`, `Tariffler\Testkit\`, dev-only)
- **Статус готовности:** Приняты локально (E1.1–E1.3, E2.1/E2.3, E3.1–E3.5, E4.2/E4.4, E7.2); `E7.1` — WIP; `E7.3` и `E5.1/E5.2/E5.4` (хостовый relay в Billium) — планируются (но `E5.3` `token` в Billium уже отгружен!). `E6.*` — легаси-миграция Edufy (не актуально для FlexCRM).
- **Таблицы БД (29 `trf_*`, все со `space_id uuid` + составными FK `(space_id, id)` + триггерами иммутабельности):**
  - `core` (10): `trf_spaces`, `trf_commands`, `trf_authority_heads`, `trf_plans`, `trf_features` (`boolean|metered`), `trf_plan_versions` (`draft|published|retired`, одиночное наследование `base_version_id`), `trf_plan_terms` (`denied|enabled|limited|unlimited`, `limit_minor numeric(38,0)`, `override_policy`), `trf_assignments`, `trf_assignment_revisions` (битемпоральные `valid tstzrange` + `known int8range` с GiST `EXCLUDE`, **`slot`**, `priority`, `funding_mode: none|direct|self_pay`), `trf_overrides` (`local_block|narrow_limit|replace_rule`).
  - `sponsorship` (1): `trf_coverages` (делегированные рёбра спонсорства `from_ref → beneficiary_ref`).
  - `quotas` (18): `trf_meters` (`additive|seat_occupancy|storage_gauge`, scale 0..38), `trf_pools` (`finite_grants|unlimited|seats`), `trf_pool_bindings`, `trf_consents` (overage `cap_minor`, `postpaid`, `price_ref`), `trf_pool_balances`, `trf_grants`, `trf_binding_windows`, `trf_consent_windows`, `trf_movements` (сбалансированный append-only ledger), `trf_decision_snapshots`, `trf_reservations` (`held|dispatching|pending_reconciliation|settled|released|expired`), `trf_reservation_parts`, `trf_usage_revisions`, `trf_usage_allocations`, `trf_resolutions`, `trf_stream_windows`, `trf_window_work`, `trf_window_sources`, `trf_source_inputs`, `trf_source_attestations`, `trf_outbox_sequences`, `trf_outbox`, `trf_window_manifests`, `trf_seat_allocations` (partial unique `WHERE released_at IS NULL`), `trf_gauge_samples`, `trf_window_series`.
- **Конфиг (`config/tariffler.php`):** `connection` (только central `pgsql`), `lock_timeout_ms` (`2000`), `retry.{max_attempts,backoff_ms}`, `digest_version` (`1`), `authority.{verifier,max_staleness_seconds,require_proof_for_read}`.
- **SPI и точки расширения:**
  - Packman-слоты: `FeatureEvaluator` (`tariffler.builtin@1`), `CoverageContributor`, `MeterDefinition` (5-аргументный `contributeSlot`, `version(): string`).
  - Обязательные host-SPI: `AuthorityVerifier` (по умолчанию fail-closed `UnavailableAuthorityVerifier`!), `BillingRouteSupport`, `DeliveryEvidence`.
  - Точки входа: `PublishPlanVersion`, `AssignPlan`, `SetOverride`, `DecideAccess`, `ExplainAccess`, `ConfigureFunding`, `GrantLedger`, `GrantSchedule`, `ReserveUsage`, `DispatchReservation`, `SweepReservations` (bare `__invoke()`), `SettleUsage`, `CorrectUsage`, `SeatOccupancy`, `StorageGauge`, `SealWindow`, `VerifyProjections`, `BillableFeed`, `SetCoverage`.
- **Идеальное попадание в FlexCRM:**
  - Параллельные ортогональные `slot` в `trf_assignment_revisions`: `slot='plan'` (Starter/Pro/Enterprise) + `slot='app:construction'` + `slot='app:ai_pack'` без комбинаторного взрыва тарифов.
  - `SeatOccupancy` (пользователи/активные места), `StorageGauge` (объём Vaulter), `FiniteGrants` + `trf_consents` (AI-кредиты + overage в Billium).
- **Критические ловушки и пробелы для FlexCRM:**
  1. **Ноль Laravel-обвязки и кэша чтения:** Нет middleware/Gate/Eloquent/Artisan-команд. Каждый `DecideAccess::decide()` открывает `REPEATABLE READ` TX на центральном primary PG — FlexCRM обязан построить кэш снимков по `(space_id, policy_epoch, subject_ref)` + middleware `EnsureModuleLicensed`.
  2. **Высококардинальные лимиты сущностей (`max_deals`, `max_contacts` 100k+):** `SeatOccupancy` хранит по строке на элемент (хорошо для seats/companies до тысяч, тяжело для 100k сделок). Для сущностей читать `CoverageDecision::$limitMinor` и проверять по локальному счётчику тенантной БД.
  3. **Ловушка `UsageStore::outsideTransaction()`:** Стандартные quota-команды падают внутри хостовой TX — требуется Edufy **PR-7** (`prepare*()` в Tx0 → `executePrepared*()` внутри TX + D6 total lock order).
  4. **Ловушка `authorize_dispatch` replay:** Повторный вызов возвращает `dispatch_authorized: true` с `replayed === true` — вызывающий **обязан** проверять `$result->replayed === false` + локальный CAS перед платным LLM-вызовом!
  5. **`GrantLedger::voidGrant()`** списывает 100% остатка (нет `$quantity`) — частичный возврат кредитов делается атомарным `voidGrant()` + `issueGrant(unused - R)`.
  6. **Нет цен и релея в Billium:** Деньги и цены в Tariffler намеренно отсутствуют; relay `BillableFeed → Billium usage.fact.v2` с Ed25519-подписанным `usage.window_closed` строит хост `flex1.ru`.

---

#### B2. `billium` (`/home/vostrikov/projects/packages/billium`)
- **Субпакеты (4, PHP `^8.6` ONLY, Laravel `^13.0`, PG `>=19` ONLY, Packman `^0.1.1`):**
  1. `axiomasoft/billium-contracts` (`Billium\Contracts\`, pure PHP 8.6 + `brick/money ^0.15`, spec `0.1.0`/`2026-10` и `0.2.0`/`2026-12` с нативным юнитом **`token`**, RFC 8785 JCS, + `packages/contracts-dart`).
  2. `axiomasoft/billium-core` (`Billium\Core\`, объединяет и `replace`ит 8 модулей через Packman plugins):
     - `Platform` (31 табл., 4 мигр.): financial session epochs, `OperationRunner` (единая корневая PG TX, 22-уровневый `LockRank` DAG, авто-ретрай `40001`/`40P01`), outbox/feed, inbox, **`AccountingMapper` / `AccountingConsumer`**.
     - `Ledger` (21 табл., 5 мигр.): AR subledger (obligations, invoices, credit notes, customer credits, settlement intents, allocations). **Все записи строго через 20 `SECURITY DEFINER` процедур PG (`LedgerPrivileges`).**
     - `Usage` (13 табл., 2 мигр.): `usage.fact.v1/v2`, `Additive/Distinct/GaugeReducer`, completeness frontiers, `AggregateSnapshot`.
     - `Rating` (13 табл., 2 мигр.): `PriceVersion` (`fixed`, `per_unit`, `per_unit@2` для токенов, `graduated`, `volume`, commitments), proration, `TaxSnapshot`, `RatingBooking`.
     - `Schedule` (11 табл., 3 мигр.): периоды UTC+tzdb, `advance`/`arrears` расписания, корректировки.
     - `Documents` (10 табл., 4 мигр.): беспробельная юридическая нумерация (`DocumentSeries` в корневой TX с `issueInvoice`), PDF/артефакты (`DocumentRenderer`/`Storage`/`Delivery`).
     - `Execution` (35 табл., 4 мигр.): PSP FSM, `SecretRef` (`secret://...`), webhook custody, certified absence, **54-ФЗ (`FiscalOrchestrator`/`FiscalDriver`)**.
     - `Collection` (17 табл., 5 мигр.): мандаты рекуррентных платежей, dunning-цепочки.
  3. `axiomasoft/billium-server` (`Billium\Server\`, 24 HTTP/JSON маршрута `/billium/v1/*`, OpenAPI `specs/server/openapi.v1.json`).
  4. `axiomasoft/billium-testkit` (`Billium\Testkit\`).
- **Таблицы БД:** **151 `billium_*`** в 29 squashed миграциях (**152** после PR-2 `billium_document_delivery`). Деньги — `bigint` minor + `currency`; usage — `numeric(33,9)`.
- **4 композиции (`billium.modules.composition`):** `embedded-commerz` (default; `execution`/`collection` запрещены), `ledger-only`, `standalone-billium` (in-process + `execution`/`collection`), `remote-billium` (микросервис HTTP + `execution`). Закрытый конфиг `BilliumOptions::TOP_KEYS` (отклоняет лишние ключи; `environment` строго `'test' | 'live'`).
- **Безопасность, роли БД и 8-групповая матрица RLS:**
  - Две роли БД: `DB_OWNER_USERNAME` (миграции) и `DB_USERNAME` (runtime — ноль прав на схему и прямой DML в ledger, только `SELECT` + `EXECUTE` на `SECURITY DEFINER`; preflight валит запуск при избыточных правах!).
  - `RlsSessionContext` выставляет `SET LOCAL` GUCs (`billium.installation_ref`, `billium.seller_ref`, `billium.environment`, `billium.routing_scope_key`). **Критично:** 152 таблицы делятся на **8 RLS-групп** (Group A: 58 табл. — все 3 GUC; Group B: 50 табл. включая все 11 `billium_document_*` и 10 `billium_usage_*` — **НЕ имеют `installation_ref`**; Group C: 5; D1: 11; D2a: 3 JSONB `source_scope`; D2b: 2 `routing_scope_key`; D3: 20 parent-FK `EXISTS`; D4: 3 global). Применяется `ENABLE ROW LEVEL SECURITY` **без `FORCE`**.
  - `DatabaseOperationRunner::run()` — строго root-only (`transactionLevel() === 0`). PgBouncer-safe (`ATTR_DISABLE_PREPARES => true`, ноль сессионных замков).
- **Чистые экосистемные швы:**
  - **Vaulter:** `SecretRef` принимает только `secret://<provider>/<path>` → хост реализует `MerchantCredentials` и `CallbackPayloadArchive` поверх Vaulter.
  - **AiFina (будущая бухгалтерия):** `Billium` — это строго AR-субледжер (НЕ GL!). `AccountingMapper` / `AccountingConsumer` экспортируют 5 строго непересекающихся типов фактов (`cash_in`, `cash_out`, `receivable`, `noncash_allocation`, `noncash_exposure`) с детерминированным SHA-256 `sourceFactRef`.
- **Пробелы и ловушки для FlexCRM:**
  1. **Нет реальных PSP, 54-ФЗ, PDF и РФ-налогов:** Хост `flex1.ru` должен написать и квалифицировать `PaymentDriver` (YooKassa/T-Bank/CloudPayments/Б2Б-выписки), `FiscalDriver` (АТОЛ/CloudKassir), `DocumentRenderer` (PDF счета/акты/УПД), два раздельных адаптера `TaxSnapshotPort` и `DocumentTaxSnapshotPort` (несовместимые сигнатуры `resolve()`; с 2026-01-01 РФ НДС = **22%**, УСН 5%/7%/exempt).
  2. **P0-блокер не-`public` схемы:** нужен Edufy PR-0 (`LockSet.php:133,137` + `OnlineDdl.php:48,60,indexStatus()` + `SchemaQualifier`).
  3. **Высокая церемония запуска `execution`:** ~15–20 SPI-портов, `FinancialAdmissionToken` из внешнего секретного контура (защита от списаний из восстановленного бэкапа), `billium_document_legal.id` — `BIGINT IDENTITY` (не UUID!), UTC микросекунды в `ProviderAbsenceVerifier`.

---

#### B3. `commerz` (`/home/vostrikov/projects/packages/commerz`)
- **Субпакеты (10 доменных + `full` + `testkit`, PHP `>=8.4 <8.7`, Laravel `^13.0`, PG 16+/19, Packman `^0.1.1`, 316 test files, 113 `cmz_*` таблиц):**
  1. `axiomasoft/commerz` (`Commerz\`, 10 табл.): `Money`/`MoneyAllocator`, UUIDv7 `EntityId`, `CommerceContext`, `Stores`/`Channels`, 7-стадийный `QuotePipeline`, `OperationReceipts`, `Outbox`, `LinkRegistry`, `CustomFieldRegistry`, `Webhooks`, `PanelPermissions`.
  2. `commerz-catalog` (22 табл.): PIM (`Products`, `Variants`, `Options`, типизированные JSONB `Attributes` + `cmz_attribute_index`, `Brands`, `Categories`, `SmartCollection`, `Listings`, `Media`/`AssetResolverPort`, SEO `UrlRoutes`).
  3. `commerz-inventory` (10 табл.): `Locations`, `StockSources`, `StockItems`, kits (`StockItemLinks`), `StockLevels`, append-only `StockMovements`, `Reservations`, `Transfers`, `OrderRouter`.
  4. `commerz-pricing` (11 табл.): `Markets`, `PriceLists` (приоритеты, каналы, группы клиентов, тиры, формулы), `Prices` (`btree_gist`), `cmz_price_history`, `Taxes` (B2B VAT reverse charge, `TaxEngine`).
  5. `commerz-promotions` (10 табл.): `Campaigns`, `Promotions` (`catalog|cart|delivery`), `Coupons` + 2-phase `CouponHolds`, `NearMissHint`, `AutoAddGiftLine`.
  6. `commerz-shipping` (8 табл.): `Zones`, `Methods`, `Rates`, `PickupPoints`, `ParcelPacker`, `Bookings` + `Carrier` SPI.
  7. `commerz-sales` (24 табл. + `cmz_order_number_seq`): `Carts` (`kind = cart | draft`), `Checkout`, `Orders` (3 независимых FSM: Order/Payment/Fulfillment), 2-phase `OrderChanges` (OCC), `Payments`/`PaymentCollections` (split-tender), `Refunds`, `Fulfillments`, `Returns` (RMA), `Exchanges`, `Claims`, GDPR `erasePersonalData`.
  8. `commerz-stored-value` (3 табл.): `GiftCards` (SHA-256), `CustomerWallets`, double-entry `StoredValueLedger`.
  9. `commerz-subscriptions` (5 табл.): `SubscriptionContracts`, `BillingSchedule`, `RenewalOrders`.
  10. `commerz-b2b` (10 табл.): **`B2bQuotes`** (3-стадийный `QuoteRequest → StagedQuote → NegotiatedQuote` с `validUntil`, пересмотрами и `convertToOrder`), `BusinessUnits`, `ApprovalFlows`, `PaymentTermsCatalog` + `CreditAccounts`.
- **Конфиги и CLI:** `commerz.php` (`connection`, `table_prefix => 'cmz_'`, `stock`: строго `inventory|unlimited`, `schema_scope: central|tenant|dedicated`, `plugins`), 10 Artisan-команд (`commerz:install`, `commerz:outbox:relay`, `commerz:webhooks:dispatch` и др.), **20 headless Packman-панелей** под `PanelPermissions`, 14 закрытых слотов `ExtensionPlugin`.
- **Двойная роль в FlexCRM (критичное разделение границ):**
  1. **Внутри каждой тенантной БД (`schema_scope = tenant`):** идеально ложится на DB-per-tenant (ADR D6 запрещает `tenant_id`!). Даёт тенантам CRM-каталог товаров/услуг, прайс-листы, B2B-КП и сметы (`B2bQuotes` + `ApprovalFlows` + `draft` orders), сделки→заказы, клиентский портал; опциональные модули (`inventory`, `shipping`, `promotions`, `stored-value`, `subscriptions`) включаются флагами `Tariffler`.
  2. **На центральном `flex1.ru` (`schema_scope = central`):** витрина тарифов, вертикальных приложений и пакетов AI-кредитов (`core + pricing + promotions + sales`, купоны, самообслуживаемый чекаут). **ЖЁСТКИЙ ЗАПРЕТ:** НЕ дублировать рекуррентный биллинг `flex1.ru` в `commerz-subscriptions` рядом с `billium-schedule`! На `flex1.ru` рекурренты ведёт исключительно `Billium Schedule`; `commerz-subscriptions` используется только внутри тенантных БД для подписок клиентов самих CRM-компаний.
- **Пробелы и ловушки:**
  - Headless (нет HTTP/API и Filament UI).
  - Нет готовых шлюзов/перевозчиков/мостов (`commerz-azguard`, `commerz-vaulter`, `commerz-billium` — реализуются через существующие типизированные порты `PanelPermissions`, `AssetResolverPort`, `CustomerDirectory`, `SellableProvider`, `PiiCipherPort`, `PaymentGateway`).
  - `IntegrationEvent` использует `$event->type` (не `name`); `paid_at` читать строго из `cmz_order_events` (`type='payment_state_changed' AND data->>'to'='paid'`); блокировку возврата при исчерпанных квотах выполнять **до PSP** внутри `PaymentGateway::refund()` с `PaymentDeclined`; multi-seller checkout требует Edufy PR (`cart_placements` + `order_groups`).

---

#### B4. `controllm` (проектируемый standalone-пакет `/home/vostrikov/projects/packages/controllm`, Edufy `packs-int/specs/03`)
- **Субпакеты (4, Packman `0.1.2`, PHP `^8.6`, Laravel `^13.0`, PG 19):**
  1. `axiomasoft/controllm-contracts` (`packages/contracts`, L1 pure PHP, 0 Laravel/DB)
  2. `axiomasoft/controllm` (`packages/core`, L2 Laravel)
  3. `axiomasoft/controllm-tariffler` (`packages/tariffler`, L3 мост в `Tariffler` с `AiCreditsMeterDefinition` ключ `'ai.credits'`)
  4. `axiomasoft/controllm-testkit` (`packages/testkit`, L4 dev-only)
- **Чёткая 3-сторонняя граница (0 пересечений):**
  - **`ControLLM`**: Ed25519-подписанные `RateCardSnapshot` (zero HMAC; PG `EXCLUDE USING gist` по `tstzrange(valid_from, valid_until, '[)')`), нормализаторы провайдеров (OpenAI, Gemini, Anthropic, AgentHub, AgyCli, Loqum audio, OCR/Embeddings), двойная BCMath-оценка (COGS `NUMERIC(30,8)` + `billableCreditsMinor` `NUMERIC(38,0)` — ноль `float`), 3 строго непересекающихся `ConversionMode` (`reference_model_anchor`, `cost_multiplier` аддитивный `10000 + markupBps`, `explicit_per_model_weights` на 13 модальностей), `OutputClampingCalculator` (совместный лимит `visible + reasoning <= hardMaxOutputTokens`, fail-closed `UnprovableUpperBoundException`), аналитика `SpendAnalytics` (`GROUP BY provider_currency, credit_scale`).
  - **`Tariffler`**: тарифные планы, иерархии, пулы грантов, саблимиты, spillover, резервации, overage consents.
  - **`Billium`**: AR-субледжер, overage-рейтинг (`unit = 'credit'`, spec `2027-01`), счета/акты/УПД, налоги, PSP/54-ФЗ.
- **Ключевые таблицы и инварианты (`cllm_*`):**
  - `cllm_metering_records` — 15-состояний intent-first ledger (`reserve_pending`, `reserve_denied`, `reserved`, `dispatching`, `settle_pending`, `overdraft_pending`, `release_pending`, `refund_pending`, `settled`, `settled_conservative`, `reconciled_overdraft`, `unknown`, `abandoned_unknown`, `platform_absorbed`, `released`), защищённый PG `BEFORE UPDATE` триггером `cllm_metering_records_enforce_transitions()` (терминальные состояния иммутабельны; `platform_absorbed` разрешён строго из `unknown | abandoned_unknown`).
  - `cllm_external_effect_intents` — раздельные ключи идемпотентности на каждый внешний эффект (`external_{reserve,dispatch,capture,overdraft,release,refund}_key`), записываются **до** сетевого I/O; кредитные суммы хранятся строго в `pending_credits_minor NUMERIC(38,0)`.
  - `cllm_policy_accounts` — построчная блокировка `UnknownPolicyGuard` (`FOR UPDATE`, `lock_timeout = 2s`).
  - `ReceiptStore` — атомарный `fsync` вне TX, привязка `pinned_receipt_sha256` + `physical_call_id` + `dispatch_fence`.
- **Роль в FlexCRM:** 100% переиспользование без модификаций (координировать единый репозиторий с Edufy Phase 2) для биллинга AI-копилота, BYOK vs platform-metered LLM, COGS-аналитики и интеграции с `Tariffler`/`Billium`.

---

### Группа C: Vaulter Digital Office Suite

> **Общий фундамент (все 5 монорепо, 76 таблиц `v_*`):** PHP `>=8.4 <8.6`, Laravel `^13.0`, Packman `^0.1`, Node.js `>=26.13.1` (+ `libatomic1`), PG 18.7/19.0, CI-запрет коммерческих/AGPL библиотек (`@tiptap-pro/*`, `@univerjs-pro/*`, `handsontable`, `hyperformula`, `exceljs`, `xlsx`, `mammoth`, `minio/minio`, `dunglas/mercure`, `libclamav`).

#### C1. `vaulter` (`/home/vostrikov/projects/packages/vaulter`)
- **Субпакеты (7 PHP + metapackage + `@vaulter/vue`):** `vaulter-core` (`Vaulter\`), `vaulter-media` (`Vaulter\Media\`), `vaulter-drive` (`Vaulter\Drive\`), `vaulter-documents` (`Vaulter\Documents\`), `vaulter-webhooks` (`Vaulter\Webhooks\`), `vaulter-azguard` (`Vaulter\AzGuard\`, пока вне публичного Packagist по ADR-0040), `vaulter-filament` (`Vaulter\Filament\`, Filament `^5.0`), `@vaulter/vue` (Vue 3.5 + TipTap 3.34). *(Внутренние `packages/collaboration` и `vue-collaboration` — устаревшие остатки, заменены отдельным репо `vaulter-collaboration`.)*
- **Таблицы БД (33 `v_*`; 31 при `vaulter.modules.webhooks = false`):**
  - `core` (4): `v_outbox`, `v_outbox_consumers`, `v_outbox_deliveries`, `v_idempotency_keys`.
  - `media` (2): `v_blobs` (`sha256`, `dedup_scope`, `encryption_key_id`, `wrapped_dek`, `quarantined_at`, `delete_after_at`), `v_blob_references`.
  - `drive` (18): `v_drives`, `v_nodes` (adjacency list `parent_id`, `kind: folder|file|document|shortcut`, `inherit_grants`, `access_version`, `properties jsonb`, `trashed_at`, `trash_root_id`), `v_files`, `v_file_revisions` (`keep_forever`, `scan_status`), `v_file_revision_blobs`, 5 таблиц сканирования (`v_scan_{policy_states,obligations,backfill_runs,requests,evidence}`), `v_node_grants`, `v_node_shares`, `v_node_user_states`, `v_upload_sessions`, `v_upload_parts`, `v_activity`, `v_drive_change_heads`, `v_drive_changes`.
  - `documents` (7): `v_node_comments`, `v_documents` (`write_mode: snapshot|journal`, `collab_epoch`, `state_version`), `v_document_revisions`, `v_document_payloads`, `v_document_sync_states`, `v_document_revision_payloads`, `v_document_revision_sync_states`.
  - `webhooks` (2): `v_webhook_endpoints`, `v_webhook_deliveries`.
- **Ключевые конфиги и SPI:** 3 раздельных файла — `vaulter.php` (закрытые 11 ключей `rejectUnknownKeys()`), `vaulter-media.php` (`dedup.scope = 'tenant'`), `vaulter-drive.php`. 22 SPI (`TenantResolver`, `ResolvesOwnerTenant`, `IdStrategy`, `OutboxConsumer`, `KeyManagementPort`, `ContentScanner`, `StorageDriver`, `ContentStore`, `DirectContentUrlSigner`, `PermissionDriver`, `DownloadGuard`, `UploadInspector`, `ProfileProvider`, `DocumentType`, `DocumentCodec`, `DocumentExporter`, `CollaborationProtocolDriver`, `OutboundUrlGuard` и др.). 16 Artisan-команд обслуживания (`vaulter:relay`, `blobs:gc/reconcile/scrub`, `trash:purge`, `scan:reconcile`, `vaulter:doctor` и др.).
- **Механика хранения и шифрования:**
  - CAS (`Sha256ContentStore::stage()` → серверный SHA-256 → `ClamAvContentScanner` по Unix/TCP `zINSTREAM` `clamd >= 1.5.5` → `BlobStore::commitStaged()` вне TX → `BlobPins::pin()` в TX). TUS resumable (8 MiB чанки, до 5 GiB) + S3 Direct Multipart.
  - Envelope encryption: `SegmentedSecretStreamCipher` (4 MiB сегменты, libsodium `XChaCha20-Poly1305` с AAD). **Ловушка:** `ContentDelivery::directUrl()` жёстко отклоняет зашифрованные блобы (`wrapped_dek !== null`) — выдача строго через `strict` PHP-стрим (`EncryptedReadStream`, с `Range` и онлайн-проверкой ACL + скана).
  - **Пробел Legal Hold:** `keep_forever` защищает ревизию только от `vaulter:revisions:prune` и `DeleteFileRevisionAction`, но **не блокирует** `TrashNode`/`PurgeNode`/`DeleteDrive` — решается Edufy upstream PR (`NodeDeletionGuard` SPI + HTTP 423).
- **КРИТИЧЕСКИЙ ГЛУБОКИЙ РАЗБОР ACL И `vaulter-azguard` ДЛЯ FLEXCRM:**
  - Движок `Vaulter\Drive\Access\AccessResolver` (`final`, незаменяемый). 2 дорожки: (1) per-node `v_node_grants` (`Item | Subtree`, `expires_at`), (2) host `PermissionDriver` SPI (строго **node-blind** — получает только `AccessScope` уровня Drive/workspace).
  - 12 битовых прав (`View` ≠ `Download`), **закрытый hardcoded `RoleRegistry`**: `previewer`, `reader`, `commenter`, `writer`, `organizer`, `owner`. Создатель узла не получает неявного `owner`.
  - **Алгоритм разрешения — строго монотонное объединение (НОЛЬ DENY-ГРАНТОВ):** `PermissionDriver::override()` (единственный deny — строго на уровне Drive, не узла!) → обход предков до первого `inherit_grants = false` → побитовое `OR` всех совпавших грантов для `$driver->subjectsFor($actor)` + `$driver->resolve()`. **Исключить 1 конкретного сотрудника из публичной папки отдела невозможно без разрыва наследования (`restrictInheritance($folder, Empty)`) и явной перевыдачи остальным!**
  - **Критические ограничения `vaulter-azguard`:**
    1. `AzGuardPermissionDriver` реализует **`NonEnumeratingPermissionDriver`**: `subjectsFor($actor)` возвращает **только `[Subject::ofModel($actor)]`**! Попытка выдать грант на папку для `role`, `team` или `department` бросает `UnenumerableGrantSubjectException` (или молча не работает в prod). FlexCRM **обязан** наследовать `AzGuardPermissionDriver` и реализовать `EnumeratesRoleSubjects`, возвращая `[user, company, department(s), team(s), role(s)]`.
    2. `RegisteredSubjectType` требует, чтобы каждый `subject_type` в `v_node_grants` резолвился в реальную Eloquent-модель через morph map (синтетические строки вроде `"everyone"` отклоняются на REST).
    3. Из-за node-blind природы `PermissionDriver` метод `AzGuardGuard::hasScopedPermission($actor, $perm, $entity)` не вызывается `AccessResolver`.

---

#### C2. `vaulter-collaboration` (`/home/vostrikov/projects/packages/vaulter-collaboration`)
- **Артефакты:** `axiomasoft/vaulter-collaboration` (`Vaulter\Collaboration\`, `HocuspocusCollaborationDriver`), Node 26 сайдкар `@vaulter/collaboration-hub` (Hocuspocus v4 `>=4.9.0`, `yjs >=13.6.33`, WS `:1234`, mgmt `127.0.0.1:1235`), `@vaulter/vue-collaboration`.
- **Таблицы БД (6):** `v_collaboration_heads`, `v_collaboration_updates` (`bytea`), `v_collaboration_receipts`, `v_collaboration_permission_versions`, `v_collaboration_client_ids`, `v_collaboration_commands`.
- **Ключевые механизмы:**
  - Протоколо-нейтральный live-журнал (`yjs/2`, `univer-sheets/1`). Режимы `buffered`, `durable`, **`strict_profile=true`** (обязателен для совместной работы Человек + ИИ: отключает Redis для данных документа, делит Yjs `clientID` по `2^31` — `[1..2^31-1]` сервер/ИИ, `[2^31..2^32-1]` браузеры; L7 sticky routing по `hash(document_id)` + PG writer lease 15с + Redis Control-Only Pub/Sub `vaulter:collab:control`).
  - HS256 JWT (`VAULTER_COLLAB_JWT_KEYS`, TTL `<=300s`, **обязан отличаться** от `VAULTER_COLLAB_WEBHOOK_SECRET` по `SecretsInvariant`), проверка Origin (`VAULTER_COLLAB_ALLOWED_ORIGINS`), защита awareness от спуфинга (`createPresenceGuard`).
  - Мгновенный отзыв доступа: `PermissionVersionSink` инкрементирует `v_collaboration_permission_versions` → `ControlConsumer` шлёт `revoke_subject` (WS close codes `4001`/`4403`/`4409`/`4412`). При чтении `PermissionVersions::current($driveId)` читаются `['drive:<id>', 'global']` вместе (учитывать в SQL-гвардах!).
- **Ловушки:** **8-файловый UUID-баг** (см. Блокер 8, исправляется в Edufy P3.1).

---

#### C3. `vaulter-sheets` (`/home/vostrikov/projects/packages/vaulter-sheets`)
- **Артефакты:** `axiomasoft/vaulter-sheets` (`Vaulter\Sheets\`, DocumentType `vaulter/spreadsheet` v2), `@vaulter/sheets-runtime` (Node 26 headless Univer OSS 1.5.2, HTTP `:3100` или CLI; изоляция `child_process.fork` + перезапуск каждые 50 задач + опциональная кросс-проверка IronCalc), `@vaulter/sheets-realtime` (Node 26 WS `:3101`, `univer-sheets/1`), `@vaulter/sheets-vue`, `@vaulter/sheets-tiptap` (`WorkbookReference` — живой диапазон таблицы внутри текстового документа!).
- **Таблицы БД (11):** `v_sheets_commands`, `v_sheets_exchange_jobs`, `v_sheets_exchange_admissions`, `v_sheets_realtime_links`, и 7 реляционных проекций (`v_sheets_projection_{builds,heads,sheets,tables,columns,rows,cells}`).
- **Механика и лимиты:**
  - Гибридное хранение: `<=512 KiB` inline в `v_document_payloads`, до `32 MiB` в CAS `v_blobs`.
  - 17 команд (`WorkbookCommand`), политики конкурентности `exact_base`, `rebase_cells`, `revalidate_by_id`; проверка RFC 8785 SHA-256 до коммита; вызов runtime строго **вне DB TX**.
  - XLSX/CSV обмен (`sheets-exchange` очередь, streaming `fflate`+`saxes`+`yauzl`, Zero-Pro, удаление внешних ссылок и DDE/CALL/EXEC).
  - Лимиты: 64 команды/батч, 10k ячеек/команда, 20s calc / 25s PHP timeout, 32 MiB snapshot, 32 peers/room, 1024 sockets/process.
- **Пробелы и ловушки для FlexCRM:**
  1. **Нет Projection Builder:** 7 таблиц `v_sheets_projection_*` созданы, но проектор ещё не отгружен — чтение диапазонов синхронно декодирует JSON-снапшот.
  2. **Conditional Formatting Shift Gate:** Univer 1.5.2 блокирует структурные вставки строк/колонок при наличии условного форматирования.
  3. **Конфиг-ловушки:** `vaulter-sheets.realtime.url` отдаётся браузеру (должен быть публичный WSS URL, отдельный от внутреннего `:3101`); `exchange.formats` — строго PHP `list<string>`; CSV требует нейтрализации OWASP CWE-1236 (`=`, `+`, `-`, `@`, `\t`, `\r`); **8-файловый UUID-баг** (Edufy P3.1).

---

#### C4. `vaulter-editor-pro` (`/home/vostrikov/projects/packages/vaulter-editor-pro`)
- **Артефакты:** `axiomasoft/vaulter-editor-pro-review` (`Vaulter\EditorPro\Review\`), `axiomasoft/vaulter-editor-pro-exchange` (`Vaulter\EditorPro\Exchange\`), `@vaulter/editor-pro-docx` (Zero-Pro OOXML), `@vaulter/editor-pro-vue`.
- **Таблицы БД (6):** `v_document_revision_pins`, `v_document_comment_anchors` (UTF-16 + Yjs relative positions), `v_document_suggestions` (текстовые и структурные правки + `SuggestionJournalBridge`), `v_document_comment_states`, `v_document_exchange_jobs`, `v_document_sections`.
- **Рантайм:** **Нет постоянного Node-демона** — очередь `RunDocxExchangeJob` запускает **`node packages/docx/dist/cli.js` локально через `symfony/process`** (Node 26 обязан быть в PHP worker-образе!). 5 OOXML-профилей, `DocxZipArchiveGuard` (2k entries, 50 MiB, 100x ratio).
- **КРИТИЧЕСКИЕ ПРОБЕЛЫ ДЛЯ FLEXCRM (договоры / сметы / акты, официально в P2 backlog):**
  1. **Нет шаблонов / merge-переменных (`{{deal.amount}}`, табличных циклов)** — нет серверной генерации договоров/актов из данных CRM.
  2. **Нет экспорта в PDF (и ODT/EPUB)** — только DOCX (и HTML/MD в `vaulter-documents`). Для печатных/подписанных PDF-договоров нужен отдельный PDF-рендерер (Chromium/Gotenberg/Typst/LibreOffice) с сохранением результата в Vaulter Drive.
  3. **Нет визуальных разрывов страниц / пагинации** в TipTap-схеме.
  4. **Нет нормализации Office Paste** (Word/Excel/Google Docs).
  5. **Нет `@mentions`, непрочитанных и outbox-уведомлений в комментариях.**
  6. **Нет защиты разделов от человека:** `ContentProtectionPolicy` проверяется только в `vaulter-ai`, но не в редакторе/хабе для пользователей с правом `Edit`.
  7. **UUID-баг:** `ExchangeOperations.php:966-968` обнуляет не-int `tenant_id` (фикс в Edufy P3.1).

---

#### C5. `vaulter-ai` (`/home/vostrikov/projects/packages/vaulter-ai`)
- **Артефакты (6 PHP + Vue + Python):** `vaulter-ai-core` (`Vaulter\Ai\Core\`), `vaulter-ai-documents` (`SingleTextOwner`, `TextProjectionOutboxConsumer`, `ProposalSuggestionBridge`), `vaulter-ai-sheets` (`SheetCommandOwner`), `vaulter-ai-collaboration` (`LiveTextCommandOwner`), `vaulter-ai-laravel-ai` (`laravel/ai ^1.3`), `vaulter-ai-agentools` (`agentools/sdk ^1.0`: `OfficeToolDescriptorRegistry`, `OfficeToolPort`, `AgenToolsOfficeExecutor`), `@vaulter/ai-vue`, Python `vaulter-office-client`.
- **Таблицы БД (20 `v_ai_*`):** 10 протокольных (`v_ai_read_tokens`, `v_ai_search_{pages,items}`, `v_ai_proposals`, `v_ai_proposal_payloads` AES-256-GCM+AAD, `v_ai_owner_routes`, `v_ai_dispatches` — **внимание: НЕТ столбца `tenant_id`!**, `v_ai_runs`, `v_ai_run_inputs`, `v_ai_run_steps`), 6 чата/секретов (`v_ai_chat_{sessions,messages,events}`, `v_ai_tool_calls`, `v_ai_channel_sessions`, `v_ai_provider_secrets`), 4 индекса/команд (`v_ai_text_commands`, `v_ai_text_command_evidence`, `v_ai_text_projection_heads`, `v_ai_text_blocks` с GIN `to_tsvector('simple', search_text)`).
- **Office Protocol v1 (`POST /api/vaulter-ai/v1/operations`):** 7 ограниченных операций: `office.search` → `office.read` (лимит 20 строк / 16 KiB, `read_token` 900с) → `office.describe` → `office.prepare` (зашифрованный proposal + SHA-256) → утверждение человеком (зеркалируется в `v_document_suggestions`!) → `office.commit` (идемпотентный `command_id`) → `office.status` / `office.verify`. Делегирование при cross-user approval выполняется **строго с правами инициатора** (`ApprovedCommandContextResolver`), без эскалации прав ревьюера.
- **КРИТИЧЕСКИЕ ПРОБЕЛЫ И ЛОВУШКИ ДЛЯ FLEXCRM:**
  1. **Нет MCP-сервера/клиента** — нужен тонкий адаптер поверх `Office` / `OfficeToolDescriptorRegistry` (через `knowkit/mcp-bridge`).
  2. **Нет векторного/семантического поиска (RAG)** — только PG `simple` FTS без стемминга (для RAG используется `knowkit`).
  3. **Узкий охват индексации:** `IndexText` индексирует **только** узлы `paragraph`/`heading` в `vaulter/rich-text`; **не индексирует** Markdown, таблицы внутри rich-text, ячейки Sheets и бинарные PDF/DOCX/XLSX.
  4. **Только 4 встроенных мутации:** `text.replace_exact@1`, `text.insert_block@1`, `text.delete_block@1`, `sheet.fill_formula@1`. При этом live (`journal`) документы поддерживают **только `text.replace_exact@1`**, а live (`journal`) таблицы — **ноль AI-записей** (`SheetCommandOwner` требует `snapshot`).
  5. **Эксплуатационные ловушки:** `AiDocumentsSchema::assertSameConnectionAsCore()` требует единое БД-подключение с `vaulter`; `VaulterPluginActivationGate` — process-global (для per-tenant гейтинга нужны 4 runtime-барьера: HTTP middleware, `HostPolicy` с обоими `input/outputCostMicrosPerMillion`, 2 декоратора `CollaborationProtocolDriver`, `LlmPort`+`ResumableOfficeExecutor`); для фонового `ResumeOfficeRun` нужна отдельная таблица `v_ai_run_delegations` (не класть токен в `v_ai_runs.input`!); SSE держит 1 FPM worker на поток + PG `LISTEN/NOTIFY` в `ChatEventWakeup` несовместим с PgBouncer transaction pooling.

---

### Группа D: Comms & Internal Social

#### D1. `chatom` (`/home/vostrikov/projects/packages/chatom`)
- **Субпакеты (7 PHP + 1 интеграция + 6 npm, MIT, PHP `8.4–8.5`, Laravel `^13.0`, PG 18 / MySQL / SQLite, Packman `0.1.1`, 5 382 теста, 90.17% line / 99.93% type cov):**
  - `axiomasoft/chatom` (`Chatom\`, 1 027 PHP файлов) + `@axiomasoft/chatom` (`.`, `./vue`, `./react`, `./widget`)
  - `chatom-attachments` (`Chatom\Attachments\`), `chatom-forum` (`Chatom\Forum\`, 221 файл — категории, теги, топики, Wilson-рейтинг, trust levels), `chatom-poll`, `chatom-voice-message` (`ffprobe`/`ffmpeg`, 64 пика, макс 300с), `chatom-webhooks` (Standard Webhooks, DLQ), `chatom-testkit`
  - `agentools/chatom` (`integrations/agentools-chatom`, `AgenTools\Chatom\` — типизированные AI-узлы `agentools.ai-citation` v3, `artifact-ref` v2, `action-ref` v2, `response` v1)
- **Таблицы БД (36 `chatom_*` по умолчанию, префикс настраивается per-space, синхронизация `chatom:schema:sync`, запрет `ALTER` чужих таблиц O1–O8):**
  - Core (15): `chatom_space_state`, `chatom_schema_registry`, `chatom_channels`, `chatom_members`, `chatom_messages` (структурированный JSON `content` + `body`, `parent_id`, `thread_root_id`, `reply_to_id`, `quoted_message_id`, `revision`, `client_message_id`), `chatom_reactions`, `chatom_pins`, `chatom_mentions`, `chatom_message_hides`, `chatom_receipts`, `chatom_outbox`, `chatom_outbox_deliveries`, `chatom_agent_reply_slots`, `chatom_agent_reply_changes`, `chatom_audit_records`.
  - Add-ons (21): `chatom_attachments` (1), `chatom_webhook_{endpoints,deliveries}` (2), `chatom_polls`/`chatom_poll_votes` (2), `chatom_forum_*` (16).
  - ID стратегии per space: `uuid7` (default, обязателен для детерминированного UUIDv5 `openDirect()`), `ulid`, `bigint`.
- **Ключевые конфиги (`config/chatom.php`) и SPI:**
  - `route.{enabled,core_enabled,prefix,middleware,endpoints}` — **внимание: `endpoints` по умолчанию `[]`, нужно явно включить `['presence', 'typing', 'search']`!**
  - `actors.{user_model,providers}`, `drivers.{broadcast: null|echo|redis, storage, push, search: null|database, presence}`, `spaces` (**строго плоский список FQCN** для `config:cache`), `channel_types` (`messaging`, `team`, `support` — кастомные классы регистрируются через `PluginRegistrar::channelType()`), `tenancy.context` (`TenantContext`), `http.space_selector`.
  - Плагины: **`ExtensionPlugin` + `Chatom\Plugins\Contracts\ChatomExtension`** (старый `Chatom\Plugins\Contracts\Plugin` удалён!). Нативные хуки для ИИ-ботов: `Agent`, `DurableAgentHandler`, `AgentTrigger` (`MentionTrigger`, `CommandTrigger`, `DirectChannelTrigger` и др.).
  - `ChatomPanelProvider` (`chatom.core`) — это админская панель настроек, НЕ UI-панель комментариев.
- **Оценка и пробелы для FlexCRM:**
  1. **Корпоративный мессенджер (DM, каналы, треды):** Отличная готовность 1.0 (`team` preset, `openDirect()`, структурированные `@mentions`, реакции, пины, RFC 9457, OpenAPI/AsyncAPI, готовые Vue/React/WebComponent виджеты).
  2. **Контекстные обсуждения сущностей (Задачи, Сделки, Лиды, Документы):** Реализуется через Spaces (`crm_tasks`, `crm_deals` или единый `crm_discussions` с `withoutMembers()` и кастомным `CrmEntityChannelPolicy`), но **нет встроенной полиморфной таблицы `(entity_type, entity_id) ↔ channel_id` и трейта `HasDiscussion`** — их создаёт FlexCRM.
  3. **Realtime (Reverb/WS):** Выравнивать имена каналов по `DefaultChannelNamer`; при отзыве участника REST закрывается мгновенно, но открытая WS-подписка Reverb живёт до реконнекта/`disposition: clear`.
  4. **Tenancy:** `TenantContext` **не добавляет `tenant_id` в SQL** — отлично сочетается с L1 DB-per-tenant, но для L2-изоляции внутри БД нужны кастомные политики/Spaces.
  5. **GDPR / Retention / Forum пробелы:** Нет оркестратора пользовательского GDPR-стирания (`MessagePurgeMemberV2` — только per-message хук), нет авто-TTL сообщений и нет pruner для `chatom_agent_reply_slots/changes`; в `chatom-forum` не реализована премодерация `approval-hold`.
  6. **Composer-ловушка:** в `options.versions` обязательно указывать **`"axiomasoft/chatom": "1.0.0"`**.

---

#### D2. `sockit` (`/home/vostrikov/projects/packages/sockit`)
- **Субпакеты (5, Proprietary, Pre-1.0 Alpha `0.1.x-dev`, PHP `8.4`, Laravel `^13.0`, PG 16+ required, Packman `0.1.2`, 406 test files, ZERO HTTP/UI):**
  1. `axiomasoft/sockit` (`SocKit\`, 206 файлов) — 4 kernel-таблицы на панель (`<prefix>{surface_instances,receipts,outbox,tombstones}`).
  2. `axiomasoft/sockit-groups` (`SocKit\Groups\`, module `sockit.groups`) — `groups`, `group_members`.
  3. `axiomasoft/sockit-posts` (`SocKit\Posts\`, module `sockit.posts`) — `posts`, `post_revisions`.
  4. `axiomasoft/sockit-reactions` (`SocKit\Reactions\`, module `sockit.reactions`) — `reactions`, `reaction_counts`.
  5. `axiomasoft/sockit-testkit` (`SocKit\Testkit\`).
- **Схема и конфиг (`config/sockit.php`):** Consumer-owned генерация PG-миграций и `PanelModel` через `sockit:make-panel --modules=sockit.posts,sockit.groups` (строго полные ID модулей!) + `sockit:panel:migrations`. Конфиги: `storage.deployments`, `events.*`, `ids.strategy: uuid7`, `panels`, `surfaces`, `modules.enabled`, `resolvers` (**все по умолчанию `null` — fail-closed!**), `privacy.floor`, `relay.handles`.
- **Механика:** `Panels` (изоляция хранилища) → `Surfaces` (точки привязки `SurfaceKindId` строго dotted kebab-case без `_`, с incarnation tombstones) → fail-closed `AudienceGate` (`Scope: Direct | Group | Contour | Platform | Public` + `PrivacyFloor`) + **8+ обязательных host-SPI** (`TenantResolver`, `ActorContextResolver`, `ActionAuthorizer`, `AudienceResolver`, `SurfaceAudiencePolicy`, `TargetResolver`, `TargetWriteFence` на том же PG-соединении, `GroupMembershipResolver`, `MediaResolver`, `ContentSafety`). Мутации требуют `CommandEnvelope` + `PayloadDigest` + CAS `expectedRevision`.
- **Критические ловушки и пробелы для FlexCRM:**
  1. **Зрелость Pre-1.0:** Фазы P6 (реальный хост), P7/P8 (мост комментариев в Chatom/Forum), P9 (полное GDPR-стирание и release sign-off) **не закрыты**.
  2. **Ноль HTTP / UI / Realtime / Комментариев:** Нет контроллеров, нет Reverb-вещателя (нужен `OutboxConsumer`), нет комментариев (намеренно исключены по D14 — требуют связки `post_id ↔ chatom_channel_id`, которой ещё нет!).
  3. **Функциональные ограничения корпоративной ленты:** `Posts::feed()` — строго хронологический по **одной** surface (нет сводной кросс-групповой ленты «Моя лента», нет закрепления объявлений, нет трекинга «обязательно к прочтению», нет FTS и `@mentions`).
  4. **Ловушки интеграции:** `ActionAuthorizer` обязан разрешать `'sockit.events.deliver'` для `Worker` + `Service|System` (иначе сломается `OutboxRelay`); `EventEnvelope` использует `$event->eventType` и `$event->payload['post']`; `Posts::erase` обязан ставить `body = NULL` (CHECK `body_retained`) без перезаписи `post_revisions.action`.
  5. **Альтернатива для быстрого MVP:** Для быстрого старта с готовым UI и зрелостью 1.0 корпоративную ленту/объявления можно временно поднять на `chatom` (`announcement` channel type + `chatom-forum`), либо принять pre-1.0 статус `sockit` + закрыть 4 Edufy PRs и достроить HTTP/Chatom-мост.

---

### Группа E: AI, MCP, RAG & Governed Egress

#### Критическое архитектурное разграничение: `agentools` vs `agenthub` vs `knowkit/mcp-bridge` vs `corex-tools`

| Критерий | **`agentools`** (`edufy/.private/agentools-platform`) | **`agenthub`** (`packages/agenthub`) | **`knowkit/mcp-bridge`** (`packages/knowkit`) | **`corex-tools`** (`packages/corex`) |
|---|---|---|---|---|
| **Стек и формат** | PHP (`>=8.3`, Laravel `^12` — нужен bump до 13) + Dart; библиотека | **Rust** (Axum 0.8 + PG 17 + `bwrap`); внешний микросервис | PHP (`>=8.3`, фреймворк-независимая); библиотека | PHP (`>=8.4 <8.6`, Laravel `^13`); пакет CoreX поверх `corex-operations` |
| **Основная задача** | Внутренний AI Agent Runtime: `ToolPort`, 2-step `ConfirmationService`, идемпотентность, бюджеты, disclosure-границы, Chatom AI-транскрипт | Мульти-провайдерный пул CLI/HTTP LLM-агентов (Grok/Codex/Agy/Claude/Gemini + OpenAI fallback), PAMWS-квоты, `bwrap`-анализ Excel/XML/PDF/смет | **Reusable Stateless PHP MCP Server (`2026-03-26`)** + Progressive-Discovery MCP Client + boundary-free схемы | Единый `OperationInvoker` для REST `/api/v2` + OpenAPI + **MCP (`2025-11-25`)** с contract-hash fencing и read-only guard |
| **Модульный PHP MCP Server?** | **НЕТ** (MCP-компаньон только на Dart: `agentools_mcp_dart`) | **НЕТ** (`/mcp` `2025-03-26` хардкодит 4 gateway-тула: `list_models`, `get_job`, `get_job_result`, `chat_completions`) | **ДА** (`StatelessMcpServer` + `CanonicalToolRegistry` + `McpTool` + `ResourceTemplateHandler` + `DirectivePromptHandler`) | **ДА** (`McpToolEndpoint` поверх `OperationHandler` из `corex-operations`; только tools, версия `2025-11-25`) |
| **Per-user CRM RBAC / Confirmation** | **ДА** (`HostAuthorization` + 2-step `ConfirmationService` + `CommitAuthorizer` + `DisclosurePolicy`) | **НЕТ** (грубые tenant API-ключи `sk-agenthub-*` со scopes) | **ДА** (`McpScopeAuthenticator` до парсинга args; запрет `tenantId`/`actorId`/`scope` в аргументах LLM!) | **ДА** (`ToolPolicy::{discover,invoke}` + `ToolExecutionGuard` approval hook) |
| **Рекомендуемая композиция в FlexCRM** | **Движок исполнения и безопасности** CRM-действий агентов (подтверждения, идемпотентность, бюджеты, защита от утечек) | **Опциональный сайдкар инференса и тяжёлого парсинга** (подключается как `ModelTransport` / `LlmPort` и воркер для смет/Excel) | **Единая MCP `2026-03-26` точка входа** FlexCRM (через Packman-слот модулей, делегирующая вызовы в `agentools` `ToolPort`) | Альтернатива или источник паттернов REST↔MCP паритета (при выборе одного протокола не дублировать два MCP-сервера!) |

---

#### E1. `agenthub` (`/home/vostrikov/projects/packages/agenthub`)
- **Архитектура (Rust Edition 2024, `rustc 1.99.1`, Apache-2.0, 7 crates / 108 `.rs` файлов, Axum 0.8, `embacle =0.48.1`, PG 17 `sqlx`):**
  1. `agenthub-core`: `JobContext`, `AccountPolicy`, `EligibilityMatrix`, 4-уровневый `PresetCompiler`, планировщик квот **PAMWS** (окна 5ч/7д, `w_7d=0.65`, `w_5h=0.35`, `urgency_cap=3.5`), `ResponseValidator`.
  2. `agenthub-db`: PG 17, 5 миграций (`0001..0005`), аренда аккаунтов `FOR UPDATE SKIP LOCKED`, `lock_timeout = 2s`, fencing `generation`.
  3. `agenthub-sandbox`: `bubblewrap` (`bwrap`) профили (`login`, `ingest` с `--unshare-net`, `doc_read` RO, `workspace_compute`) + Linux cgroup v2 (`strict_v2`/`fallback_pgroup`).
  4. `agenthub-runners`: CLI-раннеры **`grok`**, **`codex`** (`exec` и warm `app-server`), **`agy`**, **`claude`**, **`gemini`** + `HttpFallbackContextBuilder` (`openai_compatible` с обязательной таблицей `[http_pricing]` — отклоняет модели без цены!), `WarmWorkerRegistry` (строго на 1 `job_id`), `SmetaRepairExecutor`.
  5. `agenthub-auth`: headless CLI OAuth (`device_code`, `loopback_relay`, `pty_code_paste` с OSC-фильтром), `secret_ref` (`env:`/`file:`).
  6. `agenthub-ingest`: подпроцесс `ingest-worker` в `bwrap --unshare-net`: ZIP/OLE/XXE-защита, `calamine =0.26.1` (`.xlsx/.xls/.xlsb` unmerge + `formula_audit.json`), `quick-xml` (`.xml/.gge`), клиент `docling-ocr`, **`SmetaValidator`** (РФ стройсмета 421/пр на `rust_decimal`) + `SmetaGuardrail`.
  7. `agenthub-server`: OpenAI-совместимый API (`/v1/chat/completions`, `/v1/responses`, `/v1/models`, `/v1/files`, `/v1/documents/analyze` `sync|sse|async`, `/v1/jobs/*`, `/v1/webhooks`), `/mcp` (`2025-03-26`, 4 хардкод-тула), `/admin/api/*` (за Nginx+mTLS), `/metrics` (Prometheus без PII).
- **Таблицы БД (15):** `cli_accounts`, `account_leases`, `account_quota_windows`, `auth_sessions`, `attempt_usage_log`, `api_clients`, `agent_presets`, `uploaded_files`, `execution_jobs`, `execution_attempts`, `webhook_endpoints`, `webhook_outbox`, `webhook_signing_secrets`, `ws_tickets`, `execution_node_events`.
- **Роль и границы в FlexCRM:** Сайдкар пула LLM-подписок/fallback-маршрутизации и изолированного разбора тяжёлых Excel/XML/PDF (в т.ч. готовый движок для будущего строительного вертикального приложения — 421/пр!). Не является Laravel-пакетом, не заменяет `agentools` и не является модульным MCP-сервером.

---

#### E2. `agentools` (`/home/vostrikov/projects/edufy/.private/agentools-platform`)
- **Субпакеты (6 PHP = 758 файлов + 2 Dart, Proprietary, L3 spec `2026-09`, PHP `>=8.3`, Laravel `^12.0` [блокер L13!], PG required, без Packman):**
  1. `agentools/sdk` (`php/`, `AgenTools\`, 148 файлов): `ToolPort`, `ToolDescriptorRegistry`, `LlmPort`, `ScenarioRunner`, `ConfirmationService`, `IdempotencyCoordinator`, `ActionReducer`/`ActionJournal`, `EventStore`, `PdoPostgres*`.
  2. `agentools/platform-core` (`AgenToolsPlatform\Core\`, 401 файл): Actions (lifecycle, confirmation, cancellation, effect recovery), Budgets, Context/History/Memory + tombstones, Model Routing/Qualification/Cache, Profiles/Skills, `AdvanceRun`, Security/Disclosure, Usage accounting.
  3. `agentools/platform-laravel` (`AgenToolsPlatform\Laravel\`, 83 файла): Octane-safe `HostBindings`, `Executor`, `Definitions`, `Plugins` (строго untrusted context-data `Fragment` в `Phase::ContextData`), CLI (`Doctor`, `InspectRun`, `Prune`, `Reconcile`, `Recover`, `Relay`, `RunInput`).
  4. `agentools/platform-postgres` (`AgenToolsPlatform\Postgres\`, 91 файл): 12 базовых миграций + 8 схем подсистем.
  5. `agentools/platform-model-adapter` (`AgenToolsPlatform\ModelAdapter\`, 24 файла): стриминг `StreamMachine` + `IOControl` + `CurrentGuard` (**сейчас только `Anthropic\Transport`**!).
  6. `agentools/platform-chatom` (`AgenToolsPlatform\Chatom\`, 11 файлов): `NativeHistory`, `TextComposition`, `TextResponsePublisher` к `agentools/chatom`.
  7. `dart/agentools` + `dart/agentools_mcp_dart` (MCP только на Dart).
- **Таблицы БД:**
  - Core (`0001..0012`, 33 табл.): `inbox`, `sessions`, `turns`, `runs`, `run_steps`, `responses`, `instances`, `action_submissions`, `invocation_{intents,results}`, `effect_intents`, `proposal_map`, `confirmation_{previews,proofs,consumed_tokens}`, `delivery_{controls,intents,receipts}`, `outbox`, `payload_{refs,holds,materializations,access_audit}`, `derived_{payloads,cleanup_receipts}`, `input_source_bindings`, `source_{fences,invalidation_receipts}`, `operator_operation{s,_receipts}`, `usage_versions`, `agentools_event{s,_streams}`.
  - Подсистемы (`src/*/schema.sql`): Accounting (`accounting_{reservation,usage,operation,export,quarantine}`), Routing/Qual/Cache (`deployment_{catalog,qualifications,emergencies,traces}`, `qualification_{heads,pins,policies,snapshots,audit}`, `model_cache_{entry,fence,warm,delete}`), Context/History (`context_snapshots`, `history_source_pins`, `derived_{refs,runs}`, `source_{edges,tombstones}`, `historical_source_markers`, `{summary,working}_{heads,versions}`), Profiles (`profile_{bundles,assignments,commands,session_heads,session_versions}`) + 4 Laravel definitions (`{{instances,mutations,pins,schema_versions}}`).
- **Ключевые SPI:** `ToolDescriptorRegistry`, `ToolPort` (эталон — `vaulter-ai-agentools`), `ConfirmationService` / `ConfirmationAuthorizer` / `CommitAuthorizer`, `HostAuthorization`, `BoundaryGuard`, `DisclosureAuthority` / `DisclosurePolicy` / `DisclosureStream`, `Router`/`ModelTransport`, `UsagePort`/`BudgetPort`.
- **Пробелы для FlexCRM:**
  1. `agentools/platform-laravel` требует `laravel/framework: ^12.0` → нужен апгрейд до `^13.0`.
  2. Нет PHP MCP-сервера → комбинировать с `knowkit/mcp-bridge`.
  3. `agentools-model-adapter` поддерживает только Anthropic → добавить OpenAI-compatible / AgentHub `ModelTransport`.
  4. Нет Packman-интеграции (`AgenToolsServiceProvider` отключает auto-discovery, ручной `HostBindings`).
  5. В `agentools-laravel/src/Host/EducationApi.php` присутствуют артефакты Edufy → очистить/вынести.

---

#### E3. `knowkit` (`/home/vostrikov/projects/packages/knowkit`)
- **Субпакеты (11 PHP + Python 3.12 worker, Proprietary, 429 test files, PG 16/17/18 + optional `pgvector`, без Packman):**
  1. `knowkit/core` (`KnowKit\`, 551 файл, PHP `>=8.3`, **zero Composer deps**): мульти-тенантные КБ, DAG коллекций, иммутабельные источники/ревизии/IR (`segments/pages/blocks/assets/chunks`), PG lexical FTS, publication snapshots, disclosure, citations, durable jobs, **полноценное GDPR-удаление/purge**, layer DAG, `catalog_mounts` (cross-tenant RO mounts), concept edges, `bin/knowkit`.
  2. `knowkit/answer` (`KnowKit\Answer\`, 87 файлов): `GroundedAnswerService`, `CitationValidator`, `OpenAiCompatibleTransport`, durable invocation ledger.
  3. `knowkit/pgvector` (`KnowKit\PgVector\`, 12 файлов): `vector`, `halfvec`, `binary` квантование + итеративные сканы.
  4. `knowkit/context-compilers` (18 файлов): `PromptCacheCompilerInterface`, citation aliases, `ContextFormatCodec`.
  5. **`knowkit/mcp-bridge`** (`KnowKit\Bridge\Mcp\`, 20 файлов): **Stateless PHP MCP `2026-03-26` Server** (`StatelessMcpServer`, `CanonicalToolRegistry`, `McpScopeAuthenticator`, `ResourceTemplateHandler`, `DirectivePromptHandler`, 5 базовых KB-тулов) + Progressive-Discovery MCP Client (`McpToolCatalogLayer`) + External MCP Source Connector.
  6. `knowkit/http` (27 файлов), `knowkit/laravel` (`^12.0` **[блокер L13!]**, 16 файлов, opt-in `KnowKitManager`), `knowkit/chatom` (PHP `>=8.4`, **`illuminate/contracts ^13.0`**, 21 файл — `KnowKitDurableAgentHandler` реализует Chatom `DurableAgentHandler`!), `knowkit/agentools-bridge` (11 файлов), `knowkit/distill` (R0 Outline / R1 Digest / R2 Proposition + `@@ATOM_N@@`), `knowkit/training-export` (fail-closed `training_allowed` + `StrictRegexPiiRedactor`), `python/knowkit-worker` (Python 3.12 offline Docling + Tesseract EN/RU OCR).
- **Таблицы БД (64):** 49 в `001_metadata.sql` (`tenants`, `knowledge_bases`, `collections`, `collection_closure`, `sources`, `source_versions`, `document_revisions`, `documents`, `segments/pages/blocks/assets/chunks`, `lexical_documents` GIN, `publication_snapshots`, `jobs`, `selections`, `citations`, `deletion_tasks/attempts`, `tombstones`, `outbox/inbox`, `reconciliation_*` и др.) + 7 в `002_layers_artifacts_graph.sql` (`directive_artifacts`, `layer_{definitions,stacks}`, `catalog_mounts`, `resolution_{manifests,artifacts}`, `concept_edges`) + 6 в `pgvector` (`embedding_{requests,receipts}`, `vector_generations`, `vector_documents{,_halfvec,_binary}`) + 2 в `answer` (`knowkit_answer_{payloads,invocations}`).
- **Конфиг (`config/knowkit.php`):** полностью opt-in и fail-closed (`default`, `instances`, `migrations.publish: false`, `commands.enabled: false`).
- **Ключевая ценность и пробелы для FlexCRM:**
  - **Синергия с Vaulter + CRM + Chatom:** Vaulter владеет редактируемыми файлами/документами → KnowKit индексирует иммутабельные снапшоты (PDF/DOCX/SOP/транскрипты) с lexical + `pgvector` + R0/R1/R2 и перепроверяет ACL при disclosure → `KnowKitDurableAgentHandler` отвечает в Chatom с проверяемыми цитатами; `catalog_mounts` шарит глобальные/корпоративные базы знаний без дублирования эмбеддингов.
  - **Уникальный актив — `knowkit/mcp-bridge`:** `CanonicalToolRegistry` **запрещает** `tenantId`, `actorId`, `scope`, `grants`, `hostScopeHash` в аргументах тулов (защита от спуфинга со стороны LLM), отклоняет float (`non_integer_number`), проверяет JCS и SHA-256 схем — идеальная основа единого модульного MCP-сервера FlexCRM!
  - **Пробелы:** `knowkit/laravel` зафиксирован на Laravel `^12.0` (конфликт с `knowkit/chatom ^13.0`); capacity qualification официально **negative** (`docs/operations/capacity.md` — требуется нагрузочное тестирование под масштабы FlexCRM); избыточен для оперативного CRUD-поиска по сделкам/лидам (для него использовать PG FTS / Meilisearch); Python Docling worker добавляет операционный контур для PDF/OCR (TXT/MD работают на чистом PHP).

---

#### E4. `proxyma` (`/home/vostrikov/projects/packages/proxyma`)
- **Субпакеты (2, Proprietary, Alpha `0.1` / `1.0.x-dev`, PHP `^8.4`, Laravel `^13.0`, PG 17 mandatory, Packman `0.1.1`/`0.1.2`):**
  1. `axiomasoft/proxyma-core` (`Proxyma\`, 386 файлов, `replaces axiomasoft/proxyma`) — Catalog (`Endpoint`, `Route`, `RouteProfile`, `Target`), Policy/Bindings, Mandatory Admission/Queue/Permits, GCRA + Fixed-Window Budgets & Quotas, 4-уровневый Circuit Breaker Health, одноразовый cURL `PhysicalHttpTransport`, Packman Plugin & Panel.
  2. `axiomasoft/proxyma-filament` (`Proxyma\Filament\`, 22 файла, Filament `^5.0` — 9 админ-страниц).
- **Таблицы БД (32 `pxm_*` в 15 миграциях, все с `tenant_key` + составными FK + `COLLATE "C"` lock order):**
  - Catalog & Policy (13): `pxm_endpoints`, `pxm_routes`, `pxm_route_profiles`, `pxm_route_profile_members`, `pxm_targets`, `pxm_shared_route_grants`, `pxm_policy_{heads,revisions}`, `pxm_bindings`, `pxm_binding_revisions`, `pxm_encrypted_secrets`, `pxm_catalog_command_receipts`, `pxm_audit_events`.
  - Admission & Budgets (11): `pxm_operations`, `pxm_demands`, `pxm_demand_scopes`, `pxm_permits` (`reserved → authorized → completed | unknown_after_authorization`), `pxm_attempts`, `pxm_budgets` (GCRA `tat`/`send_tat`, `max_inflight`), `pxm_quota_{windows,reservations}`, `pxm_reservations`, `pxm_reconcile_cursors`, `pxm_temporary_artifacts`.
  - Health (8): `pxm_{profile,route,route_target,target}_health`, `pxm_observations`, `pxm_observation_applications`, `pxm_imported_health_samples`, `pxm_probe_claims`.
- **Конфиг (`config/proxyma.php`):** `safety.{admission,budgets,health}` — все `'mandatory'` (отключить нельзя!), `transactions.{lock_timeout: 2s, statement_timeout: 5s, max_attempts: 3}`, `wire.digest_key`, `tls.{origin_bundles,proxy_bundles}`, `extensions.*`, 9 Artisan-команд (`proxyma:doctor/diagnose/transport-doctor/probe/prune/reconcile` и др.).
- **SPI и гарантии:** `OutboundClient::execute()` (4-way union), обязательные fail-closed `Authorizer` и `TenantContextResolver`, `TransactionCoordinator` + `CommitLatch` (гарантия ноль HTTP/DNS/секретов внутри SQL TX), **12 Extension SPI**, включая **`OwnerAuthority` (Joint Claim: атомарный лок CRM-задачи + квоты Tariffler/Billium + сетевого permit в одной PG TX!)**. Транспорт: чистый `ext-curl`, без переиспользования соединений, HTTP/2 off, без авто-редиректов/ретраев, привязка разрешённого IP (connect-time SSRF protection), SOCKS5h запрещён.
- **Роль и критические ограничения в FlexCRM:**
  - **Идеально для:** обогащения данных, телефонии, мессенджер-шлюзов, платных ERP/внешних API, где нужны строгие per-tenant GCRA-лимиты, прокси-ротация, SSRF-pinning и атомарный Joint Claim с биллингом.
  - **Ограничения:**
    1. **НЕ поддерживает SSE / стриминг токенов** (буферизует весь ответ в `RawResponseBody`, HTTP/2 отключён) — непригоден для стриминговых LLM!
    2. Избыточен (32 таблицы PG) для простых исходящих вебхуков (использовать `chatom-webhooks` / очереди).
    3. Однопопыточный транспорт `sendOnce` (оркестрация ретраев/редиректов — в будущих P5.4/P5.5); `pinnedCertificateSha256` сейчас отклоняется до отправки; квалифицирован на PHP 8.4 + PG 17 (требуется проверка на PHP 8.6 + PG 19).

---

## 4. Единый реестр требуемых Upstream-доработок (PR Backlog)

> **Принцип чистоты upstream:** Любой PR в `/home/vostrikov/projects/packages/*` обязан быть **100% продуктово-нейтральным** (ноль упоминаний `flexcrm`, `edufy`, `school`, `construction`, `RUB`, `44-FZ` и т.п.) и расширять ядро строго через SPI, плагины или конфигурируемые контракты.

### 4.1 Upstream PRs, УЖЕ запланированные в Edufy `plan/packs-int/specs/05` (FlexCRM получает «из коробки» при синхронизации репо)

| Репозиторий | Запланированные изменения в Edufy `specs/05` (P0.4 / P2 / P3.1 / P4.1–P4.6) | Ценность для FlexCRM |
|---|---|---|
| **`tenant`** | PHP `>=8.4 <8.7`, верификация CI на PG 19 (`laravel-scoped`, `ExtensionRef`, `ContextRequestBoundary`) | Снимает конфликт с PHP 8.6 + PG 19 для центрального контура `flex1.ru` |
| **`vaulter`** (`core/media/drive/docs`) | PHP `>=8.4 <8.7`; новый SPI **`Vaulter\Drive\Contracts\Security\NodeDeletionGuard`** + `NodeDeletionCheck` (с in-TX `$ancestorNodeIds`) + `NodeDeletionBlockedException` (HTTP `423`), подключённый во все 5 путей удаления (`TrashNode`, `PurgeNode`, `DeleteDrive`, `PurgeDriveStepAction::finish`, `DeleteFileRevision`) | Закрывает P1-пробел Legal Hold / 402-ФЗ для договоров, актов и первички в FlexCRM |
| **`vaulter-ai`** | PHP `>=8.4 <8.7`; guard `packman.schema.auto_load_migrations` в `OfficeServiceProvider` и `DocumentsAiServiceProvider` | Закрывает блокер `S21` и совместимость с PHP 8.6 |
| **`vaulter-collaboration`** | PHP `>=8.4 <8.7`; **8-файловый фикс `VAULTER_HOST_KEYS=uuid`** (`StrictRoomSchema`, `CollaborationSchema`, `CollaborationHub`, `CommandJournal`, `RoomOwnership`, `CommandActor`, `HubCommandController`, SQL docs) | Устраняет тихий даунгрейд UUID-тенантов из `strict` в `standard` room profile |
| **`vaulter-editor-pro`** | PHP `>=8.4 <8.7`; удаление обнуления не-int `tenant_id` в `ExchangeOperations.php:966-968` | Разблокирует DOCX-обмен для UUID-тенантов FlexCRM |
| **`vaulter-sheets`** | PHP `>=8.4 <8.7`; **8-файловый фикс UUID host keys** (`SheetsSchema`, 3 SQL-шаблона, 3 писателя без `?? 0`, 2 воркера `RunWorkbookCommand`/`RunWorkbookExchange` без `'0'`/`0`) | Разблокирует Excel-таблицы и XLSX-обмен для UUID-тенантов FlexCRM |
| **`tariffler`** | Слияние веток (`core`+`sponsorship`+`quotas`), PHP `>=8.4 <8.7`, PG 19 CI, guard `auto_load_migrations` во всех 3 провайдерах, **D6 total physical lock order** + **7 PRs:**<br>• **PR-1:** `FeatureEvaluation::$attributes`, `CoverageDecision::$meterPolicyRef` & `$evaluatedAttributes`<br>• **PR-2:** `DecideAccess::decideMany(AccessBatchQuery)` (1 `REPEATABLE READ` TX на батч проверок!)<br>• **PR-3:** Ordered multi-pool spillover (`trf_pool_binding_pools`, `rank=1` primary)<br>• **PR-4:** Иерархическая цепочка саблимитов и `coveragePath` (`exact_leaf \| ancestor_hop`)<br>• **PR-5:** `FundingCalendar` (`daily`, `weekly`, `monthly`, `academic_year`)<br>• **PR-6:** `PoolMode::Capacity` + `trf_capacity_allocations`<br>• **PR-7:** Split-phase `prepare*()`/`executePrepared*()` SPI для 4 quota-команд (совместимость с хостовой TX) | Критически ускоряет API/UI-гейтинг (`decideMany`), включает холдинговую делегацию/саблимиты (`PR-4`), AI-кредитный spillover (`PR-3`) и хостовые транзакции (`PR-7`) |
| **`billium`** | • **PR-0 (P0-блокер):** конфигурируемая `billium.schema` + `SchemaQualifier` (29 миграций, 51 runtime-файл, `RuntimeGrants::OBJECT`, **`LockSet.php:133,137`**, **`OnlineDdl.php:48,60,indexStatus()`**)<br>• **PR-1:** Spec `2027-01` + юнит `'credit'` (scale 4) + `contracts-dart`<br>• **PR-2:** Закрывающие документы (`DocumentType::Act`, `DocumentType::UniversalTransfer`), `LegalDocumentIssuer::issueClosingDocument()`, `billium_document_delivery` (`BIGINT` FK) | Разблокирует multi-schema размещение на `flex1.ru`, биллинг AI-кредитов и российские акты/УПД |
| **`commerz`** | PHP `>=8.4 <8.7`, **`brick/math ^1.0`**; multi-seller checkout (`cart_placements` + deferred composite FKs + `order_groups` + `Checkout::placeGroup()` + `checkout.multi_seller_split` + line-attributed split math) | Снимает конфликт `brick/math` и открывает маркетплейс вертикальных приложений с раздельными продавцами |
| **`sockit`** | PHP `>=8.4 <8.7` (`testkit`); **4 PRs:** (1) `Posts::readMany()` с O(1) батч-проверкой, (2) `OutboxResourceGuard` Packman-слот, (3) P9 физическое стирание `Posts::erase` (`body = NULL`, `SubjectEraser`), (4) поддержка не-`public` PG-схемы в `sockit:make-panel`/`panel:migrations` | Закрывает GDPR-стирание и multi-schema размещение ленты |
| **`chatom`** | PHP `>=8.4 <8.7`, Packman `0.1.2`, версия `"1.0.0"`, верификация `auto_load_migrations = false` | Снимает дрейф Packman и конфликт PHP 8.6 |
| **`controllm`** *(NEW repo)* | Создание с нуля в Edufy Phase 2 (`P2.1–P2.4`) + мост `P4.6`: `contracts`, `core`, `tariffler`, `testkit` | Готовый продуктово-нейтральный движок тарификации и COGS ИИ для FlexCRM |

---

### 4.2 НОВЫЕ продуктово-нейтральные Upstream PRs / расширения, специфичные для FlexCRM

| Приоритет | Репозиторий | Предлагаемый чистый Upstream PR / Расширение (без `flexcrm`-специфики) | Обоснование для FlexCRM | Альтернатива (Host vs Upstream) |
|---|---|---|---|---|
| **P0** | **`agentools`** | 1) Апгрейд `agentools/platform-laravel` на Laravel `^12.0 \|\| ^13.0` и PHP `>=8.4 <8.7`; 2) Удалить/вынести Edufy-артефакт `Host/EducationApi.php`; 3) Добавить OpenAI-compatible `ModelTransport` (покрывает OpenAI, DeepSeek, OpenRouter, `agenthub`) в `agentools/platform-model-adapter` | Жёсткий блокер сборки на Laravel 13 и единственная текущая зависимость `model-adapter` от Anthropic | Только Upstream PR (иначе невозможно подключить в L13) |
| **P0** | **`knowkit`** | 1) Апгрейд `knowkit/laravel` с `^12.0` на `^12.0 \|\| ^13.0` (выравнивание с `knowkit/chatom ^13.0`) и PHP `>=8.4 <8.7`; 2) Проверить/выделить экспорт `knowkit/mcp-bridge` (`StatelessMcpServer` + `CanonicalToolRegistry`) для произвольных не-KB `McpTool` (через Packman-слот или композитный реестр) | Жёсткий блокер сборки на L13; делает `knowkit/mcp-bridge` единым PHP MCP `2026-03-26` сервером всех модулей FlexCRM | Версионный bump — только Upstream; Packman MCP-адаптер можно сделать тонким пакетом или в хосте |
| **P0** | **`tariffler`** | 1) Завершить `E7.1`, смёржить `E2.3`–`E4.4` + `E7.1` + `E7.2` в `main` и тегировать `v0.1.0`; 2) Расширить `FundingCalendar` (PR-5) квартальной и годовой периодичностью (`quarterly`, `annual`) | Без слияния веток в `main` отсутствуют `SeatOccupancy`, `StorageGauge`, recovery-тесты; B2B SaaS-тарифы требуют `quarterly`/`annual` | Только Upstream PR |
| **P0** | **`azguard`** | 1) PHP `>=8.4 <8.7` + PG 19 CI; 2) Опциональный SPI-провайдер/плагин **динамических (DB-backed) ролей** и/или контекстного фильтра активной роли (`ActiveRoleCondition` с поддержкой `FiltersAccessQueries`); 3) Поддержка **динамического read-connection resolver** (per-tenant connection clone) для снятия `authority_transaction` в DB-per-tenant | Без этого AzGuard не закрывает ключевые требования брифа FlexCRM: кастомные роли в БД, переключение активной роли и DB-per-tenant чтение | PHP bump — Upstream; динамические роли/active role можно реализовать либо как чистый пакет `azguard-dynamic-roles` (лучше для FlexCMS!), либо хостовым `ProvidesGrants`+`GrantCondition` |
| **P0** | **`vaulter-azguard`** | Добавить опциональный SPI `SubjectEnumerator` (реализация `EnumeratesRoleSubjects`) в `AzGuardPermissionDriver` (вместо жёсткого `NonEnumeratingPermissionDriver` с единственным `Subject::ofModel($actor)`) | Без этого невозможны гранты на папки Vaulter для компаний, отделов, команд и ролей | Либо чистый Upstream PR в `vaulter-azguard` (переиспользуется в FlexCMS), либо сабкласс в хосте |
| **P0** | **`tenant`** | Верификация **`tenant-postgres`** на PHP 8.6 + PG 19 (в Edufy проверяется только `laravel-scoped`, т.к. `tenant-postgres` там запрещён!) + проверка совместимости `product`-stage `Facility` с L2 `SET LOCAL` PG RLS | FlexCRM использует именно `tenant-postgres` для L1 DB-per-account провижининга из `flex1.ru` | Только Upstream (CI + верификация) |
| **P0 / P1** | **`corex`** *(если берутся `corex-operations` / `corex-tools`)* | PHP `>=8.4 <8.7` + PG 19 CI; выровнять версию MCP (`2025-11-25` в `corex-tools` vs `2026-03-26` в `knowkit/mcp-bridge`) — принять единый стандарт, не поднимая два MCP-сервера | Предотвращает дублирование протоколов и конфликт PHP 8.6 при шеринге с FlexCMS | Upstream PR только для cherry-picked субпакетов |
| **P1** | **`vaulter-editor-pro`** | 1) Расширяемый слот шаблонизатора / типизированных merge-переменных (DOCX/TipTap placeholder engine SPI); 2) Опциональный `DocumentExporter` для PDF (делегирующий во внешний рендерер); 3) Опциональная проверка `ContentProtectionPolicy` на write-пути редактора | Критично для генерации CRM-договоров, смет, коммерческих предложений и печатных PDF с защищёнными реквизитами | Можно стартовать в хосте, но лучше сразу вынести в чистые SPI `vaulter-editor-pro` |
| **P1** | **`vaulter-sheets`** | 1) Реализовать проектор для 7 уже существующих таблиц `v_sheets_projection_*`; 2) Встроить опциональную нейтрализацию CSV formula injection (OWASP CWE-1236) в upstream-экспорт | Убирает синхронное декодирование больших JSON-снапшотов при чтении диапазонов ИИ/API и закрывает CWE-1236 из коробки | Upstream PR (таблицы проекций уже в пакете!) |
| **P1** | **`vaulter-ai`** | 1) Расширить набор встроенных `OfficeCommand`: `text.insert_block`/`delete_block` в live (`journal`) режиме, live-команды для Sheets, `document.create`; 2) Добавить SPI-экстрактор для индексации Markdown / таблиц / вложений (или документированный handoff-контракт в `knowkit`) | Снимает ограничения «только 4 команды» и «ноль AI-записей в live-таблицы» | Частично Upstream (`vaulter-ai-collaboration`/`-sheets`), частично хостовые `OfficeCommand` |
| **P1** | **`proxyma`** | PHP `>=8.4 <8.7` + PG 19 квалификация + выравнивание Packman на `0.1.2` (устранить смесь `0.1.1`/`0.1.2`) | Снимает дрейф Packman и разблокирует использование Proxyma на стеке PHP 8.6 + PG 19 | Только Upstream PR |
| **P1** | **`billium`** | Опционально: добавить `DocumentType::Proforma` (счёт на оплату / проформа до закрытия) при необходимости CRM-счетов из сделок | В Edufy PR-2 добавляет только `Act` и `UniversalTransfer` | Upstream PR (входит в закрытый enum `DocumentType`) |
| **P1** | **`chatom`** | 1) Опциональный хелпер/SPI оркестрации subject-level GDPR-стирания (поверх `MessagePurgeMemberV2`) + pruner для `chatom_agent_reply_slots/changes`; 2) SPI для внешних омниканальных контактов/мостов (Telegram/WhatsApp/Email/Webchat), если мессенджеры пойдут через Chatom | Убирает дублирование оркестратора стирания между Edufy и FlexCRM; закладывает чистый омниканальный шов | Можно держать в хосте на MVP, вынести в Upstream на Phase 2+ |
| **P1 / P2** | **`sockit`** | Завершение P6 (host qualification), P7/P8 (официальный мост комментариев `sockit ↔ chatom`), P9 (release sign-off) | Делает `sockit` production-ready 1.0 для корпоративной ленты компании с комментариями | Upstream milestone; до готовности можно использовать `chatom` или временный host-мост |
| **P2** | **`commerz`** | Опциональные официальные bridge-пакеты (`commerz-azguard`, `commerz-vaulter`, `commerz-billium`) поверх уже готовых портов `PanelPermissions`, `AssetResolverPort`, `PaymentGateway` | Снижает объём шаблонного клея между FlexCRM, FlexCMS и Edufy | Хостовые адаптеры на MVP → экстракция в отдельные bridge-пакеты позже |

---

### 4.3 Что строго НЕ выносится в Upstream (живёт исключительно в Host-адаптерах FlexCRM)

1. **Региональные и платёжные драйверы `Billium` / `Commerz`:** `PaymentDriver` (YooKassa, T-Bank, CloudPayments, разбор банковских выписок), `FiscalDriver` (54-ФЗ АТОЛ/CloudKassir), `TaxSnapshotPort` + `DocumentTaxSnapshotPort` (РФ НДС 2026: 22% / 5% / 7% / 0% / УСН), `DocumentRenderer` (PDF-шаблоны счетов/актов/УПД), `Carrier` (СДЭК/Boxberry).
2. **Конкретная оргмодель L2 и PG RLS FlexCRM:** таблицы холдинга/компаний/отделов/филиалов, `ExtensionRef`/`ExtensionDecoder` и `product`-stage `Facility`, выставляющий `SET LOCAL app.company_id` / `app.department_path` внутри `TenantSqlTransaction`.
3. **Клей ядра тарификации и биллинга `flex1.ru`:** `FlexCrmAuthorityVerifier`, кэш `DecideAccess` по `(space_id, policy_epoch, subject_ref)`, HTTP-middleware `EnsureModuleLicensed`, локальные проверки высококардинальных лимитов (`max_deals`, `max_contacts`), воркер `BillableFeed → Billium usage.fact.v2` с Ed25519-подписью `usage.window_closed`, `BillingRouteSupport`, `DeliveryEvidence`.
4. **Доменные связки CRM с `Chatom`, `Vaulter`, `KnowKit`, `Commerz`:** полиморфная таблица `(entity_type, entity_id) ↔ chatom_channel_id` и `CrmEntityChannelPolicy`; профили дисков Vaulter (`personal`, `company`, `department`, `crm_entity`); `OutboxConsumer` для извлечения текста PDF/DOCX/XLSX из Vaulter в `KnowKit`; адаптеры `Commerz\CustomerDirectory` (CRM Компании/Контакты) и `SellableProvider` (CRM-услуги/позиции сделок); `Proxyma\OwnerAuthority` для Joint Claim с `Tariffler`/`Billium`.
