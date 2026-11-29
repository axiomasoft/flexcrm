# 04. AI-Native / MCP-First архитектура, Вертикальные приложения и конвергенция CoreX/FlexCMS

> **Статус:** **FINALIZED — Frozen Architecture Map.** Все доменные ADR, физические DDL, MCP-каталоги и правила безопасности зафиксированы в [`DECISIONS.md`](DECISIONS.md) (`ADR-001..ADR-075`, вкл. [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md), [`decisions/07-ai-mcp-rag-egress.md`](decisions/07-ai-mcp-rag-egress.md), [`decisions/08-billing-commerce-aifina.md`](decisions/08-billing-commerce-aifina.md), [`decisions/09-verticals-calendar-attendance.md`](decisions/09-verticals-calendar-attendance.md)), [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md), [`specs/S03-contracts-rest-wire-events-mcp.md`](specs/S03-contracts-rest-wire-events-mcp.md), [`specs/S04-access-tariffs-roles-and-dms-acl.md`](specs/S04-access-tariffs-roles-and-dms-acl.md) и [`specs/S05-safety-invariants-quotas-and-upstream-prs.md`](specs/S05-safety-invariants-quotas-and-upstream-prs.md).
> **Базовый стек контура:** PHP `^8.6` (`>=8.4 <8.7` в shared-пакетах, PHP-FPM + Nginx, запрет Octane/Fibers) · Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`) · PostgreSQL 19 (`ext`: `pgvector`, `ltree`, `btree_gist`, `pg_trgm`, `uuidv7()`) · Redis 7 (`AOF everysec`, `noeviction`) · Packman `0.1.2` (`auto_load_migrations = false`, Gate `S21`) · Laravel Reverb (канонический MVP realtime; Centrifugo `>= 6.9` строго Trigger-Gated Seam при `> 200` raw HTTP SSE-клиентов).

---

## 1. AI-Native и MCP-First архитектура (`apps/ai-gateway`)

```mermaid
flowchart TB
    subgraph Callers["Потребители AI / MCP"]
        EXT["Внешние MCP-клиенты (Claude / Cursor / Corporate Agents)"]
        INT["Встроенный AI-ассистент CRM и Chatom-боты"]
        DOCAI["AI в документах и таблицах (Vaulter-AI)"]
    end

    subgraph L1["Слой 1: Unified Stateless MCP & Operation Surface"]
        MCP["McpHub (knowkit/mcp-bridge StatelessMcpServer)\n2026-07-28 primary + 2025-11-25 12m shim (corex-tools deprecated)"]
        OPS["OperationInvoker (паттерн corex-operations) + Packman MCP Slot\nЕдиный Use-Case -> OpenAPI 3.1 + MCP + AgenTools ToolPort"]
    end

    subgraph L2["Слой 2: Governance, Security, PII & Metering"]
        AUTH["5-Contour Dual-Narrowing (Tx0) + 4-Layer Anti-Injection (FIDES IFC)"]
        AGT["AgenTools L13 (схема ai_agt): 2-Phase HITL ConfirmationGate\nat1: IdempotencyKey + sha-256 JCS + pg_try_advisory_xact_lock (409)"]
        PII["152-FZ PII Masking Gateway (ai.ai_pii_map строго в Tenant DB)"]
        CLLM["ControLLM Wire v2 (ai_metering.cllm_*) + Tariffler Quotas\nEd25519 Rate Cards + OutputClamping + dispatch_authorized && !replayed CAS"]
    end

    subgraph L3["Слой 3: Grounded Federated RAG & Office AI"]
        KNK["KnowKit (схема ai_knk, 64 табл.) + halfvec(1024)/bit(1024) HNSW\nCatalogMountResolver + EvidenceAclChecker SPI -> flexcrm_catalogs"]
        VAI["Vaulter-AI (files.v_ai_*, v_ai_owner_routes) + 4 Per-Tenant Barriers"]
        OCR["KnowKit Python Worker (Docling + Tesseract, Fair Queue <=2/account)"]
    end

    subgraph L4["Слой 4: Inference Sidecar, Realtime & Governed Egress"]
        AHUB["AgentHub Rust Sidecar (PAMWS, bwrap --unshare-all --new-session)\nNeutral Precision/Preset Engine + FlexCRM Regional Driver (RU 22% VAT / 421/pr)"]
        PXM["Proxyma (схема ai_pxm, 32 pxm_* табл.)\nGCRA + 4-Scope CB + SSRF/IP Pinning + ai_pxm.claim_send_locked_v1"]
        RT["Laravel Reverb / Redis Streams (masked tokens; demask at auth delivery)"]
    end

    EXT --> MCP
    INT --> AGT
    DOCAI --> VAI
    MCP --> AUTH --> AGT --> OPS
    AGT --> PII
    AGT --> CLLM
    AGT --> KNK
    KNK --> OCR
    VAI --> CLLM
    AGT --> AHUB
    AGT --> RT
    OPS --> PXM
