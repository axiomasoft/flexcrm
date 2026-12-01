# Доменная книга 07: Клетка `apps/ai` — `McpHub`, `AgentRuntime`, `KnowledgeRag`, `OfficeAiBridge` и `ExternalEgress` (`domains/07-ai-mcp-hub-agent-runtime-rag-pii-and-office-ai.md`)

> **Источники канона:** [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (`ADR-N01..ADR-N04`, `ADR-N07..ADR-N09`, `ADR-N24`, `ADR-N29..ADR-N34`, `CF-01..CF-10`, `CF-13`, `CF-19`, `CF-21`, `CF-22`) и [`plan-new/03-MCP-AND-AI-COMPLETE-CATALOG.md`](file:///home/vostrikov/projects/flexcrm/plan-new/03-MCP-AND-AI-COMPLETE-CATALOG.md).
> **Примечание о полноте:** настоящий документ синтезирован строго из двух указанных выше файлов. Где в них приведён только общий канон раскладки (`ADR-N08`, `DECISIONS.md §1`), но не перечислены все внутренние файлы или таблицы БД, такие места явно помечены как `[выведено из ADR-N08]` или отмечены как нераскрытые в этих двух источниках.

---

## 1. Паспорт клетки `apps/ai` и границы ответственности

- **Клетка:** `apps/ai` (`flexcrm/app-ai`, локальный PSR-4 `App\`).
- **Целевой стек:** PHP 8.6.0 (`#[\NoDiscard]`, `\Time\Duration`, `\SortDirection`, `clamp()`, defaults на `readonly`-свойствах, PHP-FPM), Laravel 13.44+, PostgreSQL 19 (`uuidv7()`, `ON CONFLICT DO SELECT`, `halfvec(1024)` pgvector 0.8+, `InitPlan` 4-command RLS, `flexcrm.*` GUC), PgBouncer 1.26.1 (`transaction` mode), Redis 7 Cluster (`{hash_tag}`), **Laravel Reverb** (`:8081`), `brick/math` (`0` `float`), Rust-сайдкар `AgentHub` (Axum 0.8 + `bwrap --unshare-net`).
- **Роли кластера PG 19 (клетка `ai_gateway`):** `ai_gateway_owner`, `ai_gateway_migrator`, `ai_gateway_maintenance`, `ai_gateway_runtime`, `ai_gateway_worker` (`BYPASSRLS` у `runtime`/`worker` запрещён; членство `*_migrator` в `*_maintenance` запрещено).
- **Схемы PG 19:**
  - В tenant-БД `acc_<hex>`: `ai`, `ai_agt`, `ai_knk`, `ai_pxm` (1 схема = 1 владелец, строго `flexcrm.*` GUC).
  - В управляющей БД `flexcrm_control`: `ai_metering` (15-state ledger `ControLLM`, вызываемый клеткой `apps/ai` по подписанному Wire RPC).
- **Соотношение с Кольцом 0 и Кольцом 1:**
  - Кольцо 0 (`packages/{kernel,wire,outbox,runtime,testing}`, `FlexChassis\*`): `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`), build-time `ManifestCompiler`, `DomainProblem` + `ProblemProjector`, `RlsPolicyBuilder`, `FlexTenantMigration`, **0 продуктовых литералов (`S17`)**.
  - Кольцо 1 (`packages/sdk`, `axiomasoft/flex-sdk`, `FlexCrm\Sdk\*`, строго `0` I/O): декларативные атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]`, `#[RequiresAppSeat]`, мост `FlexCrm\Sdk\Bridge\*`.
- **Запреты (`DECISIONS.md §1`):** запрещены старое имя клетки `apps/ai-gateway`, привязка клетки в namespace (`FlexCrm\Ai\*`), суффиксы `*Port`/`*Interface` в доменных контрактах модулей, суффиксы `*Operation`/`*CommandHandler`/`*QueryHandler` в сценариях, префикс GUC `app.*`, заголовки `X-FlexCrm-*`, точки и префикс `mcp__` в именах MCP-тулов, а также PG `LISTEN/NOTIFY`.

### HTTP-периметр клетки (`apps/ai/routes/api.php`)

| Маршрут | Контроллер / обработчик | Назначение |
|---|---|---|
| `GET /.well-known/oauth-protected-resource` | `OAuthProtectedResourceMetadataController` | RFC 9728 мета-документ (`resource: "https://ai.flexcrm.ru/mcp"`, `authorization_servers`, `scopes_supported`, `bearer_methods_supported: ["header"]`) |
| `POST /mcp` | `McpStreamableHttpController::handlePost` | Единая stateless точка входа JSON-RPC 2.0 / MCP |
| `GET /mcp` | `McpStreamableHttpController::rejectGetWith405` | `405 Method Not Allowed` (запрет долгоживущих SSE-стримов в пуле PHP-FPM) |
| `POST /v1/confirmations/{gateId}/approve` | `ConfirmationApprovalController` | Фаза 2 серверного HITL `ConfirmationGate` (подтверждение) |
| `POST /v1/confirmations/{gateId}/reject` | `ConfirmationApprovalController` | Фаза 2 серверного HITL `ConfirmationGate` (отклонение) |
| `POST /v1/runs` | *(контроллер запуска `AgentRuntime`)* | Валидация 5D `FlexMcpScopeContext`, регистрация хода в `ai_agt`, постановка задачи в очередь Redis `ai-agent-turns` (`< 15 мс`), возврат `run_id` и подписанного токена канала Laravel Reverb `{accountId}` |

---

## 2. Точная структура папок и классов 5 модулей `apps/ai`

По `DECISIONS.md §1` и `ADR-N08` все модули имеют **строго 2-уровневую** файловую раскладку `modules/ai/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, единый корневой PSR-4 `FlexCrm\Modules\<Module>\` и пакет `flexcrm/mod-<kebab-slug>`. Сценарии мутаций — `Application/Actions/<VerbNoun>Action::execute(...): <VerbNoun>Output` (`#[\NoDiscard]`), сценарии чтения — `Application/Queries/<Get|List|SearchNoun>Query::execute(...)` (`#[\NoDiscard]`), координаторы — `Application/Services/*Service.php`, контракты — чистые ролевые имена в `Domain/Contracts/` или `Application/Contracts/`.

### 2.1. Модуль `McpHub` (`modules/ai/McpHub`, `flexcrm/mod-mcp-hub`, `FlexCrm\Modules\McpHub\`)

Отвечает за stateless MCP-транспорт поверх `knowkit/mcp-bridge` (`KnowKit\McpBridge\Server\StatelessMcpServer`), аутентификацию `Tx0`, 5D-сужение доступа, W9/S11 Boundary-Free + No-Float валидацию, Progressive Tool Discovery (`knowkit/context-compilers`) и федеративный прокси-контур `iFina` (`aifina_*`).

```text
modules/ai/McpHub/
├── composer.json                                        # flexcrm/mod-mcp-hub [выведено из ADR-N08]
└── src/
    ├── Domain/                                          # [выведено из ADR-N08]
    │   └── Context/
    │       └── FlexMcpScopeContext.php                  # FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext (подтверждён в 03)
    ├── Application/
    │   ├── Queries/
    │   │   ├── DiscoverToolsQuery.php                   # mcp_discover_tools
    │   │   ├── DescribeToolQuery.php                    # mcp_describe_tool
    │   │   ├── InvokeDelegatedToolQuery.php             # mcp_invoke_tool
    │   │   ├── ListMcpDomainsQuery.php                  # mcp_list_domains
    │   │   ├── GetConfirmationStatusQuery.php           # mcp_confirmation_status
    │   │   ├── AifinaGetCounterpartyBalanceQuery.php    # aifina_get_counterparty_balance (iFina proxy)
    │   │   ├── AifinaListJournalEntriesQuery.php        # aifina_list_journal_entries (iFina proxy)
    │   │   ├── AifinaGetInvoiceReconciliationQuery.php  # aifina_get_invoice_reconciliation (iFina proxy)
    │   │   ├── AifinaListBankStatementsQuery.php        # aifina_list_bank_statements (iFina proxy)
    │   │   └── AifinaGetTaxCalendarQuery.php            # aifina_get_tax_calendar (iFina proxy)
    │   ├── Actions/
    │   │   ├── AifinaCreatePaymentDraftAction.php       # aifina_create_payment_draft (iFina proxy, HITL)
    │   │   ├── AifinaPostPrimaryDocumentAction.php      # aifina_post_primary_document (iFina proxy, HITL)
    │   │   └── AifinaIssueUpdDocumentAction.php         # aifina_issue_upd_document (iFina proxy, HITL)
    │   └── Services/                                    # [размещение внутри Application/Infrastructure/Presentation выведено из ADR-N08]
    │       ├── DynamicToolsetCatalog                    # assertBoundaryFreeRecursive(), 5D-фильтрация, <scope_delta> / list_changed
    │       ├── CanonicalToolRegistry                    # единый реестр тулов (снят ошибочный бан aifina)
    │       └── WireOperationMcpExecutor                 # in-process и MCP диспетчер -> BoundaryGuard, TaintGate, PiiGateway, ConfirmationGate, Wire RPC
    ├── Infrastructure/                                  # [выведено из ADR-N08]
    │   ├── FlexMcpScopeAuthenticator                    # Tx0: Origin Uri\Rfc3986\Uri, OAuth 2.1, Ed25519 Assertion, PAT, RFC 8707 JWT
    │   ├── McpEnvelopeContext                           # нормализация версий 2025-11-25 / 2026-03-26 / 2026-07-28
    │   ├── StrictJsonLexicalGuard                       # S02: отклонение дубликатов ключей JSON до json_decode()
    │   └── RecursiveBoundarySchemaValidator             # build-time/runtime обход JSON Schema 2020-12 (W9/S11, 0 float)
    └── Presentation/                                    # [выведено из ADR-N08]
        ├── McpStreamableHttpController                  # POST /mcp (handlePost), GET /mcp (rejectGetWith405)
        └── OAuthProtectedResourceMetadataController     # GET /.well-known/oauth-protected-resource
```

*(Примечание: `aifina_sync_accounting_facts` реализуется классом `FlexCrm\Modules\Billing\Application\Actions\SyncAifinaAccountingFactsAction` в клетке `apps/central`.)*

### 2.2. Модуль `AgentRuntime` (`modules/ai/AgentRuntime`, `flexcrm/mod-agent-runtime`, `FlexCrm\Modules\AgentRuntime\`)

Отвечает за асинхронный цикл шагов агента (`max_steps_per_run = 12`), 2-фазный серверный HITL `ConfirmationGate`, Taint Lattice + Taint Gate, шлюз токенизации ПДн `PiiVaultGateway` / `StreamingPiiDemasker`, 7-шаговый финансовый барьер `ControLlmWireMeteringAdapter` и транспорт к Rust-сайдкару `AgentHub`.

```text
modules/ai/AgentRuntime/
├── composer.json                                        # flexcrm/mod-agent-runtime [выведено из ADR-N08]
└── src/
    ├── Domain/                                          # [выведено из ADR-N08]
    │   ├── TransactionBoundaryViolationException        # zero-TX assertion (step 1)
    │   └── DispatchReplayDetectedException              # anti-replay assertion (step 4)
    ├── Application/
    │   ├── Queries/
    │   │   └── GetAgentRunStatusQuery.php               # agents_get_run_status
    │   ├── Actions/
    │   │   ├── CancelAgentRunAction.php                 # agents_cancel_run (Mutate HITL)
    │   │   └── ReconcileMeteredDispatchAction.php       # восстановление capture_v2 по fsync-квитанции при SIGKILL
    │   └── Services/                                    # [размещение по слоям выведено из ADR-N08]
    │       ├── ConfirmationGate                         # единый 2-фазный серверный HITL (ai_agt)
    │       ├── StrictHitlGateAuthorizer                 # проверка TTL <= 300s, D1, личный AppSeat аппрувера, D3, SoD, JCS at1:, taint ack
    │       ├── OutputClampingCalculator                 # зажим max_output_tokens
    │       └── PiiVaultGateway                          # maskModelRequest() -> ai.ai_pii_map (152-ФЗ)
    ├── Infrastructure/                                  # [выведено из ADR-N08]
    │   ├── AgentHubMeteredModelTransport                # оркестратор 7-шагового барьера + Unix/localhost сокет к Rust AgentHub
    │   ├── ControLlmWireMeteringAdapter                 # Wire вызовы reserve_v2, authorize_dispatch, release_v2, capture_v2, record_overdraft_v2
    │   ├── ActionJournal                                # append-only журнал подтверждений в ai_agt
    │   ├── ReceiptStore                                 # persistWithFsync() на диск до capture_v2 (S05)
    │   ├── StreamingPiiDemasker                         # потоковый конечный автомат (MAX_TOKEN_BYTES = 48, tailBuffer)
    │   └── [agentools/platform-chatom]                  # интеграция AST-блоков (agentools.ai-citation, artifact-ref, action-ref) -> Wire в messenger
    └── Presentation/                                    # [выведено из ADR-N08]
        └── ConfirmationApprovalController               # POST /v1/confirmations/{gateId}/{approve,reject}
```

### 2.3. Модуль `KnowledgeRag` (`modules/ai/KnowledgeRag`, `flexcrm/mod-knowledge-rag`, `FlexCrm\Modules\KnowledgeRag\`)

Отвечает за векторно-полнотекстовый поиск на `halfvec(1024)`, очереди инжеста (`knk-fast-text`, `knk-heavy-ocr`), курируемые отраслевые каталоги (`ai.ai_catalog_mounts`), Zero-Lag Batch Wire ACL (`Silent Exclusion`) и 152-ФЗ удаление субъекта (`ai.knowkit.purge_subject`).

```text
modules/ai/KnowledgeRag/
├── composer.json                                        # flexcrm/mod-knowledge-rag [выведено из ADR-N08]
└── src/
    ├── Domain/                                          # [выведено из ADR-N08]
    ├── Application/
    │   ├── Queries/
    │   │   ├── SearchKnowledgeChunksQuery.php           # knowledge_search
    │   │   ├── SearchCuratedCatalogsQuery.php           # knowledge_search_catalogs
    │   │   └── DiscloseEvidenceQuery.php                # knowledge_disclose_evidence
    │   ├── Actions/
    │   │   └── PurgeSubjectKnowledgeAction.php          # knowledge_purge_subject (Mutate HITL)
    │   └── Services/
    │       └── GroundedAnswerService                    # генерация ответа строго после Zero-Lag Batch Wire ACL
    ├── Infrastructure/                                  # [выведено из ADR-N08]
    │   └── (инжест knk-fast-text / knk-heavy-ocr Docling+Tesseract, HNSW halfvec(1024), батч-клиенты Wire ACL)
    └── Presentation/                                    # [выведено из ADR-N08]
```

### 2.4. Модуль `OfficeAiBridge` (`modules/ai/OfficeAiBridge`, `flexcrm/mod-office-ai-bridge`, `FlexCrm\Modules\OfficeAiBridge\`)

Отвечает за Office Protocol v1 (`vaulter-ai`: `office.search`, `office.read`, `office.describe`, `office.prepare`, `office.commit`), управление делегированиями `ai.v_ai_run_delegations`, запись предложений в `v_document_suggestions` и realtime-доставку через `RealtimeBroker` / `ProjectOfficeStream` (Redis Streams → Laravel Reverb).

```text
modules/ai/OfficeAiBridge/
├── composer.json                                        # flexcrm/mod-office-ai-bridge [выведено из ADR-N08]
└── src/
    ├── Domain/                                          # [выведено из ADR-N08]
    │   └── Contracts/
    │       └── RealtimeBroker                           # порт realtime-доставки (без суффикса Port/Interface; ADR-N29)
    ├── Application/
    │   ├── Queries/
    │   │   └── ExecuteOfficeProtocolQuery.php           # office_protocol
    │   └── Services/
    │       └── ProjectOfficeStream                      # курсорное восстановление + outbox intents (Laravel Reverb)
    ├── Infrastructure/                                  # [выведено из ADR-N08]
    │   └── (vaulter-ai адаптер Wire get-read-snapshot / apply-proposal, Redis Streams wakeup, Redis Lua 3-phase circuit breaker)
    └── Presentation/                                    # [выведено из ADR-N08]
```

### 2.5. Модуль `ExternalEgress` (`modules/ai/ExternalEgress`, `flexcrm/mod-external-egress`, `FlexCrm\Modules\ExternalEgress\`)

Чисто транспортный SSRF-шлюз (`Proxyma`) для исходящих вебхуков, ЭДО и защищённых межконтурных вызовов (`net-egress` через `proxyma`, mTLS/HMAC + RFC 8707 для `iFina`, схемный барьер `internal_whisper` перед `Proxyma`). **Напрямую в MCP для LLM не экспонируется (0 тулов).**

```text
modules/ai/ExternalEgress/
├── composer.json                                        # flexcrm/mod-external-egress [выведено из ADR-N08]
└── src/
    ├── Domain/                                          # [выведено из ADR-N08]
    ├── Application/                                     # [выведено из ADR-N08]
    ├── Infrastructure/                                  # [выведено из ADR-N08]
    │   └── Proxyma                                      # SSRF-безопасный исходящий транспорт (схема ai_pxm)
    └── Presentation/                                    # [выведено из ADR-N08]
```

---

## 3. Схемы PostgreSQL 19: `ai`, `ai_agt`, `ai_knk`, `ai_pxm` (+ `flexcrm_control.ai_metering`)

Все tenant-таблицы клетки `apps/ai` располагаются в БД `acc_<hex>`, подчиняются `ENABLE + FORCE ROW LEVEL SECURITY`, используют `RlsPolicyBuilder` с **раздельными покоммандовыми политиками** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`), некоррелированными подзапросами `(SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid)` (`InitPlan`) и строго префиксом GUC **`flexcrm.*`**. Все SQL `VIEW` создаются строго с `WITH (security_invoker = true)`.

### 3.1. Схема `ai` (`AUTHORIZATION ai_gateway_owner`)

В прочитанных документах явно определены следующие объекты схемы `ai`:

1. **`ai.ai_pii_map`** (канонический DDL из `03-MCP-AND-AI-COMPLETE-CATALOG.md`):
   - Поля: `id uuid PRIMARY KEY DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `token_short_id varchar(20) NOT NULL`, `pii_category varchar(24) NOT NULL CHECK (pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS'))`, `hmac_blind_index bytea NOT NULL CHECK (octet_length(hmac_blind_index) = 32)`, `encrypted_payload bytea NOT NULL CHECK (octet_length(encrypted_payload) >= 42)` (`XChaCha20-Poly1305`: `nonce 24B || ciphertext || tag 16B`, AAD = `PAE([account_id, company_id, pii_category, token_short_id])`), `dek_version smallint NOT NULL DEFAULT 1 CHECK (dek_version > 0)`, `subject_entity_type varchar(48)`, `subject_entity_id uuid`, `created_by_actor_id uuid NOT NULL`, `created_at timestamptz NOT NULL DEFAULT clock_timestamp()`, `expires_at timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '90 days')`.
   - Ограничения и индексы: `UNIQUE (company_id, pii_category, token_short_id)`, `UNIQUE (company_id, hmac_blind_index)`, partial index `ai_pii_map_subject_idx (company_id, subject_entity_type, subject_entity_id) WHERE subject_entity_id IS NOT NULL`, `ai_pii_map_expires_at_idx (expires_at)`.
   - RLS: 4 раздельные `RESTRICTIVE` политики (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) для `ai_gateway_runtime, ai_gateway_worker` по `flexcrm.active_company_id`; `GRANT SELECT, INSERT, UPDATE, DELETE`.
2. **`ai.ai_pii_erasure_journal`** (журнал уничтожения ПДн по Приказу РКН № 179, append-only, срок хранения 3 года):
   - Поля: `id uuid PRIMARY KEY DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `subject_identifier_ref varchar(255) NOT NULL`, `destroyed_categories text[] NOT NULL`, `is_system_name varchar(128) NOT NULL DEFAULT 'ИСПДн FlexCRM (подсистема AI/RAG)'`, `destruction_reason varchar(255) NOT NULL`, `destroyed_rows_count integer NOT NULL CHECK (destroyed_rows_count >= 0)`, `destroyed_at timestamptz NOT NULL DEFAULT clock_timestamp()`, `retain_until timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '3 years')`, `commission_act_ref varchar(128)`.
   - RLS: 2 `RESTRICTIVE` политики (`SELECT`, `INSERT`) для `ai_gateway_runtime, ai_gateway_worker`; `GRANT SELECT, INSERT`.
3. **`ai.ai_llm_dispatch_guards`**: таблица локального PG CAS (`INSERT ... ON CONFLICT DO NOTHING` + немедленный `COMMIT` до открытия сокета к `AgentHub` на шаге 5 биллингового барьера).
4. **`ai.ai_catalog_mounts`**: монтируемые курируемые отраслевые каталоги (по `CF-21` / `ADR-N34` устраняется конфликт двух разных `CREATE TABLE ai.ai_catalog_mounts` на `HEAD = 47ff495` от `2026_07_06` и `2026_12_01` путём консолидации в единую идемпотентную миграцию схемы `ai`).
5. **`ai.ai_rag_source_bindings`**: связки источников RAG с GIN-индексом по `subject_contact_ids` (используется в `ai.knowkit.purge_subject` для 152-ФЗ удаления).
6. **`ai.v_ai_run_delegations`**: делегирования запусков для `OfficeAiBridge` (`TTL <= 900s`, `host_scope_hash`, `policy_epoch_at_issue`).

### 3.2. Схема `ai_agt` (`AgentRuntime` и `AgenTools`)

- Принадлежит модулю `AgentRuntime` (`8` таблиц `ai_agt` для изоляции `agentools/platform-chatom`, хранения ходов/`run_id`, AST-блоков `agentools.ai-citation`, `artifact-ref`, `action-ref`, состояния 2-фазного `ConfirmationGate` с `at1:` JCS-хешем и append-only `ActionJournal`).
- Точный поимённый список всех 8 таблиц `ai_agt` и их DDL в двух прочитанных файлах не приведён *(зафиксировано в `specs/S03` / `decisions/07`)*.

### 3.3. Схема `ai_knk` (`KnowledgeRag` / `KnowKit`)

- Принадлежит модулю `KnowledgeRag`: хранит чанки, эмбеддинги строго типа **`halfvec(1024)`** (индекс HNSW с `halfvec_cosine_ops`, `m=16`, `ef_construction=128`, создаваемый через `CREATE INDEX CONCURRENTLY` на прямом коннекте) и метаданные `coarse_partition_key` / `company_id` для SQL pre-filter.
- Точный поимённый список таблиц `ai_knk` в двух прочитанных файлах не приведён.

### 3.4. Схема `ai_pxm` (`ExternalEgress` / `Proxyma`)

- Закреплена за модулем `ExternalEgress` (одна схема = один владелец, `ADR-N07` / `DECISIONS.md §1`). Точный поимённый список таблиц `ai_pxm` в двух прочитанных файлах не приведён.

---

## 4. Stateless `McpHub` (`2026-03-26`), Progressive Discovery и 5D-сужение доступа

### 4.1. Протокол MCP и Dual-Handshake (`knowkit/mcp-bridge`)

`McpHub` работает поверх `KnowKit\McpBridge\Server\StatelessMcpServer` без серверного состояния в памяти PHP-FPM/Redis и без долгоживущих SSE-соединений (`GET /mcp` → `405`).

| Аспект | Внешний клиент `2025-11-25` | Внутренний канон `2026-03-26` | Stateless `2026-07-28` (SEP-2567 / 2575 / 2322) | Поведение `McpStreamableHttpController` |
|---|---|---|---|---|
| **Рукопожатие** | `initialize` | `initialize` или `server/discover` | `server/discover` (без `initialize`) | Dual-handshake поверх единого stateless-ядра |
| **`Mcp-Session-Id`** | Опциональный заголовок | Не создаёт state | Запрещён | Серверный state не создаётся; входящий заголовок не используется для authz |
| **Версионирование** | `protocolVersion` в `initialize` | Заголовки `Mcp-Method` / `Mcp-Name` + `_meta` | `_meta.protocolVersion` в каждом вызове | Нормализация версии в `McpEnvelopeContext` до маршрутизации |
| **Вызов и кэш** | `tools/list`, `tools/call` | `tools/list` + `ToolAnnotations` + `InputRequiredResult` | `resultType: "complete"`, `ttlMs`, `cacheScope` | Единый ответ с `structuredContent`, `ttlMs`, `cacheScope`, `InputRequiredResult` |
| **Имена тулов** | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | **0 точек** в `name`; логическое имя в `x-flexcrm-logical-tool` |

### 4.2. Защита транспорта и 3-контурная аутентификация `Tx0` (`FlexMcpScopeAuthenticator`)

Выполняется **строго в фазе `Tx0`** до парсинга `params.arguments` и до открытия любой транзакции PG:
1. **DNS Rebinding Guard:** `Origin` разбирается через PHP 8.6 `Uri\Rfc3986\Uri` и сверяется с allowlist; нарушение → `403 Forbidden` (`mcp.origin_forbidden`).
2. **OAuth 2.1 Sec. 5:** наличие `access_token` в query string немедленно отклоняется (`401 invalid_request`).
3. **Тройной контур креденшалов:**
   - `FlexCrm-Assertion` *(N−1: `X-Flex-Assertion`)* `<payloadB64>.<sigB64>`: `sodium_crypto_sign_verify_detached()` ключом `apps/central`, `exp` check, `aud === 'https://ai.flexcrm.ru/mcp'`.
   - `Bearer fpat_v1_*` (Tenant PAT): подписанный Wire RPC `POST /internal/v1/identity/tokens/verify-pat` к `apps/central` с проверкой `rev_epoch`.
   - Внешний OAuth 2.1 Bearer JWT (RFC 8707 / RFC 9728): обязательное равенство `resource` / `aud === 'https://ai.flexcrm.ru/mcp'` (Zero Token Passthrough). При нехватке скоупа возвращается `401`/`403` с `WWW-Authenticate: Bearer error="insufficient_scope", scope="<needed>", resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"` (**Step-Up Authorization Flow**).
