# 01. Глобальная системная архитектура FlexCRM

> **Назначение:** Каноническая карта архитектуры бэкенда FlexCRM (Backend & API-first, без фронтенда в MVP): 5 макро-клеток, топология монорепозитория, замороженный технологический стек (`PHP ^8.6`, `Laravel ^13.44`, `PG 19`, `Redis 7`), Clean Architecture модулей, межклеточные протоколы, anti-decay CI и швы роста. Детальные ADR и спецификации вынесены в [`DECISIONS.md`](DECISIONS.md) и [`specs/`](specs/S05-safety-invariants-quotas-and-upstream-prs.md).

---

## 1. Макро-клеточная архитектура (5 макро-клеток вместо 14 сервисов)

Опираясь на опыт Edufy ([`artifacts/from-edufy-agent.md`](artifacts/from-edufy-agent.md)), FlexCRM строится как **apps-per-service монорепозиторий из 5 когезивных макро-клеток**, разделённых на SaaS Control Plane и Tenant Data Plane. Глубина синхронных межклеточных вызовов ограничена `k <= 2` (`99.90%` доступности, P99 ~56 мс); чтение прав на листингах идёт через локальные Outbox ACL-проекции (`1.8 мс` P95 вместо N+1 Wire).

```mermaid
flowchart TB
    subgraph External["Внешние клиенты и триггеры"]
        FLEX1["flex1.ru / Provisioning Trigger (Manual & Webhook)"]
        APIClient["REST API v1 Clients / Future Web BFF"]
        MCPClient["External AI Agents (MCP 2026-07-28 / 2025-11-25)"]
        WSClient["Realtime WS Clients (Reverb / Collab / Sheets)"]
    end

    subgraph ControlPlane["Plane 1: SaaS Control Plane (flexcrm_control, 6 schemas)"]
        CP["apps/control-plane\nProvisioning · GlobalIdentity · Entitlements (Tariffler)\nSaasBilling (Billium + Commerz Store) · AiMetering (ControLLM)"]
    end

    subgraph TenantPlane["Plane 2: Tenant Data Plane (Dedicated DB acc_hex, 17 schemas + public)"]
        CRM["apps/crm-core\nOrgStructure · AccessControl · Crm · Tasks · DynamicProcesses\nCalendar · Attendance · TenantCommerce · VerticalHost"]
        FILES["apps/office-files\nDocumentVault (Vaulter) · OfficeCollab · Spreadsheets · DocumentTemplates"]
        COMMS["apps/comms-social\nMessenger · EntityDiscussions (Chatom) · CompanyFeed (SocKit) · EventsAudit · Reverb"]
        AI["apps/ai-gateway\nMcpHub · AgentRuntime (AgenTools) · OfficeAiBridge · KnowledgeRag · Proxyma"]
    end

    subgraph Infra["Инфраструктура и Sidecar-процессы"]
        PG["PostgreSQL 19 (ext: pgvector, ltree, btree_gist, pg_trgm)"]
        REDIS["Redis 7 (3 stores, AOF everysec, noeviction)"]
        S3["Zero-AGPL S3 (SeaweedFS / Ceph RGW) + ClamAV >= 1.5.5 (3584M)"]
        NODE["Node >= 26.13.1 Sidecars (collab :1234, sheets :3100/:3101)"]
        AGENTHUB["AgentHub (Rust + bwrap + SmetaValidator) & KnowKit OCR"]
    end

    FLEX1 --> CP
    APIClient --> CRM
    APIClient --> FILES
    APIClient --> COMMS
    MCPClient --> AI
    WSClient --> COMMS
    WSClient --> NODE

    CP -. "Wire HTTP / Provisioning / Epoch Sync" .-> CRM
    CP -. "Entitlements / Quotas" .-> FILES
    CP -. "Entitlements / Quotas" .-> COMMS
    CP -. "AI Credits / Rate Cards" .-> AI

    CRM <-->|"Wire HTTP (k <= 2) + Outbox"| FILES
    CRM <-->|"Wire HTTP (k <= 2) + Outbox"| COMMS
    AI -->|"Boundary-Free MCP / Wire"| CRM
    AI -->|"Vaulter-AI Proposals"| FILES
    AI -->|"Chatom Agent Bridge"| COMMS

    CP --> PG
    CRM --> PG
    FILES --> PG
    FILES --> S3
    FILES --> NODE
    COMMS --> PG
    COMMS --> REDIS
    AI --> PG
    AI --> AGENTHUB
```