```

### 1.1 Единый MCP Hub (`knowkit/mcp-bridge`) и Progressive Tool Discovery (`ADR-053`, `ADR-054`)
- **Единый Stateless MCP-сервер (нормализация протокола, `L1-18`, `L1-19`, `L3-20`):** `KnowKit\Bridge\Mcp\Server\StatelessMcpServer::class` (`POST`-only, без `Mcp-Session-Id`) стандартизирован строго на **две канонические ревизии** — **`2026-07-28`** (основной stateless-профиль: `server/discover`, MRTR `resultType: "complete" | "input_required"`, top-level `ttlMs`/`cacheScope: "global" | "tenant" | "principal" | "none"`, W3C `traceparent`, JSON Schema 2020-12) и **`2025-11-25`** (12-месячный stateless `initialize` shim). Любая фантомная промежуточная ревизия и неподдерживаемые значения `cacheScope` отклоняются fail-closed (pre-PR константа в живом `StatelessMcpServer.php:14` заменяется в `P0.5`). Обязательна **ревизионно-методная матрица анти-спуфинга заголовков (`L1-19`):** для `2026-07-28` заголовок `Mcp-Method === body.method` обязателен на каждом `POST`, а `Mcp-Name === body.params.name` — строго на `tools/call` (методы `server/discover` и `tools/list` не требуют `Mcp-Name`); для `2025-11-25` legacy `initialize` допускается без `Mcp-Method`. Любое несовпадение отклоняется fail-closed с HTTP **`400`** / JSON-RPC **`-32020`** **ДО** вызова `OperationInvoker`. Дублирующий `corex-tools` `McpToolEndpoint` объявлен **deprecated**; встроенный `/mcp` в `AgentHub` наружу не экспонируется.
- **Zero-Duplication Operations (`RDY-04`, `R2-N04`):** каждый модуль (`crm-core`, `office-files`, `comms-social`, `ai-gateway`, вертикали) регистрирует `McpToolContributor` через единый Packman MCP Slot **`knowkit.mcp.tools`** поверх единых Application Use-Cases (`OperationInvoker` + `OperationDescriptor` + JCS `contract_hash`), с изоляцией бюджетных ключей по `ActorKind` (`user | agent | system`) + `delegationRunId` (`RDY-04`).
- **Строгое 2-сегментное именование:** `<module>.<verb>_<noun>` (wire-проекция `.` -> `_`, например `crm_create_deal`, `construction_list_objects`, `soc_acknowledge_announcement`, `ntf_list_notifications`).
- **Полный Boundary-Free Lint:** `CanonicalToolRegistry` и CI рекурсивно (top-level и вложенные объекты, `camelCase` + `snake_case`) отклоняют любые boundary-поля (`tenantId`/`tenant_id`, `accountId`/`account_id`, `companyId`/`company_id`, `actorId`/`actor_id`, `activeRoleId`/`active_role_id`, `scope`, `grants`, `hostScopeHash`), требуют `additionalProperties: false`, запрещают `float`/`number` (`-32602` / HTTP `422`) и wildcard-права `ai.*`. Весь контекст извлекается в Tx0 через `McpScopeAuthenticator` (OAuth 2.1 + RFC 8707/9207/9728) до парсинга аргументов.
- **Progressive Tool Discovery & Prompt Cache Hygiene:** неизменяемый префикс из **8 закреплённых (non-deferred) инструментов** — 3 мета-инструмента (`flex_discover_tools`, `flex_describe_tool`, `flex_invoke_deferred`) + 5 core-инструментов активной роли; остальные схемы догружаются append-only в хвост `messages[]` строго из предфильтрованного подмножества (`Tariff ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole`), не мутируя `tools[]` (`>92%` Prompt Cache hit rate; запрет `cache_control` на `defer_loading: true`; нативный `Anthropic\Transport` для Claude vs `OpenAiCompatibleTransport` для OpenAI/`AgentHub`).

| Класс риска (`ToolRiskClass`) | `/mcp/v1/readonly` | Требование HITL (`ConfirmationGate`) | Обязательные защитные барьеры |
|---|---|---|---|
| `read` | Да | Нет | RLS + полевая проекция FLS + 152-ФЗ PII-маскировка |
| `mutate_reversible` | Нет | По политике (v1 HITL кроме draft-only) | OCC / `read_token` (900s) + `at1:` (24h) + `actor_type === 'ai_agent'` |
| `mutate_irreversible` | Нет | **Обязателен 2-phase HITL (TTL 300s)** | `ConfirmationService` + `Initiator ∩ Approver` + `at1:`/`sha-256:` + Tx1 OCC + FIDES P-T |
| `external_egress` | Нет | **Обязателен 2-phase HITL + banner** | FIDES P-T + P-F + `Proxyma` (`ai_pxm`); рассылки (`#18`) и PSP/`AiFina` запрещены в v1 |
| `compute_metered` | Read-only варианты | При превышении лимита агента | `ControLLM` Wire v2 + `OutputClampingCalculator` + `v_ai_run_delegations` (`<= 900s`) |