4. После верификации читается `policy_epoch` из Redis, вычисляется `host_scope_hash` (`BLAKE2b-256`) и конструируется `FlexMcpScopeContext`.

### 4.3. Схема дескриптора `mcp-tool-descriptor.v2.schema.json` и двойной рубеж W9/S11

- Все нативные тулы (262 тула по системе, включая 12 в `apps/ai` и проксируемые `aifina_*`) компилируются AOT-компилятором `ManifestCompiler` (`tools/bin/manifest-compile`) в подписанные `JCS-SHA256` + `Ed25519` артефакты `contracts/<cell>/mcp-tools.json`.
- **W9/S11 Boundary-Free + No-Float:**
  - *Build-time* (`ManifestCompiler` + `RecursiveBoundarySchemaValidator`): рекурсивный обход `properties`, `items`, `oneOf`, `anyOf`, `allOf`, `$defs` запрещает граничные ключи (`tenant_id`, `account_id`, `company_id`, `actor_id`, `active_role_id`, `scope`, `grants`, `host_scope_hash`, в т.ч. camelCase) и JSON-тип `"number"` (разрешены только `"integer"` `*_minor` и `"string"` с `x-flex-type: "decimal"` для `brick/math`).
  - *Runtime*: `StrictJsonLexicalGuard` до `json_decode()` отклоняет дублирующиеся ключи JSON (`400 mcp.duplicate_json_key`, S02), а `DynamicToolsetCatalog::assertBoundaryFreeRecursive($rawArgs, '$')` отвергает граничные ключи и `is_float()` на любой глубине.