### Декомпозиция 5 макро-клеток (`apps/`) и модулей (`modules/`)

| Макро-клетка (`apps/<cell>`) | Плоскость и схемы PG 19 | Внутренние модули (`modules/<cell>/<Module>`) | Пакеты Axioma (0 строк `flexcrm` в upstream!) | Зона ответственности |
|---|---|---|---|---|
| **`apps/control-plane`** | **Control Plane** (`flexcrm_control`: `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `integration`) | `Provisioning`, `GlobalIdentity`, `Entitlements`, `SaasBilling`, `AiMetering` | `packman*` `0.1.2`, `tenant-postgres`, `tariffler*`, `billium*`, `commerz*` (storefront, без `subscriptions`), `controllm*` | Реестр аккаунтов `flex1.ru`, сага и симулятор провижининга, глобальная идентичность Н1–Н4, тарифы/слоты/Ed25519-снимки, SaaS-биллинг `Billium` + экспорт `AiFina`, AI-кредиты. |
| **`apps/crm-core`** | **Tenant Plane** (`acc_<hex>`: `org`, `access`, `crm`, `tasks`, `office_ops`, `commerce`, `vert_*`) | `OrgStructure`, `AccessControl`, `Crm`, `Tasks`, `DynamicProcesses`, `Calendar`, `Attendance`, `TenantCommerce`, `VerticalHost` + `modules/verticals/Construction` | `packman*`, `tenant` (`laravel-pg-database`), `azguard*`, `corex` (избирательно L1 + `operations`/`tools`), `commerz*` (`schema_scope=tenant`) | Холдинг/компании/отделы (`ltree`), гибридный RBAC/ABAC + активная роль + FLS, 7-сущностная CRM + `crm_relations`, задачи + Zero-DDL смарт-процессы, календарь/табель ТК РФ, B2B-КП, хост вертикалей. |
| **`apps/office-files`** | **Tenant Plane** (`acc_<hex>`: `files` + Zero-AGPL S3 CAS + Node 26 sidecars) | `DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates` | `packman*`, `tenant`, `vaulter*` (core/media/drive/docs), `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, `vaulter-azguard` | Диски, папки/версии, шифрование `ext-sodium`, ClamAV, Limited Access + `v_node_ancestors`, Legal Hold 402-ФЗ, Excel (`vaulter-sheets`), Yjs/Hocuspocus, Typst + Safe OOXML AST + hardened LibreOffice PDF. |
| **`apps/comms-social`** | **Tenant Plane** (`acc_<hex>`: `comms`, `social`, `audit` + Redis/Reverb) | `Messenger`, `EntityDiscussions`, `CompanyFeed`, `EventsAudit`, `Notifications` | `packman*`, `tenant`, `chatom*` (3 static spaces), `sockit*` (`rls_mode='enforced'` за `CompanyFeedStorePort`), `laravel/reverb` | Мессенджер, контекстные чаты сущностей и управляемые outbound-вебхуки (`/api/v1/webhooks/*`), лента компании/группы/опросы + `requires_ack`, WORM `sys_audit_log` + Merkle roots, уведомления, Laravel Reverb WS (`:8081`). |
| **`apps/ai-gateway`** | **Hybrid** (`acc_<hex>`: `ai`, `ai_agt`, `ai_knk`, `ai_pxm` + CP `ai_metering`) | `McpHub`, `AgentRuntime`, `OfficeAiBridge`, `KnowledgeRag`, `ExternalEgress` | `packman*`, `tenant`, `knowkit*` (`mcp-bridge`, `pgvector`), `agentools*`, `vaulter-ai`, `proxyma-core`, `controllm*` + `agenthub` | Единый stateless MCP-сервер (Dual-Narrowing), агентский runtime + 2-фазный `ConfirmationGate` + 152-ФЗ PII-маскировка, RAG (`halfvec(1024)`/`bit(1024)` HNSW), управляемый egress `Proxyma`, `SmetaValidator` 421/пр. |

> [!NOTE]
> **Backend & API-first:** `apps/web-bff` сознательно вынесен за пределы MVP. После стабилизации OpenAPI 3.1 и MCP добавляется stateless-клетка `apps/web-bff` (`db.schema: null`, Redis-сессии, allowlist-проектор) без изменения доменных клеток.

---

## 2. Целевая топология монорепозитория

Без корневого Laravel-приложения, без корневого `artisan` и без `app/Modules/**`:

```text
flexcrm/
├── AGENTS.md                        # L0 entrypoint для ИИ-агентов (<= 2 КБ)
├── Makefile                         # dev, tools, suite, gate, provision-sim, prod-doctor
├── compose*.yaml                    # dev (PG19, Redis7, SeaweedFS, ClamAV, Node26) + prod (digest-pinned, /run/secrets)
├── apps/                            # 5 тонких Laravel ^13.44 composition roots (dont-discover: ["*"])
│   └── {control-plane,crm-core,office-files,comms-social,ai-gateway}/
├── modules/                         # Composer path-библиотеки (1:1 к клетке) + modules/verticals/Construction/
├── packages/                        # Продуктово-нейтральное шасси (0 доменной логики и отраслевых литералов)
│   ├── kernel/                      # ScopeDescriptor, TenantSqlTransaction, LocalPortTransactionGuard, FSM, Ports
│   ├── wire/                        # WireClient (#[\NoDiscard], JCS v1, Deadlines, traceparent), WireKernel (409)
│   ├── outbox/                      # Dual-Contour Outbox, Redis Dirty-Set ZSET, FencedConsumer, IntentWorker
│   ├── runtime/                     # Service::configure(), FileSecrets, /up + /ready, ConnectionHygiene
│   └── testing/                     # 4-factor TestResourceGuard, ModuleTestCase, ServiceComponentTestCase
├── contracts/                       # OpenAPI 3.1, AsyncAPI 3.0, JSON Schema 2020-12, MCP Schemas
├── architecture/                    # manifests/*.json (data-ownership, modules, private-packages, resource-budgets) + generated/
├── docker/                          # Multi-stage образы (PHP 8.6 FPM-Nginx, office-files-worker с embedded Typst/LO/Node26, Sidecars, Tools)
└── tools/                           # deptrac/ (0 baseline), phpstan/ (9 AST Collectors), bin/ (gate, db, ctx, provision-sim)
```

---

## 3. Замороженный технологический стек и Laravel-native инварианты

Зафиксировано по итогам аудита 18 пакетов Axioma ([`artifacts/packages-ecosystem-audit.md`](artifacts/packages-ecosystem-audit.md)) и [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md):

| Компонент | Канонический стандарт | Критические ограничения и инварианты |
|---|---|---|
| **PHP** | **`^8.6`** (5 `apps/*`, `billium`, `controllm`); **`>=8.4 <8.7`** (shared Axioma packages) | Расширения: `pdo_pgsql`, `pgsql`, `bcmath`, `sodium`, `zip`, `xmlreader`, `libxml`, `mbstring`, `zlib`, `intl`, `gd`, `exif`, `sockets`, `pcntl`. |
| **Laravel** | **`^13.44`** (`dont-discover: ["*"]`, `withEvents(discover: false)`) | Повышено с `^13.8` ради совместимости с PHP 8.6, `lockForNoKeyUpdate()` и Supervisor OOM exit `134`. |
| **Laravel Migrations** | Стандартные PHP-миграции (`database/migrations/YYYY_MM_DD_HHMMSS_*.php`) | `Schema::create()` + `DB::unprepared()` для PG 19 RLS/триггеров/`EXCLUDE USING gist`/`ltree`/`halfvec`/`SECURITY DEFINER`. `packman.schema.auto_load_migrations = false` в `register()` + `$app->booting(...)`; CI-гейт **`S21`** (0 путей `vendor/{axiomasoft,knowkit,agentools}/*` или `.private/*` в `app('migrator')->paths()`). |
| **Packman** | **`axiomasoft/packman` `0.1.2`** (`core`, `schema`, `plugins`, `modules`, `panels`, `devtools`, `testkit`) | Явные SemVer в `options.versions` (запрет `'dev-main'`): `packman*=0.1.2`, `tenant*/vaulter*/chatom*=1.0.0`, `tariffler*/billium*/commerz*/controllm*/sockit*=0.1.0`. В хостах `ddl_mode = 'schema_set_managed'`; профиль верификации включает все **18 гейтов Packman** (`16` базовых + `MigrationLoadingGate` + `ZeroLeakageGate`). |
| **PostgreSQL 19** | **`19`** (`pgvector/pgvector:pg19`), mount `/var/lib/postgresql`, `data_directory = /var/lib/postgresql/19/docker` | Расширения строго в схеме **`ext`** (`pgvector`, `ltree`, `btree_gist`, `pg_trgm`; `citext` ЗАПРЕЩЁН). **28 кластерных ролей** (25 ролей клеток + 3 узкие `BYPASSRLS` utility-роли: `org_tree_reader` с явными definer-исключениями записи, `flexcrm_archiver` и `flexcrm_replicator` с явными `USAGE` + `SELECT`; 0 per-DB ролей!). Подробнее: [`02-DATA-AND-TENANCY-TOPOLOGY.md`](02-DATA-AND-TENANCY-TOPOLOGY.md). |
| **Redis 7** | **`7`** (`--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`) | **3 изолированных стора:** `cache.default` (`tenant.cache_stores`), `central` (`tenant.central_cache_stores`, count === 1), `session.store = 'flexcrm_session'` (`DB 2`, `sess:`) + Reverb pub/sub и Outbox dirty-set ZSET. |
| **Realtime (WS)** | **Laravel Reverb** (`apps/comms-social`, `:8081`, Redis 7 scaling) | Канонический транспорт MVP: tenant-prefixed каналы, `/broadcasting/user-auth` (`pusher:signin`) до защищённых подписок, pre-ACK intents `UNIQUE(source_event_id, recipient_id)` с `acl_version`-ограждением поздних отправок, AI live runs через Reverb / Redis Streams (0 FPM-pinned SSE, 0 PG `LISTEN/NOTIFY`). Шов к **Centrifugo `>= 6.9`** — строго по триггеру. |
| **Деньги / Математика** | **`brick/math ^1.0`** + `brick/money` + `bcmath`; **0 `float`** | `commerz` обновляется до `brick/math ^1.0` в `P0.7`. Базовый НДС РФ = **22% (`2200 bps`, `22/122`)** с 2026-01-01 (425-ФЗ). |
| **Object Storage & AV** | **Zero-AGPL S3:** **SeaweedFS** (Apache-2.0) / **Ceph RGW** (LGPL) / RU S3 + **ClamAV `>= 1.5.5`** (`3584M` cap) | **MinIO** (AGPL/архив) и **Garage** (нет conditional PUT) **ЗАПРЕЩЕНЫ**. Self-test проверяет `If-None-Match: "*"`; строгое неравенство `GC_retention_hours > PITR_window_hours + 48h` (минимум **`217h`** при `168h` PITR). |
| **Node / Docs / PDF** | **Node.js `>= 26.13.1` + `libatomic1`** + встроенные в **`office-files-worker`** **Typst** (Apache-2.0), **Safe Declarative OOXML AST Merge** и hardened **LibreOffice `>= 26.2.7`** | Gotenberg и WeasyPrint дисквалифицированы. Единая 19-контейнерная топология (`29.25 GiB`, без отдельного `pdf-renderer` контейнера; ClamAV `3584M`): Track A (УПД/КС-2/КС-3/Т-13/сметы): Typst; Track B (пользовательские `.docx`): Safe OOXML AST + LO (`--network none`, `MacroSecurityLevel=4`, PDF/A-2b) как изолированные subprocess внутри `office-files-worker`. 3 Node sidecars (`collab-hub :1234/:1235`, `sheets-runtime :3100`, `sheets-realtime :3101`) + embedded `@vaulter/editor-pro-docx`. |
| **PHP Runtime** | **PHP-FPM + Nginx** (`SIGQUIT` HTTP / `SIGTERM` worker; `pm.max_requests=1`) | Octane / Swoole / RoadRunner / PHP Fibers **ЗАПРЕЩЕНЫ** в MVP (`SafeTenantRuntime` бросает `ConcurrentEntry`). |
| **AI Sidecars** | **`AgentHub`** (Rust + `bwrap --unshare-all --new-session` + `SmetaValidator` 421/пр) + **KnowKit OCR** | Изолированный пул LLM/CLI, проверка смет 421/пр и офлайн-OCR (Docling + Tesseract). |

---

## 4. Clean Architecture модулей, протоколы ядра и Anti-Decay CI

### 4.1 Изоляция модулей и Zero-Shared-TX Default
Каждый модуль `modules/<cell>/<Module>/` строится по 5 слоям с **нулевым Deptrac baseline с дня 1** (`tools/deptrac/{layers,modules-<cell>}.yaml`):
- `Contracts` → `[]` (только чистые интерфейсы, DTO и исключения; 0 утечек Eloquent/Domain/packages) → `Domain` → `[Contracts]` → `Application` → `[Domain, Contracts]` → `Infrastructure` (все адаптеры к `Tariffler\*`, `AzGuard\*`, `Billium\*`, `Vaulter\*`, `Commerz\*`, `Chatom\*`, `SocKit\*`) → `Presentation`.
- `<Module>ServiceProvider` строго **`<= 80 LOC`** (делегирует в `PackageRegistrar`), граф модулей ацикличен (Kahn DAG), кросс-клеточные импорты физически невозможны на уровне `apps/<cell>/composer.json`.
- **Zero-Shared-TX Default + `LocalPortTransactionGuard`:** внутри многомодульных клеток (напр., `apps/crm-core`) межмодульные мутации по умолчанию идут через Outbox; синхронные `Local*Adapter` вызывают `TransactionGuard::refuseInsideTransaction()` симметрично `WireClient` (что позволяет вынести любой модуль в отдельную клетку заменой биндинга). Узкий `#[InTransactionPort]` allowlist (`architecture/manifests/in-tx-allowlist.json`) допустим только для атомарных пар вроде `MeetingPairService` и **запрещён для `modules/verticals/*`**.

### 4.2 Инженерные инварианты Wire, Outbox, контейнеров и AI-Swarm CI
1. **Wire RPC (`packages/wire`):** `FlexCrm-Context` + `FlexCrm-Signature` (HMAC-SHA256, `<= 30s` skew, dual-kid ротация), потоковая канонизация **RFC 8785 JCS** в `varchar(96)` (`jcs-sha256-v1:<sha256>`), конкурентные дубликаты через `pg_try_advisory_xact_lock` → `409 command_in_progress`, разделение `observeReplay()` / `prepareCommand()` (Tx0) / `revalidateCommand()` (Tx1 `access.acc_epoch_fence`), `#[\NoDiscard]` на `WireClient::call()`, запрет IO внутри `DB::transaction()`, W3C `traceparent`, `curl_share_init_persistent([DNS, CONNECT])`.
2. **Dual-Contour Outbox (`packages/outbox`):** Контур А (внутри `acc_<hex>.integration` через `SECURITY DEFINER` `integration.publish_event_v1()`) + Контур Б (межплоскостной 3-фазный remote custody `carrier_intents`); маршрутизация по Redis 7 Dirty-Account ZSET + `ReconciliationSweeper` (p95 `< 500ms` при 5,000 БД); `FencedConsumer` (`MAX_ATTEMPTS=12`, отдельный счётчик `out_of_order_deferrals`, Equal Jitter); `IntentWorker` (`submitting -> uncertain`, никогда в `pending`); 0 сессионных `pg_advisory_lock`.
3. **Контейнеры и Supply Chain (`S10–S12`):** `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges`, `volume.nocopy: true` + `flock`, `opcache.file_cache_read_only = 1`, dir-mount секреты `/run/secrets/<cell>:ro`, `cache.serializable_classes = false`, `X-Accel-Redirect` (`location ^~ /_internal_files/`, `private, no-store`), BuildKit OCI SBOM/SLSA v1 (`--load` запрещён).
4. **Anti-Decay CI и AI-Swarm (`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`):** `tools/bin/gate` исполняет `S21`, `W1..W12`, `V1..V8`, все **18 гейтов Packman** (`16` базовых + `MigrationLoadingGate` + `ZeroLeakageGate`), `oasdiff breaking`, ShipMonk, Larastan (`noImplicitQueryBuilderCall: true`), **9 PHPStan 2.3 AST-Facts Collectors** (5 базовых + `McpToolBinding`, `TariffGate`, `AzGuardPermission`, `RlsMigration`), L0–L3 `ctx locate`/`ctx slice`, 4-факторный конъюнктивный `TestResourceGuard` и протокол независимого ревью `executor != reviewer` (0 строк `flexcrm` в `~/projects/packages/*`).

---

## 5. Управляемые швы роста (Trigger-Gated — НЕ строим в MVP)

| Технология | Причина отсрочки в MVP | Подготовленный шов с дня 1 | Измеримый триггер включения |
|---|---|---|---|
| **NATS JetStream** | Излишняя операционная сложность при `< 200 eps` | `EventPublisherInterface` / `FencedConsumer` + AsyncAPI 3.0 | Устойчивый поток `> 200–500 events/s` или деградация MVCC `integration.*` |
| **Temporal** | 37 таблиц и ~145 SQL на 3-шаговую сагу | `carrier_intents` + `IntentWorker` + `WakeupDriver` + идемпотентный Wire | `> 10` многонедельных ветвящихся межклеточных саг |
| **PgBouncer `>= 1.26.1` / Odyssey** | Stage 0 (1–50 БД) обходится прямым PG 19 | 6 transaction-pooling гигиен с дня 1 + `PR-T2B`/`PR-T2C` | `>= 50` БД на ноду, `pg_stat_activity > 65%` или `> 80 conn/s` |
| **Centrifugo `>= 6.9`** | Laravel Reverb покрывает весь WS-трафик MVP | `ChatEventWakeup` / `RealtimeTransport` за интерфейсом, 0 FPM SSE | `> 200` одновременных non-WS HTTP SSE-клиентов |
| **Kubernetes** | Снижает скорость итераций на 1–2 узлах | Digest-pinned OCI, `read_only`, `/up`+`/ready`, `SIGQUIT`, dir-mount secrets | `>= 3–4` вычислительных узла или требование multi-AZ HA |
| **Вынос модуля в отдельный сервис** | Избыточный сетевой fan-out на старте | Deptrac `Contracts: []` + `LocalPortTransactionGuard` + `service.json` | Независимое масштабирование CPU/RAM/команды домена или вертикали |

---

## 6. Навигация по ADR и детальным спецификациям

- **Единый реестр решений (`ADR-001..ADR-074`):** [`DECISIONS.md`](DECISIONS.md) и кластер шасси/пакетов/CoreX (`ADR-001..ADR-010`) → [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md).
- **Безопасность, инварианты, квоты, upstream-PR и Anti-Decay CI:** [`specs/S05-safety-invariants-quotas-and-upstream-prs.md`](specs/S05-safety-invariants-quotas-and-upstream-prs.md) и [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](specs/safety/04-anti-decay-ci-and-laravel-runtime.md).
- **Связанные корневые карты и спецификации:**
  - Топология БД, RLS, провижининг → [`02-DATA-AND-TENANCY-TOPOLOGY.md`](02-DATA-AND-TENANCY-TOPOLOGY.md) + [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md) + [`specs/S02-e2e-flows-and-provisioning-scenarios.md`](specs/S02-e2e-flows-and-provisioning-scenarios.md).
  - Тарифы, роли, FLS и ACL документов → [`03-ACCESS-TARIFFS-AND-ROLES.md`](03-ACCESS-TARIFFS-AND-ROLES.md) + [`specs/S04-access-tariffs-roles-and-dms-acl.md`](specs/S04-access-tariffs-roles-and-dms-acl.md).
  - AI/MCP, вертикали и контракты API → [`04-AI-MCP-AND-EXTENSIBILITY.md`](04-AI-MCP-AND-EXTENSIBILITY.md) + [`specs/S03-contracts-rest-wire-events-mcp.md`](specs/S03-contracts-rest-wire-events-mcp.md).
  - План реализации (11 фаз, 76 задач, `executor != reviewer`) → [`05-MASTER-ROADMAP-AND-EXECUTION.md`](05-MASTER-ROADMAP-AND-EXECUTION.md) и [`phases/phase-01-chassis-and-ci-foundation/PHASE.md`](phases/phase-01-chassis-and-ci-foundation/PHASE.md).