- **Внешние MCP-точки входа:** `POST /mcp/v1` (3 мета-тула + 5 pinned role read-тулов), `POST /mcp/v1/readonly`, `POST /mcp/v1/toolset/{modules}` (жёсткий потолок `<= 25` тулов), `POST /mcp/v1?mode=full_deferred` (для native `defer_loading` хостов).

### 1.2 5-контурный Dual-Narrowing, 2-фазный HITL, 4-слойный Anti-Injection и 152-ФЗ PII (`ADR-055`–`ADR-057`)
- **5-контурная формула доступа (Tx0, `exemptsSuperAdmin: false`):** `Tariff(Account) ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole(Company) ∩ ResourceACL`. Governance SoD (`publisher != last_editor` на агентах); события мутаций помечаются закрытым полем Outbox **`actor_type === 'ai_agent'`** и игнорируются маркетинговыми авто-воронками (`#18`).
- **2-фазный HITL `ConfirmationGate` (`#24`, `#25`, `#27`):** `prepare` (AES-256-GCM+AAD превью, OCC `expected_entity_version`, TTL `300s`) -> подтверждение человеком (`POST /api/v1/ai/confirmations/{preview_id}/approve`) -> `commit` в Tx1 под `pg_try_advisory_xact_lock` (`409 command_in_progress`, 0 I/O внутри TX). Идемпотентность: клиентский `at1:` `IdempotencyKey` (24ч dedupe) + отпечаток RFC 8785 JCS `sha-256:<64hex>` по демаскированным аргументам. Кросс-пользовательское одобрение требует точного доменного `capability` (запрет `ai.*`) + `ai.hitl.approve_delegated` и исполняется под `InitiatorActiveRole ∩ ApproverActiveRole`. При `switch-role` / росте `policy_epoch` мгновенно отзываются превью и асинхронные делегации `v_ai_run_delegations` (`<= 900s`, 256-bit CSPRNG `random_bytes(32)`, никогда `uuidv7()`), возвращая `409 context_role_switched` / `-32602 ROLE_OR_POLICY_EPOCH_DRIFT`.
- **4-слойная детерминированная защита от Prompt Injection:** (1) Ingest-санитайзер (`bwrap --unshare-net`, PhantomLint скрытого текста PDF, очистка скрытых листов/формул XLSX и невидимых Unicode-тегов); (2) структурная изоляция `Phase::ContextData` в крипто-nonce XML-конверте + Datamarking; (3) FIDES IFC-решётка (`T_SYSTEM ⊑ T_USER_DIRECT ⊑ U_INTERNAL_CONTENT ⊑ U_EXTERNAL_UNTRUSTED`) с монотонным taint-латчем (`ai.ai_taint_sessions`, `403 tainted_control_flow_denied`) + Quarantined tool-less LLM; (4) анти-эксфильтрация (EchoLeak: вырезание Markdown-картинок/внешних URL, только `artifact-ref v2`) + JCS-пиннинг схем внешних MCP-коннекторов.
- **152-ФЗ PII Masking Gateway (`#26`):** неотключаемый fail-closed декоратор `LlmPort`. Локальная таблица `ai.ai_pii_map` хранится строго в `acc_<hex>` (PG 19 `ENABLE+FORCE RLS`, AES-256-GCM+AAD, per-session HKDF `session_blind_hmac`, Art. 21 `subject_erasure_hmac`, TTL 30d/max 90d) и никогда не попадает в `flexcrm_control`, Redis, `AgentHub`, OTel или логи. 3-этапная детекция: CRM/Org `morphos` (6 падежей) + детерминированные валидаторы (ИНН-12/СНИЛС/паспорт/PAN/счета ФЛ; ИНН-10 юрлиц не маскируется) + локальный РФ CPU NER (`Natasha`/`pymorphy3`), 48B FSM `StreamingPiiDemasker`. При непустой PII-карте маршрутизация идёт строго в РФ-локализованные LLM / `AgentHub` (Приказ РКН №140 / 265-ФЗ).