### 4.4. Provider-Adaptive Progressive Discovery (8 Pinned Meta-Tools, `-78%` контекста)

8 закреплённых мета-тулов (`knowkit/context-compilers`, ~29 900 billed tokens за 8 ходов = **−78%** к монолиту >59K токенов):
1. `mcp_discover_tools` (`mcp.discover_tools`) — поиск релевантных тулов в $D_1 \cap D_2 \cap D_3 \cap D_4$.
2. `mcp_describe_tool` (`mcp.describe_tool`) — полная JSON Schema 2020-12 (`input_schema`, `output_schema`), HITL-политика и лимиты.
3. `mcp_invoke_tool` (`mcp.invoke_tool`) — вызов обнаруженного тула через `DynamicToolsetCatalog`, Taint Gate, PII Gateway и `ConfirmationGate`.
4. `mcp_list_domains` (`mcp.list_domains`) — сводка доступных доменов и счётчиков (`Read` / `Mutate Auto` / `Mutate HITL`).
5. `mcp_confirmation_status` (`mcp.confirmation_status`) — статус, TTL и итог `ConfirmationGate` по `gate_id` без мутаций.
6. `knowledge_search` (`knowledge.search`) — семантический + FTS поиск `KnowKit` (`halfvec(1024)`) и `catalog_mounts` с Zero-Lag Batch Wire ACL.
7. `knowledge_disclose_evidence` (`knowledge.disclose_evidence`) — живая перепроверка ACL и раскрытие фрагментов (при отзыве — silent exclusion `EVIDENCE_NOT_FOUND`).
8. `office_protocol` (`office.protocol`) — единая точка `vaulter-ai` (`office.search`, `office.read`, `office.describe`, `office.prepare`, `office.commit`) под `v_ai_run_delegations`.

