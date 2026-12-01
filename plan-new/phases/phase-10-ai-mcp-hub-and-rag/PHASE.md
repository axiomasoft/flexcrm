# Phase 10: Промышленная клетка `apps/ai` — Stateless `McpHub`, `AgenTools` 2-Phase HITL, `ControLLM` CAS + `AgentHub` (`bwrap`), `Taint Lattice`, 152-ФЗ PII Gateway, `KnowKit` RAG (`halfvec`) и `OfficeAiBridge` (`Reverb`)

> **Статус фазы:** Запланирована к последовательному исполнению после завершения `Phase 09` (`E9.5`).  
> **Следующая фаза:** `Phase 11` (`E11.1` — prod-runtime, контейнеры `cell-slim`/`cell-files-heavy`, PgBouncer 1.26.1, Reverb, `FpmPoisonReplacementTest`).  
> **Источники канона:** [`plan-new/DECISIONS.md`](../../DECISIONS.md) (`ADR-N01..ADR-N04`, `ADR-N07..ADR-N09`, `ADR-N24`, `ADR-N29..ADR-N35`, `CF-07..CF-10`, `CF-13`, `CF-19`, `CF-21`, `CF-22`, `S00..S21`), [`plan-new/03-MCP-AND-AI-COMPLETE-CATALOG.md`](../../03-MCP-AND-AI-COMPLETE-CATALOG.md), [`plan-new/domains/07-ai-mcp-hub-agent-runtime-rag-pii-and-office-ai.md`](../../domains/07-ai-mcp-hub-agent-runtime-rag-pii-and-office-ai.md), [`plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](../../06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md).

---

## 1. Цель и архитектурный периметр Phase 10

Phase 10 переводит клетку `apps/ai` (`flexcrm/app-ai`, локальный PSR-4 `App\`) в промышленное состояние по всем контурам безопасности, лицензирования, биллинга и производительности:

1. **Федеративный stateless `McpHub` (`E10.1`):** транспорт JSON-RPC 2.0 / MCP поверх `KnowKit\McpBridge\Server\StatelessMcpServer` (профиль `2026-03-26` + dual-handshake `2025-11-25` / `2026-07-28`, запрет SSE `GET /mcp -> 405`), `Tx0`-аутентификация (`FlexMcpScopeAuthenticator`: DNS Rebinding guard через `Uri\Rfc3986\Uri`, OAuth 2.1 Sec. 5, `FlexCrm-Assertion` Ed25519 / PAT `fpat_v1_*` / OAuth 2.1 RFC 8707 + RFC 9728 Step-Up), двойной рубеж W9/S11 (`StrictJsonLexicalGuard` + `RecursiveBoundarySchemaValidator` + `assertBoundaryFreeRecursive`, `0` `float`), Progressive Tool Discovery (`knowkit/context-compilers`, 8 Pinned Meta-Tools, `−78%` расхода контекста без сброса prompt-кеша), 5D-сужение доступа ($D_1 \cap D_2 \cap D_3 \cap D_4 \cap D_5$), мгновенный отзыв по `policy_epoch` / `host_scope_hash` и снятие ошибочного бана `aifina` (`CF-22`) с проверкой `schema_sha256` и личного `AppSeat`.
2. **Исполнительный контур `AgentRuntime` (`E10.2`):** неблокирующий `POST /v1/runs` (`< 15 мс`, очередь Redis `ai-agent-turns`, канал Laravel Reverb `{accountId}`, `max_steps_per_run = 12`, kill-switch), in-process диспетчеризация `WireOperationMcpExecutor` без HTTP-петли `/mcp`, изоляция `agentools/platform-chatom` в 8 таблицах `ai_agt` + Wire-доставка AST-блоков в `apps/messenger`, единый 2-фазный серверный HITL `ConfirmationGate` (`at1:` RFC 8785 JCS с фиксом PHP 8.6 `trim($v, " \n\r\t\v")`, `TTL <= 300s`, личный `AppSeat` аппрувера, SoD, `409 crm.occ_version_drift`, `ActionJournal`) и 7-шаговый финансовый барьер `ControLlmWireMeteringAdapter` + `AgentHubMeteredModelTransport` CAS (`ai.ai_llm_dispatch_guards`, `ReceiptStore::persistWithFsync()`, `ReconcileMeteredDispatchAction`, Rust `AgentHub` Axum 0.8 + `bwrap --unshare-net`).
3. **Защита от Prompt Injection и 152-ФЗ PII (`E10.3`):** 5-уровневая монотонная `Taint Lattice` (`TRUSTED_SYSTEM ⊏ TRUSTED_ACTOR ⊏ INTERNAL_STRUCTURED ⊏ UNTRUSTED_INTERNAL_TEXT ⊏ UNTRUSTED_EXTERNAL`, `1.01x` оверхеда), Spotlighting `Phase::ContextData`, Confused-Deputy Taint Gate (принудительный HITL по 6 категориям с `explicitTaintWarningAcknowledged`), Quarantined LLM (`tools = []`) + AST/CSP защита от Markdown-эксфильтрации, двухпроходный шлюз токенизации ПДн (`< 4 мс`, `0` байт открытых ПДн в `AgentHub` и LLM: 6 русских падежей `[[PII:PERSON:p042:dat]]` + чек-суммы ФНС/СФР при открытом ИНН-10 юрлиц, `XChaCha20-Poly1305` в `ai.ai_pii_map` + `ai.ai_pii_erasure_journal`) и потоковый демаскер `StreamingPiiDemasker` (`MAX_TOKEN_BYTES = 48`).
4. **RAG и Офисный ИИ-мост (`E10.4`):** `KnowledgeRag` на `halfvec(1024)` + HNSW `halfvec_cosine_ops` (`CREATE INDEX CONCURRENTLY`), очереди `knk-fast-text` / `knk-heavy-ocr`, консолидация миграции `ai.ai_catalog_mounts` (`CF-21`), Zero-Lag Batch Wire ACL (`Silent Exclusion` `EVIDENCE_NOT_FOUND`), 152-ФЗ удаление `PurgeSubjectKnowledgeAction` (`ai.knowkit.purge_subject`) с вычисткой 2 ошибочных файлов из `apps/feed`; и `OfficeAiBridge` (`vaulter-ai`) с 2 Wire-контрактами в `apps/files`, 4 runtime-барьерами, `ai.v_ai_run_delegations` (`TTL <= 900s`), `v_document_suggestions` и доставкой через Redis Streams wakeup → Laravel Reverb (`:8081`) за интерфейсом `RealtimeBroker` (`ProjectOfficeStream`, `0` PG `LISTEN/NOTIFY`).
5. **Квалификация полного каталога и E2E Security Gate (`E10.5`):** AOT-компиляция, проверка по `mcp-tool-descriptor.v2.schema.json` и Ed25519+JCS подписание всех **262** исполнимых MCP-инструментов (**128 Read + 60 Mutate Auto + 74 Mutate HITL**; 0 точек, без `mcp__`, `<= 64` симв., 0 `"number"`/`float`, 0 граничных полей, 0 ручных `*McpTool`), а также сквозной E2E-стенд безопасности клетки `apps/ai` и прогон 12-шагового `tools/bin/gate`.

---

## 2. Границы клетки `apps/ai`, роли и схемы PG 19

- **Модули (строго 2 уровня `modules/ai/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\<Module>\`):**
  - `modules/ai/McpHub` (`flexcrm/mod-mcp-hub`, `FlexCrm\Modules\McpHub\`)
  - `modules/ai/AgentRuntime` (`flexcrm/mod-agent-runtime`, `FlexCrm\Modules\AgentRuntime\`)
  - `modules/ai/KnowledgeRag` (`flexcrm/mod-knowledge-rag`, `FlexCrm\Modules\KnowledgeRag\`)
  - `modules/ai/OfficeAiBridge` (`flexcrm/mod-office-ai-bridge`, `FlexCrm\Modules\OfficeAiBridge\`)
  - `modules/ai/ExternalEgress` (`flexcrm/mod-external-egress`, `FlexCrm\Modules\ExternalEgress\`, `Proxyma`, `0` прямых MCP-тулов)
- **Роли кластера PG 19 (клетка `ai_gateway`):** `ai_gateway_owner`, `ai_gateway_migrator`, `ai_gateway_maintenance`, `ai_gateway_runtime`, `ai_gateway_worker` (`BYPASSRLS` у `runtime`/`worker` запрещён; `*_migrator` не входит в `*_maintenance`).
- **Схемы PG 19:**
  - В tenant-БД `acc_<hex>`: `ai`, `ai_agt`, `ai_knk`, `ai_pxm` (`ENABLE + FORCE ROW LEVEL SECURITY`, 4 раздельные политики `InitPlan` через `RlsPolicyBuilder`, GUC строго `flexcrm.*`, любые SQL `VIEW` строго `WITH (security_invoker = true)`).
  - В управляющей БД `flexcrm_control`: `ai_metering` (`ControLLM`, вызывается клеткой `apps/ai` исключительно по подписанному Wire RPC `FlexCrm-*`).
- **HTTP-маршруты (`apps/ai/routes/api.php`):** `GET /.well-known/oauth-protected-resource`, `POST /mcp`, `GET /mcp` (`405`), `POST /v1/confirmations/{gateId}/approve`, `POST /v1/confirmations/{gateId}/reject`, `POST /v1/runs`.

---

## 3. Внутренний DAG задач Phase 10 и дисциплина интеграции

> **Дисциплина монорепозитория (`06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md` §2):** интеграция в целевую ветку выполняется строго последовательно (`parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA`) во избежание конфликтов `composer.lock`, `contracts/*/mcp-tools.json` и миграционного DAG. `executor != reviewer` обязателен для каждой карточки.

```mermaid
flowchart LR
    E95["E9.5 (Phase 09)\nExternalApp / Proxyma / iFina"] --> E101["E10.1\nMcpHub: Stateless + Discovery + 5D + iFina"]
    E101 --> E102["E10.2\nAgentRuntime: HITL + ControLLM CAS + AgentHub"]
    E102 --> E103["E10.3\nTaint Lattice + 152-ФЗ PII Gateway"]
    E102 --> E104["E10.4\nKnowledgeRag halfvec + OfficeAiBridge Reverb"]
    E103 --> E105["E10.5\n262 MCP Catalog Audit + E2E Security Gate"]
    E104 --> E105
    E105 --> E111["E11.1 (Phase 11)\nDocker / PgBouncer / Reverb"]
```

| Карточка | Область | Зависимости | Primary (`executor`) | Reviewer (`executor != reviewer`) |
|---|---|---|---|---|
| `E10.1` | `modules/ai/McpHub`, `apps/ai/routes/api.php` | `E9.5` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| `E10.2` | `modules/ai/AgentRuntime`, `ai_agt`, `AgentHub` | `E10.1` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (xhigh)` |
| `E10.3` | `modules/ai/AgentRuntime` (`Taint` + `PII`), `ai.ai_pii_*` | `E10.2` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` |
| `E10.4` | `modules/ai/{KnowledgeRag,OfficeAiBridge}`, `ai_knk`, `CF-21` | `E10.2` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| `E10.5` | `apps/ai`, `contracts/*`, 262 MCP Audit, E2E Security | `E10.3, E10.4` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (xhigh)` |

---

## 4. Критерий завершения Phase 10 (Exit Criteria)

1. `POST /mcp` и `GET /.well-known/oauth-protected-resource` работают stateless на `KnowKit\McpBridge\Server\StatelessMcpServer`, поддерживают `2026-03-26` + `2025-11-25` + `2026-07-28`, возвращают `405` на `GET /mcp`, обеспечивают `Tx0`-аутентификацию, 8 Pinned Meta-Tools, 5D-сужение доступа и снятый бан `aifina_*`.
2. `POST /v1/runs` укладывается в `< 15 мс`, `AgentRuntime` вызывает `WireOperationMcpExecutor` in-process, 2-фазный `ConfirmationGate` проверяет `at1:` JCS + `TTL <= 300s` + личный `AppSeat` аппрувера + SoD, а `AgentHubMeteredModelTransport` гарантирует 7-шаговый `ControLLM` CAS с `fsync`-квитанцией и восстановлением после `SIGKILL`.
3. `Taint Lattice` блокирует `mutate_auto` для 6 опасных категорий при загрязнении контекста; `PiiVaultGateway` маскирует ПДн `< 4 мс` с открытым ИНН-10 юрлиц и `0` байт ПДн в сокете `AgentHub`; `StreamingPiiDemasker` склеивает разорванные токены.
4. `KnowledgeRag` использует `halfvec(1024)` HNSW (`CREATE INDEX CONCURRENTLY`) и Zero-Lag Batch Wire ACL (`0 мс` лага отзыва); миграция `ai.ai_catalog_mounts` консолидирована (`CF-21`); 2 ошибочных файла `knowkit` из `apps/feed` удалены; `OfficeAiBridge` работает через `vaulter-ai` и Redis Streams → Laravel Reverb (`0` PG `LISTEN/NOTIFY`).
5. Все **262** MCP-тула (128 Read / 60 Mutate Auto / 74 Mutate HITL) скомпилированы `ManifestCompiler`, подписаны Ed25519 + JCS, прошли `mcp-tool-descriptor.v2.schema.json`, `tools/bin/gate` (12 шагов, 0 skipped) зелёный.