### 1.3 Изолированные AI-схемы, Federated RAG, `ControLLM`, `AgentHub` и `Proxyma` (`ADR-058`–`ADR-060`, `ADR-062`)
| Контур / БД | Схема | Владелец и ключевые инварианты |
|---|---|---|
| Tenant DB `acc_<hex>` | **`ai`** | Host overlays (`ai_pii_map`, `ai_catalog_mounts`, `ai_llm_dispatch_guards`, `ai_tool_policies`, `ai_taint_sessions`, `ai_tool_dedupe`, `ai_rag_source_bindings`, `v_ai_run_delegations`). `ENABLE+FORCE RLS` под `ai_gateway_runtime`. |
| Tenant DB `acc_<hex>` | **`ai_agt`** | `agentools-postgres` (`confirmation_*`, `action_submissions`, `source_fences`, изолированные `outbox`/`inbox` без коллизии с `knowkit`). `ENABLE+FORCE RLS`. |
| Tenant DB `acc_<hex>` | **`ai_knk`** | `knowkit` + `pgvector` (64 табл., изолированные `outbox`/`inbox`). Персистентные HNSW-индексы **`halfvec(1024)`** (`<=500k` чанков) и **`bit(1024)` + `halfvec` rescore** (`>500k`), `SET LOCAL hnsw.iterative_scan = relaxed_order` (устраняет per-query temp HNSW в `PdoVectorSearch`). |
| Tenant DB `acc_<hex>` | **`ai_pxm`** | `Proxyma` (32 `pxm_*` табл., `tenant_key = <account_id>:<company_id>`): dual GCRA, 4-scope Circuit Breaker, SSRF/IP pinning (`CURLOPT_RESOLVE`/`CONNECT_TO`, `FOLLOWLOCATION=false`, запрет `SOCKS5h`), CA bundle + mTLS (`gost-egress-gateway`), узкая `SECURITY DEFINER` операция **`ai_pxm.claim_send_locked_v1(...)`** (`SET search_path = pg_catalog, ai_pxm, pg_temp`) для атомарного `OwnerAuthority` Joint Claim из `Construction` (без прямых cross-schema прав под `V6`/`W12`) + `CommitLatch` (0 I/O в TX) + `unknown_reconcile` (запрет авто-повтора POST). |
| Tenant DB `acc_<hex>` | **`files`** | `vaulter-ai` (`v_ai_*`, `v_ai_dispatches.company_id` заполняется бэкфилом через `v_ai_owner_routes(proposal_id)` до `NOT NULL` + `BEFORE INSERT OR UPDATE` триггер), 4 per-tenant барьера поверх `VaulterPluginActivationGate`, `OfficeProtocol v1` (7 операций, 0 AI-записей в live Sheets). |
| Central `flexcrm_control` | **`ai_metering`** | `ControLLM` (`cllm_*`: Ed25519 `RateCardSnapshot`, `OutputClampingCalculator`, 15-state ledger, BCMath `NUMERIC(38,0)` без `float`) + `Tariffler` `FiniteGrants`. Перед платным вызовом LLM обязателен Wire v2 `authorize_dispatch` с проверкой **`dispatch_authorized === true && replayed === false && localCasAcquired === true`** в `ai.ai_llm_dispatch_guards`. |
| Central RO `flexcrm_catalogs` | **`knk_cat`** | Общие нормативные базы (СНиП/ГОСТ/ГЭСН/421/пр/812/пр/774/пр) read-only под `catalog_ro_runtime`, подключаемые через хост-реализацию **`ai.ai_catalog_mounts` строго за upstream SPI `CatalogMountResolver`** (явно привязанным в `config/knowkit.php`, без host-обхода пакета, `L1-10`). |
| Sidecar PG `agenthub` | `agenthub` | Rust Edition 2024 sidecar (15 табл.): PAMWS inference (`Idempotency-Key` + `traceparent`), `bwrap --unshare-all --new-session`, нейтральный движок `SmetaValidator` (точность `BoundedDecimal{1,7}`, загрузка пресетов, `.gge` v3.01, neutral fixture upstream) — датированные ставки РФ НДС 22% / `421pr_2026` поставляются строго региональным драйвером FlexCRM (`Q1`, `L1-27`). |