**Профили выдачи:**
- **Внешний `POST /mcp` (`tools/list`):** по умолчанию ровно 8 Pinned Meta-Tools + `domainSummary`; при заголовке `FlexCrm-Mcp-Catalog-Mode: full` *(N−1: `X-Mcp-Catalog-Mode: full`)* — детерминированная пагинация `cursor` (`pageSize = 50`, `ksort`).
- **Внутренний цикл `AgentRuntime -> AgentHub`:**
  - *Anthropic (Claude):* лексикографически отсортированный (`ksort`) массив $D_1 \cap D_2 \cap D_3 \cap D_4$, где у 8 pinned тулов `defer_loading: false` и `cache_control: {"type": "ephemeral"}` на 8-м туле (`office_protocol`), а остальные — `defer_loading: true`; `mcp_discover_tools` возвращает блоки `{"type": "tool_reference", "tool_name": "..."}`.
  - *OpenAI / Google Gemini / Grok:* массив `tools[]` **заморожен на 8 Pinned Meta-Tools на всю жизнь `AgentRun`**; индекс доменов (~1 575 токенов) кладётся в кэшируемый `developer`-блок, а найденные схемы подгружаются в хвост `messages` и вызываются через `mcp_invoke_tool`.

### 4.5. 5-мерное сужение доступа (`D1 ∩ D2 ∩ D3 ∩ D4 ∩ D5`) и отзыв (`policy_epoch`)