- **3-этапная live ACL-фильтрация RAG (0 лага прав, 0 existence oracle, `L1-10`, `L2-29`):** (1) SQL pre-filter по `ai.ai_rag_source_bindings` + RLS + `hnsw.iterative_scan = relaxed_order` (с параметризованной схемой расширения `ext` across DDL, `PdoVectorWriter`, search и rescore, `L1-12`); (2) online batch-перепроверка через реальные пакетные API **`Vaulter\Drive\Access\AccessResolver::evaluateMany($actor, $nodes)`** (`Ability::View`) и **`AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)`** до reranker/LLM; (3) JIT-перепроверка при раскрытии цитат в `DiscloseEvidenceTool` через явно привязанный в `config/knowkit.php` upstream **`EvidenceAclChecker` SPI** (`L1-10`). OCR `knowkit-worker` (`python/knowkit-worker/**`, Docling + Tesseract) ограничен `20 MiB` / `100` стр. / `2 GiB` RSS, Redis Fair Queue `<= 2` воркеров/аккаунт (калибровка по реальному бенчмарку `19.08s/page`).
- **Realtime-стриминг AI (`L3-05`):** канонический MVP-транспорт — **Laravel Reverb** + Redis Streams (`ai_stream_events` с HTTP cursor fallback; 0 FPM-held SSE, 0 PG `LISTEN/NOTIFY`). В Redis Streams и Reverb попадают **строго маскированные токены `[[PII:...]]`** (`#26` — 0 сырого PII в Redis); демаскировка выполняется исключительно на аутентифицированной границе доставки после проверки актуальной сессии и роли. **Centrifugo `>= 6.9`** подключается только по Trigger-Gated Seam при `> 200` non-WS raw HTTP SSE-клиентов (`ADR-047`, `ADR-059`).

---

## 2. Платформа подключаемых отраслевых вертикалей (`VerticalHost` & `vert_construction`, `ADR-067`–`ADR-070`)

```mermaid
flowchart LR
    subgraph Core["Ядро FlexCRM (0 литералов вертикалей)"]
        VH["VerticalHost (Composition:\nVerticalModuleContract + ExtensionPlugin)"]
        TRF["Tariffler Slot: app:{slug}\n(exemptsSuperAdmin: false)"]
        AZG["AzGuard Roles + Scopes"]
        OPS["Tasks / DynamicProcesses / Vaulter / Chatom"]
        MCP["McpHub Slot + Proxyma (ai_pxm)"]
    end

    subgraph Vert["modules/verticals/Construction (схема vert_construction: 16 core + cns_subcontractor_access)"]
        V_ENT["17 физ. cns_* (16 core + subcon_access) + 3 лог. проекции\nKS-2 Anti-Overbilling Trigger + L2 Intercompany Dual-Projection"]
        V_EST["421/pr BIM/RIM + НДС 22% + vaulter-sheets CF-Safe\n+ AgentHub Regional Driver + KnowKit CatalogMountResolver"]
        V_EXT["ЭДО/ГИС/ГГЭ (УКЭП CAdES клиента) -> ai_pxm.claim_send_locked_v1"]
    end

    Vert --> VH
    Vert --> TRF
    Vert --> AZG
    Vert --> OPS
    Vert --> MCP
    V_EXT --> MCP
```

- **Композиция вместо наследования (`ADR-067`):** вертикаль реализует `VerticalModuleContract` и отдельно регистрирует `Packman\Plugins\Contracts\Registry\ExtensionPlugin` (**НИКОГДА `extends ExtensionPlugin`**, что исключает PHP fatal-коллизию возвращаемого типа `manifest()`!).
- **Pre-created `vert_<slug>` схемы (0 runtime DDL, 0 `DROP TABLE`):** схема каждой вертикали создаётся заранее в Golden Template DB (`template_flexcrm_vN`) и эволюционирует волнами через `SchemaSet` + `cp_fleet_migrations` (Expand-Contract). В `DatabaseModuleLifecycle` список `migrationPaths` для вертикалей пуст — `enable()`/`uninstall()` никогда не исполняют runtime DDL или `DROP TABLE`. `onDisable()` переводит процессы/задачи/диски/чаты в read-only и обслуживает ссылки CRM через `VerticalTombstoneResolver`; `onPurge()` проверяет 402-ФЗ Legal Hold (`HTTP 423`) и удаляет строки батчами по 500; `onUpgrade()` ставит новые шаблоны процессов строго в `draft` (`#23`).
- **6 блокирующих Zero-Core-Pollution CI-гейтов:**

| # | CI-гейт | Что блокирует |
|---|---|---|
| 1 | `ChassisProductLiteralTest` | Любые строки `Construction`/`cns_`/`smeta`/`ks2`/`ks3`/`421pr`/`gge`/`vert_construction` в `packages/*` и core-модулях |
| 2 | Horizontal Deptrac (0-baseline) | Любые импорты `Core → Vertical` и `VerticalA → VerticalB` (разрешено только `Vertical → Core Contracts & VerticalHost`) |
| 3 | Gate `V3` (`db verify`) | Любые cross-schema PG FK из `vert_<slug>` в core-схемы (связи только логическими UUID + `org.mod_records`) |
| 4 | RLS & Math Security Audit | Отсутствие `ENABLE+FORCE RLS`, `RESTRICTIVE`-политики `cns_subcontractor_viewer`, `REVOKE TRUNCATE`, InitPlan или наличие `float` |
| 5 | Packman & Lifecycle Gate | Нарушение 9 AST PHPStan-правил, всех **18 гейтов Packman** (`16` базовых + `MigrationLoadingGate` + `ZeroLeakageGate`), `ddl_mode='schema_set_managed'`, `S21` (`auto_load_migrations = false`), `#23` (auto-publish шаблонов) |
| 6 | Boundary-Free MCP & No-IO-in-TX | Boundary-поля в `construction.*` MCP-схемах (17 инструментов), обход HITL на `construction.submit_external_package`, любой сетевой/файловый I/O внутри `DB::transaction()` |

- **Эталонная вертикаль `vert_construction` (`L2-35`, `16` core-доменных + `cns_subcontractor_access` = `17` физических таблиц vs `3` логические проекции):** физический инвентарь включает 16 базовых `cns_*` (`cns_objects`, `cns_wbs_nodes`, `cns_intercompany_contracts`, `cns_estimates`, `cns_estimate_sections`, `cns_estimate_items`, `cns_estimate_resources`, `cns_estimate_coefficients`, `cns_change_orders`, `cns_requests`, `cns_request_items`, `cns_work_orders`, `cns_works`, `cns_ks_acts`, `cns_ks_act_lines`, `cns_external_submissions`) + таблицу прав субподрядчика **`cns_subcontractor_access`**; отдельно фиксируются 3 логические проекции (`cns_ks3_certificates` → `cns_ks_acts` `act_kind='ks3'`, `cns_daily_logs` → `cns_works`, `cns_smeta_audit_runs` → `cns_estimates.validation_report_json` + `ai.ai_agent_runs_overlay`). Анти-перевыполнение КС-2 обеспечивается PG-триггером с блокировкой `ORDER BY id ASC FOR NO KEY UPDATE`; расчёты 421/пр + 812/пр + 774/пр + НДС 22% (`bigint` копейки / `numeric(18,7)`); редактирование смет через `vaulter-sheets` CF-Safe Worktree; 5-шаговый zero-downtime Ingress cutover в `apps/vertical-<slug>` без репликации БД. Детали: [`domains/06-vertical-apps-and-construction-reference.md`](domains/06-vertical-apps-and-construction-reference.md).