$$\text{Allowed}(t) = D_1(\text{AccountTariff}) \cap D_2(\text{UserAppSeats}_{\text{actor}}) \cap D_3(\text{SingleActiveRole}_{\text{company, role}}) \cap D_4(\text{AgentAllowlist}) \cap D_5(\text{ResourceACL})$$

- **$D_1$ (`AccountTariff`):** слоты (`plan:base`, `app:<slug>`, `addon:<slug>`) и фичи в Ed25519-снапшоте `EntitlementSnapshot v2` (`< 16 KiB` из Redis `{ent:<accountId>}`, `< 0.3 мс`); в `suspended_readonly` / `blocked_over_quota` все мутирующие тулы исключаются.
- **$D_2$ (`UserAppSeats`):** личное активное место сотрудника (`access.acc_app_seat_assignments` + `app_seat_epoch`) для тулов с непустым `required_app_seat`. **`company_owner` без личного `AppSeat` получает `403 access.app_seat_required`**.
- **$D_3$ (`SingleActiveRole`):** наличие `required_permissions` ровно в одной активной роли (`|active_roles| = 1`) в `active_company_id` через `AzGuard`. Wildcard-права (`*`, `ai.*`, `.*`) в `FlexMcpScopeContext` бросают `\DomainException` (`S11 Violation`).
- **$D_4$ (`AgentAllowlist`):** белый список тулов агента/делегации/токена (`null` = всё из $D_1 \cap D_2 \cap D_3$).
- **$D_5$ (`ResourceACL` + 4-контурный FLS):** проверяется в `OperationPipeline` `Tx1` целевой клетки (`AzGuard`, `access.verify_epoch_fence_v1()`, `ltree`, `acc_entity_shares`, Vaulter ACL, PG 19 `FORCE RLS`, `FieldPolicyEnforcer` / `FlsPolicyEnforcer`).
- **Мгновенный отзыв (`{authz:<account_id>}` в Redis Cluster):** 4 монотонные эпохи (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`) сводятся в `host_scope_hash = BLAKE2b_256(account_id | company_id | actor_id | active_role_id | sorted_csv(user_app_seats) | tariff_snapshot_id | policy_epoch | role_epoch | app_seat_epoch)`. При инкременте `DynamicToolsetCatalog` немедленно блокирует вызов, открытые `ConfirmationGate` со старым `host_scope_hash` аннулируются, внешним клиентам уходит `notifications/tools/list_changed`, а во внутренний диалог пишется `<scope_delta>` в хвост `messages` без сброса prefix cache.

---

## 5. `AgenTools` Runtime, 2-фазный `ConfirmationGate`, `ControLlmWireMeteringAdapter` CAS и Rust `AgentHub` (`bwrap`)

### 5.1. Исполнительный контур `AgentRuntime`

- `POST /v1/runs` валидирует 5D-контекст, пишет ход в `ai_agt` и ставит задачу в `ai-agent-turns` (`< 15 мс`).
- Потолок рекурсии `max_steps_per_run = 12`; перед каждым шагом и вызовом LLM проверяется per-tenant/per-run kill-switch в Redis.
- **In-Process Tool Dispatch (`ADR-N33`):** воркер `AgentRuntime` вызывает `WireOperationMcpExecutor` **в памяти `apps/ai`** без HTTP-петли `/mcp`, прогоняя `DynamicToolsetCatalog`, `BoundaryGuard`, `TaintGate`, `PiiGateway`, `ConfirmationGate` и подписанный Wire RPC (`FlexCrm-*`, бюджет `WireDeadlineBudget >= 201ms`).
- **Изоляция `agentools/platform-chatom`:** AST-блоки (`agentools.ai-citation`, `artifact-ref`, `action-ref`) сохраняются в 8 таблицах `ai_agt` и доставляются в `apps/messenger` через Wire `POST /internal/v1/messenger/messages/append-structured-blocks` (`0` прямых SQL в `messenger.*`).

### 5.2. Единый 2-фазный серверный HITL `ConfirmationGate` (`CF-19`, `ADR-N31`)

Общий серверный контур для MCP `elicitation/create` (`InputRequiredResult`) и REST CRM (`POST /v1/confirmations/{gateId}/{approve,reject}`):
1. **Фаза 1 (создание гейта):** `WireOperationMcpExecutor` выполняет Wire Dry-Run в целевую клетку, получает `diff_preview` + `expected_entity_version` и создаёт запись `ConfirmationGate` в `ai_agt` с `TTL <= 300s`, `host_scope_hash`, `taint_escalated` и SHA-256 RFC 8785 JCS-хешем (`at1:...`) над `{account_id, company_id, tool, args, entity_id, expected_version}`. В PHP 8.6 из-за изменения `trim()` (вырезание `\f`) перед JCS используется только явная маска `trim($v, " \n\r\t\v")`.
2. **Фаза 2 (`StrictHitlGateAuthorizer` при Approve):**
   - Проверка `TTL <= 300s` и `status === 'pending'`.
   - Живая перепроверка $D_1$ тарифа, **личного `AppSeat` у аппрувера ($D_2$)** и capability в его текущей `activeRoleId` ($D_3$, без wildcard) + актуальности всех 4 эпох.
   - Принцип 4 глаз (SoD) для `confirmation_policy.mode === 'always_two_phase'`: `approverActorId !== requesterActorId`.
   - При `taintEscalated === true` обязателен `explicitTaintWarningAcknowledged === true` (иначе `422 ai.taint_acknowledgement_required`).
   - Проверка `hash_equals(payload_jcs_hash)` и захват ключа идемпотентности `at1:...` на **24 часа (`86400s`)**.
   - Wire Commit с заголовками `FlexCrm-Idempotency-Key: at1:...` и `FlexCrm-Expected-Entity-Version`. При `409 crm.occ_version_drift` ключ `at1:` освобождается и требуется пересоздание гейта; при успехе результат фиксируется в append-only `ActionJournal` (`ai_agt`).

### 5.3. 7-шаговый финансовый барьер `ControLlmWireMeteringAdapter` и Rust `AgentHub` (`bwrap`)

Реализуется в `AgentHubMeteredModelTransport` (строго 0 сетевого I/O внутри транзакций PG `S04`):
1. **Zero-TX Assertion:** `assert($db->connection('tenant')->transactionLevel() === 0)` → иначе `TransactionBoundaryViolationException`.
2. **Токенизация ПДн (короткая TX):** `PiiVaultGateway::maskModelRequest()` в `acc_<hex>.ai.ai_pii_map` + `COMMIT`.
3. **Клэмпинг и Резерв:** `OutputClampingCalculator` ограничивает `max_output_tokens`; Wire RPC `POST /internal/v1/ai-metering/reservations/reserve` (`controllm.reserve_v2`) в `flexcrm_control.ai_metering`.
4. **Анти-реплей:** вызов `authorize_dispatch` в `apps/central` с проверкой `$authResult->replayed === false` (иначе `DispatchReplayDetectedException`).
5. **Локальный PG CAS (`ai.ai_llm_dispatch_guards`):** атомарный `INSERT ... ON CONFLICT DO NOTHING` + `COMMIT` **до** открытия сокета к `AgentHub`.
6. **Стриминг через `AgentHub` (Rust Axum 0.8 + `bwrap --unshare-net`):**
   - Вызов по Unix-сокету / localhost к Rust-сайдкару `AgentHub`, который обеспечивает PAMWS-квоты провайдеров (Claude, Gemini, Codex, Grok) и изоляцию в `bwrap --unshare-net` (вкл. `SmetaValidator` по Методике Минстроя № 421/пр для вертикали `Construction`).
   - Дельты проходят через `StreamingPiiDemasker` и публикуются в Redis Streams → Laravel Reverb (`:8081`). При сбое до старта генерации выполняются `markReleased` + Wire `release_v2`.
7. **S05 Fsync-квитанция и расчёт:** `ReceiptStore::persistWithFsync()` на диск **до** Wire `capture_v2` / `record_overdraft_v2` и `markCaptured`. При `SIGKILL` между шагами 6 и 7 воркер `ReconcileMeteredDispatchAction` завершает расчёт по квитанции на диске.

---

## 6. `Taint Lattice` и 152-ФЗ шлюз токенизации ПДн (`ai.ai_pii_map`)

### 6.1. Монотонная решётка загрязнения (`1.01x` оверхеда)

$$\text{TRUSTED\_SYSTEM} \sqsubset \text{TRUSTED\_ACTOR} \sqsubset \text{INTERNAL\_STRUCTURED} \sqsubset \text{UNTRUSTED\_INTERNAL\_TEXT} \sqsubset \text{UNTRUSTED\_EXTERNAL}$$

- **Spotlighting (`Phase::ContextData`):** данные из писем, сделок/задач, чанков `KnowKit`, документов `Vaulter` и сообщений `Messenger` оборачиваются в `Phase::ContextData` с per-run HMAC-разделителем и монотонно поднимают `run_taint_level` минимум до `UNTRUSTED_INTERNAL_TEXT` (внешние письма/вебхуки/омниканал — до `UNTRUSTED_EXTERNAL`).
- **Confused-Deputy Taint Gate:** при `run_taint_level ∉ {TRUSTED_SYSTEM, TRUSTED_ACTOR, INTERNAL_STRUCTURED}` `WireOperationMcpExecutor` аппаратно блокирует `mutate_auto` для категорий `external_egress`, `send_external_message`, `bulk_export`, `permission_grant`, `share_public`, `url_preview_fetch`, переводя вызов в `ConfirmationGate` (`taintEscalated = true`).
- **Quarantined LLM & Markdown Guard:** разбор сырых внешних заявок/писем выполняется моделью с `tools = []` и строгой enum/integer JSON Schema; эксфильтрация через Markdown-картинки (`![...](https://...)`) блокируется AST-санитайзером `platform-chatom` и заголовком `CSP img-src 'self'`.

### 6.2. Двухпроходный шлюз токенизации ПДн (`< 4 мс`, 0 байт ПДн в `AgentHub` и LLM)

1. **Проход 1 (словарно-морфологический):** известные ФИО и инициалы контактов `Sales` и сотрудников `Organization` текущей компании склоняются по 6 русским падежам (`nom, gen, dat, acc, ins, pre`) и подменяются токенами `[[PII:PERSON:p042:dat]]`.
2. **Проход 2 (контрольные суммы ФНС/СФР):**
   - **ИНН-10 юрлица** (`\d{10}`, чек-сумма `[2,4,10,3,5,9,4,6,8]`) — **НЕ маскируется**.
   - **ИНН-12 физлица/ИП** (`\d{12}`, 11-й и 12-й разряды) → `[[PII:INN_FL:<id>]]`.
   - **СНИЛС** (11 цифр `> 001-001-998`, mod 100/101) → `[[PII:SNILS:<id>]]`.
   - **Паспорт РФ** (серия/номер + ОКАТО/год/контекст, исключая ИНН-10) → `[[PII:PASSPORT_RF:<id>]]`.
   - **Телефоны** (`E.164`), **Email**, **Банковские карты (`CARD_PAN`)**, **Адреса (`ADDRESS`)** → соответствующие токены + 32-байтный `hmac_blind_index`.
3. **Криптография и хранение:** значения шифруются `XChaCha20-Poly1305` с `AAD = PAE([account_id, company_id, pii_category, token_short_id])` в `ai.ai_pii_map` (TTL `90 days`), а акты уничтожения пишутся в `ai.ai_pii_erasure_journal` (хранение `3 years`, Приказ РКН № 179).
4. **`StreamingPiiDemasker` (`MAX_TOKEN_BYTES = 48`):** конечный автомат с `tailBuffer` до 48 байт склеивает плейсхолдеры `[[PII:...]]`, разорванные произвольно по границам SSE/WS-чанков, не задерживая обычные скобки вроде `[№12]`.

---

## 7. `KnowKit` RAG (`halfvec(1024)`) и Zero-Lag Batch Wire ACL

- **Векторный индекс (`ai_knk`):** строго **`halfvec(1024)`** + `halfvec_cosine_ops` (`m=16, ef_construction=128`, ~2.70 GiB / 1M чанков против 8.09 GiB у `vector(1536)`), строится строго через `CREATE INDEX CONCURRENTLY` на прямом коннекте.
- **Параметры поисковой транзакции:**
  ```sql
  SET LOCAL hnsw.iterative_scan = 'relaxed_order';
  SET LOCAL hnsw.ef_search = 100;
  SET LOCAL hnsw.max_scan_tuples = 20000;
  SET LOCAL hnsw.scan_mem_multiplier = 2;
  ```
- **Очереди инжеста с backpressure:** `knk-fast-text` (`< 64 KB`, SLA `< 3 с`) и `knk-heavy-ocr` (Docling + Tesseract RU/EN, `<= 50 MB`, `<= 150` стр., макс. `2` одновременных OCR-задачи на тенанта).
- **Отраслевые каталоги (`ai.ai_catalog_mounts`):** монтируются read-only при наличии соответствующего `AppSeat` у актора; миграционная коллизия `HEAD = 47ff495` (дубль `CREATE TABLE`) ликвидируется по `CF-21`.
- **Zero-Lag Batch Wire ACL & Silent Exclusion:** SQL pre-filter отбирает по `company_id` + `coarse_partition_key`; по top-40 кандидатам выполняется онлайн батч-вызов Wire RPC к клетке-владельцу (`files.acl.evaluate_batch` / `entities.resolve_access_batch`) до `GroundedAnswerService` и повторно в `knowledge_disclose_evidence` (**0 мс лага отзыва прав**). Запрещённые чанки молча отбрасываются (`EVIDENCE_NOT_FOUND`).
- **Удаление по 152-ФЗ (`ai.knowkit.purge_subject`):** очищает `ai_knk`, `ai_agt` и `ai.ai_pii_map` по GIN-индексу `ai.ai_rag_source_bindings.subject_contact_ids` и фиксирует акт в `ai.ai_pii_erasure_journal` (ошибочные дубли файлов в `apps/feed` удаляются).

---

## 8. `OfficeAiBridge` (`vaulter-ai`) и `ProjectOfficeStream` (Laravel Reverb + Redis Streams)

- **2 Wire-контракта с `apps/files`:**
  1. `POST /internal/v1/files/documents/get-read-snapshot` — ACL + FLS + 4-векторный `pv` + AEAD `read_token` (`TTL 900s`) + ссылка `knk_document_id` для бинарных PDF/DOCX/XLSX.
  2. `POST /internal/v1/files/documents/apply-proposal` — проверка `expected_base_revision`, `idempotency_key: "at1:..."`, Yjs `strict_profile = true`, запись **строго в `v_document_suggestions` (tracked changes)** без прямой мутации основного `Y.Doc` до акцепта человеком.
- **4 runtime-барьера:** (1) `Entitlement & AppSeat` (`feature:office_ai` + `AppSeat` + kill-switch); (2) `Snapshot ACL & Taint` (`UNTRUSTED_INTERNAL_TEXT` + `Phase::ContextData`); (3) `Delegation TTL & Metering` (`ai.v_ai_run_delegations` с `TTL <= 900s`, `host_scope_hash`, `policy_epoch_at_issue`, `WITH (security_invoker = true)` для любых VIEW + `ControLLM` CAS); (4) `Proposal Commit & Strict Yjs`.
- **Realtime-доставка (`CF-13`, `ADR-N29`):** **0 PG `LISTEN/NOTIFY`** (совместимость с PgBouncer `transaction` mode). Выход `StreamingPiiDemasker` и события `OfficeAiBridge` доставляются через **Redis Streams wakeup → Laravel Reverb (`:8081`)** за портом `RealtimeBroker` с изоляцией `{accountId}` (`pusher:signin`), курсорным дочитыванием `ProjectOfficeStream` + outbox intents и Redis Lua 3-phase circuit breaker.

---

## 9. Снятие ошибочного бана `aifina` в `CanonicalToolRegistry` и каталог тулов

- **Исправление `CF-22` / `ADR-N24`:** на `HEAD = 47ff495` в `CanonicalToolRegistry.php:21` действует бан `aifina`. По замороженному решению бан **снимается**: `iFina` (`aifina`, `trust_tier: first_party_sibling`, слот `app:accounting`, собственная БД) подключается под единой оболочкой CRM и через прокси-диспетчер `McpHub` поверх `Proxyma` mTLS/HMAC + RFC 8707 audience token (`0` token passthrough), с проверкой `schema_sha256` (защита от Tool Poisoning / Rug-Pull) и сохранением N−1 контракта `AiFinaExportPort`.
- **Доступ к 9 тулам `aifina_*`** (8 проксируемых `Aifina*` в `McpHub` + `aifina_sync_accounting_facts` в `central`/`Billing`) открывается строго при наличии активного слота `app:accounting` ($D_1$) и **личного `AppSeat` `app:accounting`** у актора и аппрувера ($D_2$).

### Каталог исполнимых MCP-тулов клетки `apps/ai` (12) и проксируемых тулов `iFina` (9)

*(Всего по системе в `03-MCP-AND-AI-COMPLETE-CATALOG.md` зафиксировано **262** исполнимых тула: 128 Read + 60 Mutate Auto + 74 Mutate HITL; в заголовке сводки §5.0 указана опечатка «228», сразу уточнённая в примечании к сумме таблицы = `262`.)*

| MCP Tool Name | Модуль | Класс (`*Query` / `*Action`) | Режим | Permission | Тариф / Слот |
|---|---|---|---|---|---|
| `mcp_discover_tools` | `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_describe_tool` | `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_invoke_tool` | `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_list_domains` | `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\ListMcpDomainsQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_confirmation_status` | `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `knowledge_search` | `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchKnowledgeChunksQuery` | Read | `knowledge.chunk.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_search_catalogs` | `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchCuratedCatalogsQuery` | Read | `knowledge.catalog.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_disclose_evidence` | `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\DiscloseEvidenceQuery` | Read | `knowledge.chunk.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_purge_subject` | `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Actions\PurgeSubjectKnowledgeAction` | Mutate HITL | `knowledge.erasure.execute` | `plan:base` (`compliance.erasure.enabled`) |
| `agents_get_run_status` | `AgentRuntime` | `FlexCrm\Modules\AgentRuntime\Application\Queries\GetAgentRunStatusQuery` | Read | `agents.run.view` | `plan:base` (`ai.agents.enabled`) |
| `agents_cancel_run` | `AgentRuntime` | `FlexCrm\Modules\AgentRuntime\Application\Actions\CancelAgentRunAction` | Mutate HITL | `agents.run.cancel` | `plan:base` (`ai.agents.enabled`) |
| `office_protocol` | `OfficeAiBridge` | `FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolQuery` | Read | `office_ai.session.use` | `plan:base` (`office_ai.core.enabled`) |
| `aifina_get_counterparty_balance` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceQuery` | Read | `aifina.ledger.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_list_journal_entries` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\AifinaListJournalEntriesQuery` | Read | `aifina.ledger.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_get_invoice_reconciliation` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetInvoiceReconciliationQuery` | Read | `aifina.reconciliation.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_list_bank_statements` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\AifinaListBankStatementsQuery` | Read | `aifina.bank.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_get_tax_calendar` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetTaxCalendarQuery` | Read | `aifina.tax.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_sync_accounting_facts` | `central` / `Billing` | `FlexCrm\Modules\Billing\Application\Actions\SyncAifinaAccountingFactsAction` | Mutate Auto | `aifina.facts.sync` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_create_payment_draft` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Actions\AifinaCreatePaymentDraftAction` | Mutate HITL | `aifina.payment.create` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_post_primary_document` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Actions\AifinaPostPrimaryDocumentAction` | Mutate HITL | `aifina.document.post` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_issue_upd_document` | `federated` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Actions\AifinaIssueUpdDocumentAction` | Mutate HITL | `aifina.upd.issue` | `app:accounting` (`aifina.upd.enabled`) |