---

## 3. Конвергенция `CoreX` / `FlexCMS` ↔ `FlexCRM` (`ADR-002`, Strategy C & Zero-Workaround Law)

| Слой | Замороженное решение для FlexCRM | Совместная эволюция с FlexCMS и Edufy |
|---|---|---|
| **`axiomasoft/packman` (`0.1.2`)** | Единый каркас модулей, плагинов, слотов, `SchemaSet`, `SavedViews` (`ddl_mode => 'schema_set_managed'`) и **18 CI-гейтов Packman** (`16` базовых + `MigrationLoadingGate` + `ZeroLeakageGate` в `P0.6`; в хостах `auto_load_migrations = false`, в upstream default `true` для BC). | 100% общий фундамент для FlexCRM, FlexCMS и Edufy; `roave/backward-compatibility-check` + 12-мес. окно `#[\Deprecated]`. |
| **Шасси `packages/{kernel,wire,outbox,runtime,testing}` (Strategy C `9.25/10`)** | **Этап 1 (`P00–P02`):** сборка в монорепо под финальными Composer-именами и PSR-4 (`0` `App\`, `0` продуктовых литералов); гигиена против анти-паттерна Bitrix `main` — в `packages/kernel` только нейтральный `LtreePathCodec` (никогда `sys_departments`); 4-фазный `WireKernel`, `TenantSqlTransaction`, `FencedConsumer`, `TestResourceGuard`. | **Этап 2 (`P03` / старт FlexCMS):** выделение через `splitsh/lite` (без пустых тегов) в `axiomasoft/flex-chassis` (`v1.0.0`) с `0` правок `use`-импортов и переходом на приватный Composer v2 реестр (`"canonical": true`, **`"only": ["axiomasoft/*", "knowkit/*", "agentools/*"]`** — по замороженному инвентарю приватных вендоров, `L1-33`). |
| **`axiomasoft/corex`** | **Жёсткий бан монолита:** `"conflict": {"axiomasoft/corex": "*"}` во всех 5 `apps/*/composer.json`. Селективный cherry-pick L1-примитивов (`corex-operations` `OperationInvoker` + upstream-фикс `RDY-04` `ActorKind` + `delegationRunId`; переавторённые `sys_audit_log`/`sys_settings`/`BaseModel` с L2 RLS, WORM, BRIN и партиционированием). **Отброшены 19 L2-пакетов:** `corex-access`, `corex-tenancy`, `corex-workflow`, `corex-custom-fields` (runtime DDL), `corex-tasks*`, `corex-media`, `corex-tools` `McpToolEndpoint`. | Интеграция FlexCMS ↔ FlexCRM идёт строго через OpenAPI 3.1 + Outbox Webhooks (0 общей БД); размещение новой функциональности регулируется бинарным фильтром `Q1..Q4` + опциональными L2B-мостами (`azguard-dynamic-roles`, `commerz-*-bridge`, `sockit-chatom-bridge`). |
| **Доменные пакеты `~/projects/packages/*` (Zero-Workaround Law)** | **Закон нулевых костылей (Zero-Workaround Upstream Mandate):** запрещено писать host-костыли, reflection-хаки и форки в `apps/*` при наличии чистого продуктово-нейтрального upstream-PR (`0` строк `flexcrm`, прохождение `Q1..Q4`, реальные PSR-4 корни пакетов и валидные `#[Spi(kind: ..., since: ...)]`). Подключение строго через `Infrastructure/<Package>/`. | Каждый PR Phase 00 (PHP 8.6, L13.44, PG 19, `S21`, `AzGuard` salt, `Vaulter` Legal Hold, `KnowKit` persistent HNSW & MCP `2026-07-28`) усиливает всю экосистему из 19 репозиториев; 4-стадийный конвейер (`RDY-02` `release-receipt.json`, `RDY-05` `installed.json`, `RDY-08` строгий PHPUnit). |

> [!NOTE]
> **Покрытие Deep Research: `14 / 14` — Research #14 Delta Integration Hook ЗАКРЫТ.** Все 14 отчётов полностью поглощены (`outputs/01..12_*.md` → промпты `01..12`; `outputs/14_Архитектурный аудит шасси FlexCRM.md` → промпт `13`; `outputs/13_Архитектурный_Аудит_Экосистемы_Axioma.md` → промпт `14`), сверены с живым кодом всех 18 репозиториев `~/projects/packages/*` + `.private/agentools-platform` (с подтверждением отсутствия `controllm` на диске до `P0.7` и отклонением расхождений `D-01..D-15`) и зафиксированы в [`DECISIONS.md`](DECISIONS.md), [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md), [`decisions/07-ai-mcp-rag-egress.md`](decisions/07-ai-mcp-rag-egress.md) и [`AUDIT-CLOSURE-LEDGER.md`](AUDIT-CLOSURE-LEDGER.md).

---

## 4. Прогрессивный AI-контекст (L0–L3) и 9 PHPStan 2.3 AST-Facts коллекторов (`ADR-009`, `ADR-010`)

- **L0–L3 Progressive Context (защита от деградации при разработке роем агентов):**
  - **L0:** корневой `AGENTS.md` (`<= 2 КБ`) — карта 5 макро-клеток, CLI-команды и запреты.
  - **L1:** `tools/bin/ctx locate <query>` (`< 40 ms`, 1–2.5 КБ) — поиск владеющего модуля, контрактов и таблиц по `architecture/generated/ast-facts/<cell>.json`.
  - **L2:** `tools/bin/ctx slice <Module>` / `context-pack <Module> --compact` (`< 150 ms`, 5–12 КБ, без бута Laravel/PHPStan) с 5 уровнями достоверности `evidence_tier` (`declared_in_catalog | bound_unavailable | bound_live | tested_with_double | verified_in_live_env`).
  - **L3:** точечные чтения из `§1 Reads` конкретной карточки задачи `PX.Y`.
- **9 PHPStan 2.3 AST-Facts Collectors (`< 15 ms` SHA-256 freshness check):** 5 базовых коллекторов Edufy (Modules/Providers, Contracts/Ports, Wire/Events, Persistence/Repositories, DI/Bindings) **+** 4 специфичных коллектора FlexCRM: **`McpToolBindingCollector`** (boundary-free + 2-сегментное имя), **`TariffGateCollector`** (`exemptsSuperAdmin: false`), **`AzGuardPermissionCollector`** (запрет `ai.*` и authz внутри TX), **`RlsMigrationCollector`** (`ENABLE+FORCE RLS`, InitPlan, `0 float`). Дополняются 9 встроенными правилами `packman/packages/modules/extension.neon` (`NoSetWithoutLocalRule`, `NoSessionAdvisoryLockRule`, `NoListenNotifyRule` и др.) внутри 12-шагового `tools/bin/gate` (PR-Fast `5.5m` / Full `16.0m`).

---

## 5. Навигация по замороженным спецификациям контура
- Решения ADR: [`DECISIONS.md`](DECISIONS.md) · [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md) · [`decisions/07-ai-mcp-rag-egress.md`](decisions/07-ai-mcp-rag-egress.md) · [`decisions/08-billing-commerce-aifina.md`](decisions/08-billing-commerce-aifina.md) · [`decisions/09-verticals-calendar-attendance.md`](decisions/09-verticals-calendar-attendance.md)
- Сквозные спецификации: [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md) · [`specs/S03-contracts-rest-wire-events-mcp.md`](specs/S03-contracts-rest-wire-events-mcp.md) · [`specs/S04-access-tariffs-roles-and-dms-acl.md`](specs/S04-access-tariffs-roles-and-dms-acl.md) · [`specs/S05-safety-invariants-quotas-and-upstream-prs.md`](specs/S05-safety-invariants-quotas-and-upstream-prs.md)
- Эталонные конфиги/манифесты и фазы исполнения: [`examples/`](examples/) · [`phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) · [`phases/phase-09-office-wave15-and-vertical-construction/PHASE.md`](phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) · [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md)
