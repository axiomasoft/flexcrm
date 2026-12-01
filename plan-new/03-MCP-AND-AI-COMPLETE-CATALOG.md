# 03. Федеративный контур AI, Stateless MCP и полный каталог исполнимых MCP-инструментов (`plan-new/03-MCP-AND-AI-COMPLETE-CATALOG.md`)

> **Статус:** Нормативная спецификация, подчинённая замороженной конституции [`plan-new/DECISIONS.md`](DECISIONS.md) (`ADR-N03`, `ADR-N09`, `ADR-N24`, `ADR-N29..ADR-N33`, `CF-07..CF-10`, `CF-13`, `CF-19`, `CF-21`, `CF-22`).
> **Целевой стек:** PHP 8.6.0 (PHP-FPM, `#[\NoDiscard]`, `\Time\Duration`, `\SortDirection`, `clamp()`, defaults на `readonly`-свойствах) · Laravel 13.44+ · PostgreSQL 19 (`uuidv7()`, `ON CONFLICT DO SELECT`, `halfvec(1024)` pgvector 0.8+, `InitPlan` 4-command RLS, `flexcrm.*` GUC) · PgBouncer 1.26.1 (`transaction` mode) · Redis 7 Cluster (`{hash_tag}`) · **Laravel Reverb** (`:8081`, курсорный recovery, Redis Streams wakeup, 0 PG `LISTEN/NOTIFY`) · `brick/math` (0 `float`) · Rust Sidecar `AgentHub` (Axum 0.8 + `bwrap --unshare-net`).
> **Клетка-владелец:** `apps/ai` (`flexcrm/app-ai`, PSR-4 `App\`), модули `modules/ai/{McpHub,AgentRuntime,KnowledgeRag,OfficeAiBridge,ExternalEgress}` (`FlexCrm\Modules\<Module>\`), схемы PG 19 `ai`, `ai_agt`, `ai_knk`, `ai_pxm`, роли PG `ai_gateway_{owner,migrator,maintenance,runtime,worker}`.

---

## 1. Архитектура `McpHub` в `apps/ai` на `knowkit/mcp-bridge`

### 1.1. Транспортный периметр, Dual-Handshake (`2026-03-26` + `2025-11-25` / `2026-07-28`) и маршруты

`McpHub` (`modules/ai/McpHub`, пакет `flexcrm/mod-mcp-hub`, PSR-4 `FlexCrm\Modules\McpHub\`) реализует полностью **stateless** JSON-RPC сервер поверх `KnowKit\McpBridge\Server\StatelessMcpServer` без хранения серверных сессий в памяти PHP-FPM и без блокирующих SSE-соединений.

**HTTP-маршруты `apps/ai/routes/api.php`:**
- `GET /.well-known/oauth-protected-resource` → `OAuthProtectedResourceMetadataController` (обязательный мета-документ RFC 9728 с указанием `resource: "https://ai.flexcrm.ru/mcp"`, `authorization_servers`, `scopes_supported`, `bearer_methods_supported: ["header"]`).
- `POST /mcp` → `McpStreamableHttpController::handlePost` (единая stateless точка входа JSON-RPC 2.0 / MCP).
- `GET /mcp` → `McpStreamableHttpController::rejectGetWith405` (`405 Method Not Allowed`, жёсткий запрет долгоживущих SSE-стримов в пуле PHP-FPM; стриминг AI-ответов идёт асинхронно через Redis Streams → Laravel Reverb).
- `POST /v1/confirmations/{gateId}/approve` и `POST /v1/confirmations/{gateId}/reject` → `ConfirmationApprovalController` (единый REST-контур Фазы 2 серверного HITL `ConfirmationGate`).

**Матрица Dual-Handshake и ревизий протокола MCP:**

| Аспект протокола | Внешний клиент `2025-11-25` | Внутренний канон `2026-03-26` (`knowkit/mcp-bridge`) | Stateless-клиент `2026-07-28` (SEP-2567 / 2575 / 2322) | Поведение `McpStreamableHttpController` |
|---|---|---|---|---|
| **Рукопожатие** | `initialize` | `initialize` или `server/discover` | `server/discover` (без `initialize`) | Dual-handshake: принимает оба метода поверх одного stateless-ядра |
| **Сессия (`Mcp-Session-Id`)** | Опциональный заголовок | Не создаёт state | Запрещён (нет `Mcp-Session-Id`) | Серверный state в PHP-FPM/Redis **не создаётся**; входящий заголовок не используется для authz |
| **Версионирование** | `protocolVersion` в `initialize` | Заголовки `Mcp-Method` / `Mcp-Name` + `_meta` | `_meta.protocolVersion` в каждом вызове | Нормализация версии в `McpEnvelopeContext` до маршрутизации |
| **Вызов тулов и кэш** | `tools/list`, `tools/call` | `tools/list` + `ToolAnnotations` + `InputRequiredResult` | `resultType: "complete"`, `ttlMs`, `cacheScope` | Единый ответ с `structuredContent`, `ttlMs`, `cacheScope`, `InputRequiredResult` при HITL |
| **Имена тулов** | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | **0 точек** в `name`; логическое имя хранится в `x-flexcrm-logical-tool` (`sales.move_deal_stage`) |

---

### 1.2. Защита транспорта и тройной контур аутентификации (`FlexMcpScopeAuthenticator`)

Все проверки выполняются **строго в фазе `Tx0`** до парсинга `params.arguments` и до открытия любой транзакции PostgreSQL:

```mermaid
flowchart LR
    REQ["POST /mcp"] --> ORIG["1. DNS Rebinding Guard\nOrigin allowlist (Uri\\Rfc3986\\Uri)\n-> 403 Forbidden"]
    ORIG --> QSTR["2. OAuth 2.1 Sec.5\nЗапрет access_token в query string\n-> 401 invalid_request"]
    QSTR --> CRED{"3. Тройной контур креденшалов"}
    CRED -->|"FlexCrm-Assertion\n(N-1: X-Flex-Assertion)"| ED["Ed25519 verify_detached\nключ apps/central\naud === canonicalMcpResourceUri\nexp check"]
    CRED -->|"Bearer fpat_v1_*"| PAT["Tenant PAT\nWire: identity.verify_pat\napps/central"]
    CRED -->|"Bearer OAuth 2.1 JWT"| OA["RFC 8707 aud/resource ===\ncanonicalMcpResourceUri\n(Zero Token Passthrough)"]
    ED & PAT & OA -->|"Нехватка scope / нет токена"| STEP["401/403 + WWW-Authenticate:\nBearer error='insufficient_scope',\nresource_metadata='.../.well-known/oauth-protected-resource'"]
    ED & PAT & OA -->|"OK"| EPOCH["Чтение policy_epoch из Redis\nРасчёт host_scope_hash (BLAKE2b-256)\n-> FlexMcpScopeContext"]
```

1. **Защита от DNS Rebinding:** заголовок `Origin` разбирается строго через PHP 8.6 `Uri\Rfc3986\Uri` и сверяется с белым списком доверенных origin; несовпадение → `403 Forbidden` (`mcp.origin_forbidden`).
2. **OAuth 2.1 Section 5:** наличие `access_token` в query-параметрах URI немедленно отклоняется с `401 Unauthorized`.
3. **Тройной контур аутентификации:**
   - **Internal Ed25519 Assertion (`FlexCrm-Assertion`, N−1 алиас `X-Flex-Assertion`):** формат `<payloadB64>.<sigB64>`, проверяемый `sodium_crypto_sign_verify_detached()` публичным ключом `apps/central`, с обязательной проверкой `exp` и строгим равенством `aud === 'https://ai.flexcrm.ru/mcp'`.
   - **Tenant Personal Access Token (`Authorization: Bearer fpat_v1_*`):** верифицируется через подписанный Wire-запрос к `apps/central` (`POST /internal/v1/identity/tokens/verify-pat`) с проверкой `rev_epoch`.
   - **Внешний OAuth 2.1 Bearer (RFC 8707 / RFC 9728):** обязательная проверка `resource` / `aud === 'https://ai.flexcrm.ru/mcp'` (полный запрет Token Passthrough); при нехватке скоупа возвращается `401` / `403` с заголовком `WWW-Authenticate: Bearer error="insufficient_scope", scope="<needed>", resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"` (**Step-Up Authorization Flow**).

---

### 1.3. Каноническая схема `mcp-tool-descriptor.v2.schema.json` (W9/S11, Boundary-Free, 0 `float`)

Все исполнимые инструменты генерируются **на 100% автоматически** AOT-компилятором `ManifestCompiler` (`packages/runtime`, команда `tools/bin/manifest-compile`) из атрибутов `#[Operation]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]`, `#[RequiresAppSeat]` прямо на классах `*Action` / `*Query` (ручные `*McpTool` классы и ручное редактирование `mcp-tools.json` запрещены по `DECISIONS.md` §1 / `ADR-N03`).

Скомпилированный артефакт `contracts/<cell>/mcp-tools.json` (подписанный JCS-хешем `jcs-sha256-v1:<64hex>` и подписью Ed25519) обязан валидироваться по схеме `contracts/_shared/mcp-tool-descriptor.v2.schema.json`:

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://contracts.flexcrm.internal/_shared/v2/mcp-tool-descriptor.v2.schema.json",
  "title": "McpToolDescriptorV2",
  "description": "Автогенерированный AOT-дескриптор MCP-тула (профиль 2026-03-26 + 2025-11-25/2026-07-28). Рекурсивный W9/S11 Boundary-Free фильтр и 0 float на любой глубине.",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "schema_version",
    "name",
    "x-flexcrm-logical-tool",
    "operation_id",
    "handler_fqcn",
    "module",
    "owner_cell",
    "description",
    "pinned",
    "deferred",
    "cache_scope",
    "risk_mode",
    "annotations",
    "confirmation_policy",
    "required_tariff_slot",
    "required_tariff_feature",
    "required_app_seat",
    "required_permissions",
    "taint_category",
    "input_schema",
    "output_schema",
    "contract_hash"
  ],
  "properties": {
    "schema_version": { "const": 2 },
    "name": {
      "type": "string",
      "minLength": 3,
      "maxLength": 64,
      "pattern": "^(?!mcp__)[a-z][a-z0-9_]{2,63}$",
      "description": "Единое протокольное имя без точек и без префикса mcp__ (<domain>_<verb>_<noun>)."
    },
    "x-flexcrm-logical-tool": {
      "type": "string",
      "maxLength": 80,
      "pattern": "^[a-z][a-z0-9_]{1,23}\\.[a-z][a-z0-9_]{2,55}$"
    },
    "operation_id": {
      "type": "string",
      "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$"
    },
    "handler_fqcn": {
      "type": "string",
      "pattern": "^FlexCrm\\\\(?:Modules|Verticals)\\\\[A-Z][A-Za-z0-9]+\\\\Application\\\\(?:Actions|Queries)\\\\[A-Z][A-Za-z0-9]+(?:Action|Query)$"
    },
    "module": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,31}$" },
    "owner_cell": {
      "type": "string",
      "enum": ["central", "crm", "files", "messenger", "feed", "ai", "federated"]
    },
    "description": { "type": "string", "minLength": 10, "maxLength": 1000 },
    "pinned": { "type": "boolean" },
    "deferred": { "type": "boolean" },
    "cache_scope": {
      "type": "string",
      "enum": ["none", "principal", "role", "company", "tenant", "public"]
    },
    "risk_mode": {
      "type": "string",
      "enum": ["read", "mutate_auto", "mutate_hitl"]
    },
    "annotations": {
      "type": "object",
      "additionalProperties": false,
      "required": ["readOnlyHint", "destructiveHint", "idempotentHint", "openWorldHint"],
      "properties": {
        "readOnlyHint": { "type": "boolean" },
        "destructiveHint": { "type": "boolean" },
        "idempotentHint": { "type": "boolean" },
        "openWorldHint": { "type": "boolean" }
      }
    },
    "confirmation_policy": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mode", "ttl_seconds", "four_eyes_required"],
      "properties": {
        "mode": { "type": "string", "enum": ["none", "required", "always_two_phase"] },
        "ttl_seconds": { "type": ["integer", "null"], "minimum": 30, "maximum": 300 },
        "four_eyes_required": { "type": "boolean" }
      }
    },
    "required_tariff_slot": {
      "type": "string",
      "pattern": "^(?:plan|app|addon|pack):[a-z][a-z0-9_]+$",
      "maxLength": 64
    },
    "required_tariff_feature": {
      "type": ["string", "null"],
      "pattern": "^[a-z][a-z0-9_]+\\.[a-z][a-z0-9_]+\\.(?:enabled|limit|days)$"
    },
    "required_app_seat": {
      "type": ["string", "null"],
      "pattern": "^app:[a-z][a-z0-9_]+$"
    },
    "required_permissions": {
      "type": "array",
      "uniqueItems": true,
      "items": {
        "type": "string",
        "pattern": "^[a-z][a-z0-9_]+\\.[a-z][a-z0-9_]+\\.[a-z][a-z0-9_]+$"
      }
    },
    "taint_category": {
      "type": "string",
      "enum": [
        "safe_internal",
        "external_egress",
        "send_external_message",
        "bulk_export",
        "permission_grant",
        "share_public",
        "url_preview_fetch"
      ]
    },
    "ui_resource_uri": {
      "type": ["string", "null"],
      "pattern": "^ui://[a-z0-9_.-]+/[a-z0-9_./-]+$"
    },
    "schema_sha256": {
      "type": ["string", "null"],
      "pattern": "^[a-f0-9]{64}$",
      "description": "Обязателен для federated external_app (iFina) против Tool Poisoning / Rug-Pull."
    },
    "input_schema": { "$ref": "#/$defs/BoundaryFreeObjectSchema" },
    "output_schema": { "$ref": "#/$defs/NoFloatSchemaNode" },
    "contract_hash": {
      "type": "string",
      "pattern": "^jcs-sha256-v1:[0-9a-f]{64}$"
    }
  },
  "$defs": {
    "ForbiddenBoundaryPropertyNames": {
      "not": {
        "pattern": "(?i)^(?:(?:tenant|account|company|actor|active_?role)_?id|scope|grants|host_?scope_?hash)$"
      }
    },
    "BoundaryFreeObjectSchema": {
      "type": "object",
      "required": ["type", "additionalProperties"],
      "properties": {
        "type": { "const": "object" },
        "additionalProperties": { "const": false },
        "properties": {
          "type": "object",
          "propertyNames": { "$ref": "#/$defs/ForbiddenBoundaryPropertyNames" },
          "additionalProperties": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" }
        }
      }
    },
    "RecursiveBoundaryFreeNode": {
      "type": "object",
      "properties": {
        "type": { "not": { "const": "number" } },
        "properties": {
          "type": "object",
          "propertyNames": { "$ref": "#/$defs/ForbiddenBoundaryPropertyNames" },
          "additionalProperties": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" }
        },
        "items": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" },
        "oneOf": { "type": "array", "items": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" } },
        "anyOf": { "type": "array", "items": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" } },
        "allOf": { "type": "array", "items": { "$ref": "#/$defs/RecursiveBoundaryFreeNode" } }
      }
    },
    "NoFloatSchemaNode": {
      "type": "object",
      "properties": {
        "type": { "not": { "const": "number" } },
        "properties": {
          "type": "object",
          "additionalProperties": { "$ref": "#/$defs/NoFloatSchemaNode" }
        },
        "items": { "$ref": "#/$defs/NoFloatSchemaNode" }
      }
    }
  }
}
```

**Двойной рубеж W9 / S11 (Build-time + Runtime):**
1. **Build-time (`ManifestCompiler` + `RecursiveBoundarySchemaValidator`):** рекурсивный обход всего дерева JSON Schema 2020-12 (`properties`, `items`, `oneOf`, `anyOf`, `allOf`, `$defs`) блокирует сборку при обнаружении любого из запрещённых граничных ключей (`tenant_id`, `account_id`, `company_id`, `actor_id`, `active_role_id`, `scope`, `grants`, `host_scope_hash`, в т.ч. camelCase) или типа `"number"` (допустимы только `"integer"` для минорных единиц `*_minor` и `"string"` с `x-flex-type: "decimal"` для `brick/math`).
2. **Runtime (`DynamicToolsetCatalog::assertBoundaryFreeRecursive()` + `StrictJsonLexicalGuard`):**
   - `StrictJsonLexicalGuard` до `json_decode()` отвергает дублирующиеся ключи JSON по S02 (`400 mcp.duplicate_json_key`).
   - `assertBoundaryFreeRecursive($rawArgs, '$')` рекурсивно отвергает граничные поля и `is_float($value)` на любой глубине вложенности аргументов `tools/call` до передачи в целевую клетку.

---

## 2. Прогрессивное обнаружение инструментов и 5-мерное сужение доступа

### 2.1. 8 Pinned Meta-Tools и адаптивное обнаружение (−78% контекста без сброса Prompt Cache)

При 200+ исполнимых инструментах во всех 6 клетках, вертикалях и `iFina` передача всех JSON-схем на каждом ходу расходует >59K токенов и разрушает префиксный кэш провайдеров при изменении набора тулов. `McpHub` реализует **Provider-Adaptive Two-Tier Progressive Discovery** (`knowkit/context-compilers`, **~29 900 billed tokens за 8 ходов = −78% к монолиту**):

| № | Pinned MCP Tool Name | Логическое имя | Назначение и контракт |
|---:|---|---|---|
| 1 | `mcp_discover_tools` | `mcp.discover_tools` | Поиск релевантных тулов в уже суженном каталоге $D_1 \cap D_2 \cap D_3 \cap D_4$ по запросу/домену; возвращает ссылки/схемы только доступных актору операций |
| 2 | `mcp_describe_tool` | `mcp.describe_tool` | Возврат полной JSON Schema 2020-12 (`input_schema`, `output_schema`), HITL-политики и лимитов для конкретного тула по имени |
| 3 | `mcp_invoke_tool` | `mcp.invoke_tool` | Универсальный вызов любого обнаруженного тула `(tool_name, arguments)` с прогоном через `DynamicToolsetCatalog`, Taint Gate, PII Gateway и `ConfirmationGate` |
| 4 | `mcp_list_domains` | `mcp.list_domains` | Компактная сводка доступных доменов/модулей и счётчиков операций (Read / Mutate Auto / Mutate HITL) с учётом текущих лицензий и роли |
| 5 | `mcp_confirmation_status` | `mcp.confirmation_status` | Проверка статуса, TTL и результата 2-фазного `ConfirmationGate` по `gate_id` без мутации состояния |
| 6 | `knowledge_search` | `knowledge.search` | Семантический + полнотекстовый поиск чанков `KnowKit` (`halfvec(1024)`) и отраслевых `catalog_mounts` с Zero-Lag Batch Wire ACL |
| 7 | `knowledge_disclose_evidence` | `knowledge.disclose_evidence` | Повторная живая перепроверка ACL и раскрытие авторизованных фрагментов первоисточника (при отзыве прав — silent exclusion `EVIDENCE_NOT_FOUND`) |
| 8 | `office_protocol` | `office.protocol` | Единая точка `vaulter-ai` (Office Protocol v1: `office.search`, `office.read`, `office.describe`, `office.prepare`, `office.commit`) под `v_ai_run_delegations` |

**Два транспортных профиля выдачи каталога:**
- **Внешний `POST /mcp` (`tools/list`):** по умолчанию возвращает ровно **8 Pinned Meta-Tools** + мета-индекс доменов `domainSummary`; при заголовке `FlexCrm-Mcp-Catalog-Mode: full` (N−1 алиас `X-Mcp-Catalog-Mode: full`) — детерминированную пагинацию `cursor` (`pageSize = 50`, сортировка `ksort`) для клиентов с нативной отложенной загрузкой.
- **Внутренний цикл `AgentRuntime → AgentHub`:**
  - **Anthropic (Claude):** передаётся полный лексикографически отсортированный (`ksort`) массив $D_1 \cap D_2 \cap D_3 \cap D_4$, где 8 Pinned Meta-Tools имеют `defer_loading: false` и точку `cache_control: {"type": "ephemeral"}` на 8-м туле (`office_protocol`), а остальные — `defer_loading: true`; вызов `mcp_discover_tools` возвращает нативные блоки `{"type": "tool_reference", "tool_name": "..."}`.
  - **OpenAI / Google Gemini / Grok:** массив `tools[]` **замораживается ровно на 8 Pinned Meta-Tools на всю жизнь `AgentRun`** (чтобы не сбрасывать prefix cache OpenAI и implicit cache Gemini); компактный однострочный индекс доступных доменов (~1 575 токенов) размещается в кэшируемом `developer`-блоке, а полные схемы найденных тулов подгружаются в хвост `messages` и вызываются через `mcp_invoke_tool`.

---

### 2.2. Формула 5-мерного сужения доступа (`D1 ∩ D2 ∩ D3 ∩ D4 ∩ D5`) и мгновенный отзыв (`policy_epoch`)

Видимость и право исполнения любого MCP-инструмента для субъекта $t$ в компании $c$ строго детерминированы пересечением пяти независимых контуров (**без правил `OR` и без обхода для `company_owner`**):

$$\text{Allowed}(t) = D_1(\text{AccountTariff}) \cap D_2(\text{UserAppSeats}_{\text{actor}}) \cap D_3(\text{SingleActiveRole}_{\text{company, role}}) \cap D_4(\text{AgentAllowlist}) \cap D_5(\text{ResourceACL})$$

1. **$D_1$ (`AccountTariff`):** наличие активного слота (`plan:base`, `app:<slug>`, `addon:<slug>`) и фичи (`*.enabled`) в подписанном Ed25519 снапшоте `EntitlementSnapshot v2` (`< 16 KiB` из Redis `{ent:<accountId>}`, расчёт `< 0.3 мс`); в состоянии `suspended_readonly` / `blocked_over_quota` все мутирующие тулы (`mutate_auto`, `mutate_hitl`) аппаратно исключаются.
2. **$D_2$ (`UserAppSeats`):** наличие персонального активного места сотрудника (`access.acc_app_seat_assignments` + `app_seat_epoch`) для всех инструментов с непустым `required_app_seat` (например, `app:construction`, `app:hospitality`, `app:accounting`). **`company_owner` без личного `AppSeat` получает `403 access.app_seat_required`** (но управление пулом мест `tariffs_*` доступно при наличии права `org.seats.manage`).
3. **$D_3$ (`SingleActiveRole`):** наличие `required_permissions` в **строго одной** активной роли (`|active_roles| = 1`) в `active_company_id` через `AzGuard`. Любые wildcard-права (`*`, `ai.*`, `.*`) в `FlexMcpScopeContext` немедленно выбрасывают `DomainProblem` (`500` / `403`).
4. **$D_4$ (`AgentAllowlist`):** белый список инструментов конкретного AI-агента, делегирования или OAuth/PAT токена (`null` = разрешено всё из $D_1 \cap D_2 \cap D_3$).
5. **$D_5$ (`ResourceACL` + 4-контурный FLS):** проверяется транзакционно внутри клетки-владельца (`OperationPipeline` `Tx1`) через `AzGuard`, `access.verify_epoch_fence_v1()`, `ltree`-иерархию оргструктуры, `acc_entity_shares`, Vaulter ACL и PG 19 `ENABLE + FORCE RLS` + `FlsPolicyEnforcer` (вырезание `Hidden` и маскирование `Masked` в `structuredContent`).

**Мгновенный отзыв прав без сброса кэша (`policy_epoch` + `host_scope_hash`):**
- В Redis Cluster под hash-tag `{authz:<account_id>}` хранятся 4 монотонные эпохи (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`), сводимые в отпечаток контекста:
  `host_scope_hash = BLAKE2b_256(account_id | company_id | actor_id | active_role_id | sorted_csv(user_app_seats) | tariff_snapshot_id | policy_epoch | role_epoch | app_seat_epoch)`
- При отзыве `AppSeat`, смене `active_role_id` или правке роли в `crm` / `central` соответствующая эпоха инкрементируется синхронно. `DynamicToolsetCatalog` немедленно блокирует вызов тулов по изменившимся измерениям (даже если их схемы уже попали в контекст LLM), открытые `ConfirmationGate` со старым `host_scope_hash` аннулируются, внешним MCP-клиентам шлётся `notifications/tools/list_changed`, а во внутренний диалог `AgentRuntime` в хвост `messages` добавляется маркер `<scope_delta>` без модификации системного префикса.

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Domain\Context;

final readonly class FlexMcpScopeContext
{
    /**
     * @param list<string> $accountTariffSlots     D1: активные слоты (plan:base, app:construction, ...)
     * @param list<string> $accountTariffFeatures  D1: активные фичи (sales.pipelines.enabled, ai.mcp.enabled, ...)
     * @param list<string> $userAppSeats           D2: персональные места (app:construction, app:accounting, ...)
     * @param list<string> $activeRoleCapabilities D3: права СТРОГО ОДНОЙ роли activeRoleId в companyId
     * @param list<string>|null $agentAllowlist    D4: белый список тулов агента/токена (null = D1∩D2∩D3)
     */
    public function __construct(
        public string $accountId,
        public string $tenantDbName,
        public string $companyId,
        public string $actorId,
        public string $activeRoleId,
        public array $accountTariffSlots,
        public array $accountTariffFeatures,
        public array $userAppSeats,
        public array $activeRoleCapabilities,
        public ?array $agentAllowlist,
        public int $revocationEpoch,
        public int $policyEpoch,
        public int $roleEpoch,
        public int $appSeatEpoch,
        public string $tariffSnapshotId,
        public string $hostScopeHash,
        public string $authTransport, // 'ed25519_assertion' | 'oauth21_bearer' | 'tenant_pat'
        public ?string $agentRunId = null,
        public string $runTaintLevel = 'TRUSTED_ACTOR',
    ) {
        foreach ($this->activeRoleCapabilities as $cap) {
            if ($cap === '*' || str_starts_with($cap, 'ai.*') || str_ends_with($cap, '.*')) {
                throw new \DomainException("S11 Violation: wildcard capability [{$cap}] is strictly forbidden.");
            }
        }
    }

    public function hasTariffSlot(string $slot): bool { return in_array($slot, $this->accountTariffSlots, true); }
    public function hasTariffFeature(?string $feature): bool { return $feature === null || in_array($feature, $this->accountTariffFeatures, true); }
    public function hasAppSeat(?string $seat): bool { return $seat === null || in_array($seat, $this->userAppSeats, true); }
    public function hasCapability(string $cap): bool { return in_array($cap, $this->activeRoleCapabilities, true); }
    public function isAllowedByAgent(string $toolName): bool { return $this->agentAllowlist === null || in_array($toolName, $this->agentAllowlist, true); }
}
```

---

## 3. `AgenTools` Runtime, 2-фазный серверный HITL `ConfirmationGate`, `ControLLM` CAS и Rust `AgentHub`

### 3.1. Асинхронный цикл `AgentRuntime` и in-process вызов инструментов

- **Защита пула PHP-FPM (`POST /v1/runs` < 15 мс):** HTTP-эндпоинт валидирует 5D-контекст `FlexMcpScopeContext`, регистрирует ход в `ai_agt` и ставит задачу в очередь Redis `ai-agent-turns`, возвращая `run_id` и подписанный токен канала Laravel Reverb `{accountId}`.
- **Потолок рекурсии и Kill-Switch:** `max_steps_per_run = 12`; перед каждым шагом и перед каждым вызовом модели проверяется per-tenant/per-run kill-switch в Redis.
- **In-Process Tool Dispatch (`ADR-N33`):** воркер `AgentRuntime` вызывает `WireOperationMcpExecutor` **напрямую в памяти процесса `apps/ai`** без HTTP-петли на `POST /mcp`, применяя те же `DynamicToolsetCatalog`, `BoundaryGuard`, `TaintGate`, `PiiGateway`, `ConfirmationGate` и подписанный Wire RPC в целевую клетку (`FlexCrm-*` заголовки, бюджет `WireDeadlineBudget >= 201ms`).
- **Изоляция `agentools/platform-chatom`:** AST-блоки (`agentools.ai-citation`, `artifact-ref`, `action-ref`) сохраняются локально в 8 таблицах `ai_agt` и отправляются в `apps/messenger` строго через Wire `POST /internal/v1/messenger/messages/append-structured-blocks` (`0` прямых SQL в `messenger.*`).

### 3.2. Единый 2-фазный серверный HITL `ConfirmationGate` (`at1:` JCS + личный `AppSeat` аппрувера)

По `DECISIONS.md` (`CF-19`, `ADR-N31`) существует **единый серверный 2-фазный контур подтверждения** в `AgenTools`, обслуживающий как протокол MCP (`elicitation/create` / `InputRequiredResult`), так и интерфейс CRM (`POST /v1/confirmations/{gateId}/{approve,reject}`):

```mermaid
sequenceDiagram
    autonumber
    participant AI as AgentRuntime / Внешний MCP
    participant EXEC as WireOperationMcpExecutor
    participant GATE as ConfirmationGate (ai_agt)
    participant CELL as Целевая клетка (Wire)
    participant UI as CRM UI / MCP Elicitation (Человек)

    AI->>EXEC: tools/call (Mutate HITL, rawArgs)
    EXEC->>EXEC: D1..D4 + Recursive Boundary-Free & No-Float + Taint Gate
    EXEC->>CELL: Wire Dry-Run (preview + expected_entity_version)
    CELL-->>EXEC: diff_preview + current_version
    EXEC->>GATE: Create Gate (TTL <= 300s, at1: SHA-256 JCS hash,\nhost_scope_hash, taint_escalated)
    GATE-->>AI: InputRequiredResult / awaiting_human_approval (gate_id, payload_jcs_hash)

    UI->>GATE: POST /v1/confirmations/{gateId}/approve\n(submitted_payload_jcs_hash, explicit_taint_ack)
    GATE->>GATE: StrictHitlGateAuthorizer:\n1) TTL <= 300s & status=pending\n2) Live D1 Tariff + Live AppSeat лично у Аппрувера\n3) Live ActiveRole capability (no wildcard)\n4) SoD (approver != requester если four_eyes)\n5) hash_equals(payload_jcs_hash)\n6) Захват at1: идемпотентности на 24ч (86400s)
    GATE->>CELL: Wire Commit + FlexCrm-Idempotency-Key: at1:...\n+ FlexCrm-Expected-Entity-Version
    alt Конкурентная правка сущности
        CELL-->>GATE: 409 crm.occ_version_drift
        GATE->>GATE: Освобождение at1: ключа
        GATE-->>UI: 409 Conflict (требуется пересоздание гейта)
    else Успешный коммит
        CELL-->>GATE: 200 OK (committed result)
        GATE->>GATE: Запись в append-only ActionJournal (ai_agt)
        GATE-->>UI: 200 Approved + Outcome
    end
```

**Обязательные инварианты `StrictHitlGateAuthorizer` (`ADR-N31` + `PHP 8.6 trim()` fix):**
- **Канонизация `at1:` строго по RFC 8785 JCS:** ключ идемпотентности и `payload_jcs_hash` вычисляются как SHA-256 от RFC 8785 канонического JSON `{account_id, company_id, tool, args, entity_id, expected_version}`. Из-за изменения поведения `trim()` в PHP 8.6 (вырезание `\f`) перед JCS запрещён неаргументированный `trim()`; используется только явная маска `trim($v, " \n\r\t\v")`.
- **Личный `AppSeat` аппрувера в момент клика:** даже если `ConfirmationGate` создан от имени ассистента/делегации, при нажатии **Approve** `StrictHitlGateAuthorizer` заново проверяет наличие у **личного `actorId` аппрувера** активного тарифа $D_1$, собственного `AppSeat` $D_2$, target capability в его текущей `activeRoleId` $D_3$ и актуальности всех 4 эпох.
- **Принцип 4 глаз (SoD):** для `confirmation_policy.mode === 'always_two_phase'` (финансовые проводки, выдача/отзыв прав и `AppSeat`, удаление, снятие `LegalHold`, внешние рассылки) аппрувер обязан отличаться от инициатора (`approverActorId !== requesterActorId`).
- **Taint-эскалация:** если `taintEscalated === true`, подтверждение без флага `explicitTaintWarningAcknowledged === true` отклоняется с `422 ai.taint_acknowledgement_required`.

### 3.3. 7-шаговый финансовый барьер `ControLlmWireMeteringAdapter` и Rust-сайдкар `AgentHub`

Модуль `AgentRuntime` (`AgentHubMeteredModelTransport`) реализует 7-шаговый биллинговый барьер с соблюдением инварианта `S04` (ни одного байта сетевого I/O внутри транзакции PG) и защитой от `SIGKILL`:

1. **Zero-TX Assertion:** `assert($db->connection('tenant')->transactionLevel() === 0)` (иначе `TransactionBoundaryViolationException`).
2. **Токенизация ПДн (автономная короткая TX):** `PiiVaultGateway::maskModelRequest()` в `acc_<hex>.ai.ai_pii_map` (`COMMIT` до любых внешних вызовов).
3. **Клэмпинг и Резерв (Wire `apps/central`):** `OutputClampingCalculator` зажимает `max_output_tokens`; подписанный Wire-вызов `POST /internal/v1/ai-metering/reservations/reserve` (`controllm.reserve_v2`) в 15-state ledger `flexcrm_control.ai_metering`.
4. **Анти-реплей (`authorize_dispatch`):** вызов `authorize_dispatch` в `apps/central` со строгим ассертом `$authResult->replayed === false` (`DispatchReplayDetectedException`).
5. **Локальный PG CAS (`ai.ai_llm_dispatch_guards`):** атомарный `INSERT ... ON CONFLICT DO NOTHING` + немедленный `COMMIT` **до** открытия локального сокета к `AgentHub`.
6. **Стриминг через `AgentHub` (Rust Axum 0.8 + `bwrap`):**
   - Транспорт по Unix-сокету / localhost к Rust-сайдкару `AgentHub`, который обеспечивает PAMWS-квоты провайдеров (Claude, Gemini, Codex, Grok) и изолированную песочницу `bwrap --unshare-net` (в т.ч. `SmetaValidator` по Методике Минстроя № 421/пр для вертикали `Construction`).
   - Исходящие текстовые дельты проходят потоковый демаскер `StreamingPiiDemasker` и публикуются в Redis Streams → **Laravel Reverb** (`:8081`).
   - При ошибке до старта генерации выполняются `markReleased` + Wire `release_v2`.
7. **S05 Fsync-квитанция и расчёт с леджером:** синхронный `ReceiptStore::persistWithFsync()` на диск **до** вызова Wire `capture_v2` / `record_overdraft_v2` и `markCaptured` (при `SIGKILL` между шагами 6 и 7 воркер `ReconcileMeteredDispatchAction` восстанавливает расчёт с `apps/central` по квитанции на диске).

---

## 4. Taint Lattice, 152-ФЗ PII Tokenization Gateway, `KnowKit` RAG и `OfficeAiBridge`

### 4.1. Монотонная решётка загрязнения (`Taint Lattice`) против Indirect Prompt Injection

Вместо 2.82x перерасхода токенов полного интерпретатора CaMeL используется монотонная решётка загрязнения с оверхедом **1.01x токенов**:

$$\text{TRUSTED\_SYSTEM} \sqsubset \text{TRUSTED\_ACTOR} \sqsubset \text{INTERNAL\_STRUCTURED} \sqsubset \text{UNTRUSTED\_INTERNAL\_TEXT} \sqsubset \text{UNTRUSTED\_EXTERNAL}$$

- **Spotlighting (`Phase::ContextData`):** любые данные из писем, описаний сделок/задач, OCR-чанков `KnowKit`, документов `Vaulter` и переписки `Messenger` заворачиваются в `Phase::ContextData` с криптографическим per-run HMAC-разделителем и монотонно поднимают `run_taint_level` минимум до `UNTRUSTED_INTERNAL_TEXT` (внешние письма/вебхуки/омниканал — до `UNTRUSTED_EXTERNAL`).
- **Confused-Deputy Taint Gate:** когда `run_taint_level ∉ {TRUSTED_SYSTEM, TRUSTED_ACTOR, INTERNAL_STRUCTURED}`, `WireOperationMcpExecutor` **аппаратно запрещает** автономное исполнение (`mutate_auto`) любых инструментов с `taint_category` из `['external_egress', 'send_external_message', 'bulk_export', 'permission_grant', 'share_public', 'url_preview_fetch']`, принудительно переводя их в `ConfirmationGate` (`taintEscalated = true`) с обязательным `explicitTaintWarningAcknowledged`.
- **Quarantined LLM & Markdown Guard:** потоковый разбор сырых внешних заявок/писем выполняется изолированной моделью с `tools = []` и строгой enum/integer JSON Schema; эксфильтрация через Markdown-картинки (`![...](https://...)`) блокируется AST-санитайзером `platform-chatom` и заголовком `CSP img-src 'self'`.

---

### 4.2. Двухпроходный 152-ФЗ шлюз токенизации ПДн (`ai.ai_pii_map`) и потоковый демаскер

Обратимая токенизация выполняется строго внутри клиентской БД `acc_<hex>` (`< 4 мс`, **0 байт открытых ПДн в сокете `AgentHub` и у внешних LLM**):

1. **Проход 1 (Словарно-морфологический):** известные ФИО и инициалы контактов `Sales` и сотрудников `Organization` текущей компании склоняются таблично по 6 русским падежам (`nom, gen, dat, acc, ins, pre`) и подменяются падежными токенами вида `[[PII:PERSON:p042:dat]]` — модель сохраняет точную падежную согласованность и различение субъектов.
2. **Проход 2 (Контрольные суммы ФНС/СФР и нормализация):**
   - **ИНН-10 юрлица** (`\d{10}`, чек-сумма `[2,4,10,3,5,9,4,6,8]`) — **НЕ маскируется** (открытый реквизит юрлица, не ПДн, критичен для работы `Sales`, `Construction`, `iFina`).
   - **ИНН-12 физлица/ИП** (`\d{12}`, 11-й и 12-й контрольные разряды) → `[[PII:INN_FL:<id>]]`.
   - **СНИЛС** (11 цифр `> 001-001-998`, проверка mod 100/101) → `[[PII:SNILS:<id>]]` (не ломает номера договоров и смет).
   - **Паспорт РФ** (серия/номер + ОКАТО/год/контекст + исключение ИНН-10) → `[[PII:PASSPORT_RF:<id>]]`.
   - **Телефоны** (`E.164`), **Email**, **Банковские карты (`CARD_PAN`)**, **Адреса (`ADDRESS`)** → соответствующие токены + `hmac_blind_index`.
3. **`StreamingPiiDemasker` (`MAX_TOKEN_BYTES = 48`):** конечный автомат с `tailBuffer` до 48 байт склеивает плейсхолдеры `[[PII:...]]`, разорванные произвольно по границам SSE/WebSocket-чанков (1/2/3/7 байт), без задержки обычных скобок вроде `[№12]`.

**PG 19 DDL `ai.ai_pii_map` и `ai.ai_pii_erasure_journal` (строго `flexcrm.*` GUC + 4-command `InitPlan` RLS по `DECISIONS.md` CF-07 / CF-08):**

```sql
CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;

CREATE TABLE IF NOT EXISTS ai.ai_pii_map (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    token_short_id varchar(20) NOT NULL,
    pii_category varchar(24) NOT NULL
        CHECK (pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS')),
    hmac_blind_index bytea NOT NULL CHECK (octet_length(hmac_blind_index) = 32),
    -- XChaCha20-Poly1305 (nonce 24B || ciphertext || tag 16B) над JSON {raw, canonical, inflections}
    -- AAD = PAE([account_id, company_id, pii_category, token_short_id])
    encrypted_payload bytea NOT NULL CHECK (octet_length(encrypted_payload) >= 42),
    dek_version smallint NOT NULL DEFAULT 1 CHECK (dek_version > 0),
    subject_entity_type varchar(48),
    subject_entity_id uuid,
    created_by_actor_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '90 days'),
    CONSTRAINT ai_pii_map_company_token_uk UNIQUE (company_id, pii_category, token_short_id),
    CONSTRAINT ai_pii_map_company_blind_uk UNIQUE (company_id, hmac_blind_index)
);

CREATE INDEX IF NOT EXISTS ai_pii_map_subject_idx
    ON ai.ai_pii_map (company_id, subject_entity_type, subject_entity_id)
    WHERE subject_entity_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS ai_pii_map_expires_at_idx ON ai.ai_pii_map (expires_at);

ALTER TABLE ai.ai_pii_map ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_pii_map FORCE ROW LEVEL SECURITY;

-- 4 раздельные политики (RlsPolicyBuilder + InitPlan на flexcrm.active_company_id)
CREATE POLICY ai_pii_map_company_sel_rls ON ai.ai_pii_map AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));
CREATE POLICY ai_pii_map_company_ins_rls ON ai.ai_pii_map AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));
CREATE POLICY ai_pii_map_company_upd_rls ON ai.ai_pii_map AS RESTRICTIVE FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));
CREATE POLICY ai_pii_map_company_del_rls ON ai.ai_pii_map AS RESTRICTIVE FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

-- Журнал уничтожения ПДн (Приказ РКН № 179, хранение 3 года, append-only)
CREATE TABLE IF NOT EXISTS ai.ai_pii_erasure_journal (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    subject_identifier_ref varchar(255) NOT NULL,
    destroyed_categories text[] NOT NULL,
    is_system_name varchar(128) NOT NULL DEFAULT 'ИСПДн FlexCRM (подсистема AI/RAG)',
    destruction_reason varchar(255) NOT NULL,
    destroyed_rows_count integer NOT NULL CHECK (destroyed_rows_count >= 0),
    destroyed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    retain_until timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '3 years'),
    commission_act_ref varchar(128)
);

ALTER TABLE ai.ai_pii_erasure_journal ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_pii_erasure_journal FORCE ROW LEVEL SECURITY;

CREATE POLICY ai_pii_erasure_sel_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));
CREATE POLICY ai_pii_erasure_ins_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON ai.ai_pii_map TO ai_gateway_runtime, ai_gateway_worker;
GRANT SELECT, INSERT ON ai.ai_pii_erasure_journal TO ai_gateway_runtime, ai_gateway_worker;
```

---

### 4.3. `KnowKit` RAG (`halfvec(1024)`, Zero-Lag Batch Wire ACL) и `OfficeAiBridge` (`vaulter-ai` + Laravel Reverb)

- **`KnowledgeRag` (`ai_knk`, `halfvec(1024)`):**
  - Векторная колонка: строго **`halfvec(1024)`** с оператором `halfvec_cosine_ops` (`m=16, ef_construction=128`), сжимающим HNSW-индекс в 3 раза (~2.70 GiB / 1M чанков против 8.09 GiB у `vector(1536)`). Индекс строится строго через `CREATE INDEX CONCURRENTLY` на прямом коннекте.
  - Поисковые параметры транзакции: `SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.ef_search = 100; SET LOCAL hnsw.max_scan_tuples = 20000; SET LOCAL hnsw.scan_mem_multiplier = 2;`.
  - Очереди инжеста с backpressure: `knk-fast-text` (`< 64 KB`, SLA `< 3 с`) и `knk-heavy-ocr` (Docling + Tesseract RU/EN, `<= 50 MB`, `<= 150` стр., max 2 одновременных OCR-задачи на тенанта).
  - Курируемые отраслевые каталоги (`catalog_mounts`: СНиП/ГОСТ/ГЭСН/421/пр, НК РФ, гостиничные регламенты) монтируются read-only только при наличии у пользователя соответствующего `AppSeat`.
  - **Zero-Lag Batch Wire ACL & Silent Exclusion:** SQL pre-filter отсекает по `company_id` + `coarse_partition_key`; по top-40 кандидатам выполняется онлайн батч-вызов Wire RPC к клетке-владельцу (`files.acl.evaluate_batch` / `entities.resolve_access_batch`) до `GroundedAnswerService` и повторно в `knowledge_disclose_evidence` (**0 мс лага отзыва прав**). Запрещённые чанки молча отбрасываются (`EVIDENCE_NOT_FOUND`).
  - **152-ФЗ удаление (`ai.knowkit.purge_subject`):** чистит `ai_knk`, `ai_agt` и `ai.ai_pii_map` по GIN-индексу `ai.ai_rag_source_bindings.subject_contact_ids` и пишет акт в `ai.ai_pii_erasure_journal` (два ошибочных файла в `apps/feed` удаляются). Консолидация миграции `ai.ai_catalog_mounts` (`CF-21`) устраняет дубль `CREATE TABLE`.

- **`OfficeAiBridge` (`vaulter-ai` + Laravel Reverb):**
  - Опирается на 2 Wire-контракта в `apps/files`: `POST /internal/v1/files/documents/get-read-snapshot` (ACL + FLS + 4-векторный `pv` + AEAD `read_token` TTL 900s + ссылка на `knk_document_id` для бинарных PDF/DOCX/XLSX) и `POST /internal/v1/files/documents/apply-proposal` (проверка `expected_base_revision`, `idempotency_key: "at1:..."`, Yjs `strict_profile = true`, запись **строго в `v_document_suggestions` tracked changes** без прямой мутации основного `Y.Doc` до акцепта человеком).
  - **4 runtime-барьера:** (1) `Entitlement & AppSeat` (`feature:office_ai` + `AppSeat` + kill-switch); (2) `Snapshot ACL & Taint` (`UNTRUSTED_INTERNAL_TEXT` + `Phase::ContextData`); (3) `Delegation TTL & Metering` (таблица `ai.v_ai_run_delegations` с `TTL <= 900s`, `host_scope_hash`, `policy_epoch_at_issue`, любые SQL VIEW с `WITH (security_invoker = true)` + `ControLLM` CAS); (4) `Proposal Commit & Strict Yjs`.
  - **Realtime-доставка (`CF-13`, `ADR-N29`):** **0 PG `LISTEN/NOTIFY`** (полная совместимость с PgBouncer transaction mode). Стриминг из `StreamingPiiDemasker` и события `OfficeAiBridge` публикуются через **Redis Streams wakeup → Laravel Reverb (`:8081`)** за интерфейсом `RealtimeBroker` с изоляцией `{accountId}` (`pusher:signin`), курсорным восстановлением `ProjectOfficeStream` и Redis Lua 3-phase circuit breaker.

---

## 5. ПОЛНЫЙ КАТАЛОГ ВСЕХ ИСПОЛНИМЫХ MCP-ИНСТРУМЕНТОВ

Все инструменты ниже подчиняются единым правилам:
- Имя тула строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (**`<= 64` символов, 0 точек, без префикса `mcp__`**).
- Каждый инструмент привязан к конкретному исполнимому PHP-классу (`*Action` / `*Query`) с атрибутами `#[Operation]` + `#[ExposeMcp]`, либо (для федеративного контура `iFina`) к типизированному федеративному шлюзу `McpHub` с проверкой `schema_sha256`.
- **Режимы:** `Read` (`readOnlyHint: true`, без HITL), `Mutate Auto` (обратимая мутация без HITL при чистом `run_taint_level`; при `taintEscalated` по категории переводится в HITL), `Mutate HITL` (обязательный 2-фазный серверный `ConfirmationGate` с `at1:` JCS и проверкой личного `AppSeat` аппрувера).

### Сводная статистика каталога (`262` внутрирепозиторных PHP-инструмента + посадочный шов под будущую `iFina`)

| Контур / Клетка | Модули | Read | Mutate Auto | Mutate HITL | Всего |
|---|---|---:|---:|---:|---:|
| **`apps/ai`** | `McpHub` (8 pinned), `AgentRuntime`, `KnowledgeRag`, `OfficeAiBridge` | 10 | 0 | 2 | **12** |
| **`apps/central`** | `Identity`, `Entitlements`, `Billing`, `AiMetering` *(в `Provisioning` — 0)* | 8 | 0 | 5 | **13** |
| **`apps/crm` (Platform Ring)** | `Organization`, `Access`, `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`, `Workflows`, `VerticalHost` | 36 | 14 | 22 | **72** |
| **`apps/crm` (Domain Ring)** | `Sales`, `Tasks`, `Calendar`, `Attendance`, `Commerce` | 31 | 28 | 19 | **78** |
| **`apps/files`** | `DocumentVault`, `Collab`, `Spreadsheets`, `DocumentTemplates` | 12 | 6 | 7 | **25** |
| **`apps/messenger`** | `Messenger`, `Notifications` | 9 | 7 | 3 | **19** |
| **`apps/feed`** | `Feed`, `Audit` | 8 | 1 | 7 | **16** |
| **Вертикаль `Construction`** | `modules/verticals/Construction` | 9 | 2 | 6 | **17** |
| **Вертикаль `Hospitality`** | `modules/verticals/Hospitality` | 5 | 2 | 3 | **10** |
| **ИТОГО В МОНОРЕПО (`Phase 00..11`)** | **Все 6 клеток + 2 нативные вертикали (`Construction`, `Hospitality`)** | **128** | **60** | **74** | **262** |
| *(Отложенный шов `iFina`)* | *`ExternalApp` (`aifina`, `first_party_sibling` — разрабатывается отдельно, см. §5.9)* | *(5)* | *(1)* | *(3)* | *(+9 post-iFina)* |

*(Примечание: в `Phase 00..11` `ManifestCompiler` компилирует и `E10.5` аттестует ровно **262** реальных внутрирепозиторных PHP-инструмента: $12 + 13 + 72 + 78 + 25 + 19 + 16 + 17 + 10 = 262$ (**128 Read + 60 Mutate Auto + 74 Mutate HITL**). Сама система `iFina` разрабатывается отдельно; в `Phase 09–10` под неё закладывается универсальный механизм `FederatedMcpNamespaceMount`, проверяемый на mock-провайдере, а 9 проектных дескрипторов `aifina_*` в §5.9 подключаются на будущем этапе интеграции с готовой `iFina`.)*

---

### 5.1. Клетка `apps/ai` (12 инструментов: 10 Read / 0 Mutate Auto / 2 Mutate HITL)

> *`ExternalEgress` (`Proxyma`) — чисто транспортный SSRF-шлюз исходящих вебхуков/ЭДО, напрямую в MCP для LLM не экспонируется (0 тулов).*

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `mcp_discover_tools` | `ai` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_describe_tool` | `ai` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_invoke_tool` | `ai` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_list_domains` | `ai` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\ListMcpDomainsQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `mcp_confirmation_status` | `ai` / `McpHub` | `FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery` | Read | `ai.mcp.discover` | `plan:base` (`ai.mcp.enabled`) |
| `knowledge_search` | `ai` / `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchKnowledgeChunksQuery` | Read | `knowledge.chunk.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_search_catalogs` | `ai` / `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchCuratedCatalogsQuery` | Read | `knowledge.catalog.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_disclose_evidence` | `ai` / `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Queries\DiscloseEvidenceQuery` | Read | `knowledge.chunk.view` | `plan:base` (`ai.rag.enabled`) |
| `knowledge_purge_subject` | `ai` / `KnowledgeRag` | `FlexCrm\Modules\KnowledgeRag\Application\Actions\PurgeSubjectKnowledgeAction` | Mutate HITL | `knowledge.erasure.execute` | `plan:base` (`compliance.erasure.enabled`) |
| `agents_get_run_status` | `ai` / `AgentRuntime` | `FlexCrm\Modules\AgentRuntime\Application\Queries\GetAgentRunStatusQuery` | Read | `agents.run.view` | `plan:base` (`ai.agents.enabled`) |
| `agents_cancel_run` | `ai` / `AgentRuntime` | `FlexCrm\Modules\AgentRuntime\Application\Actions\CancelAgentRunAction` | Mutate HITL | `agents.run.cancel` | `plan:base` (`ai.agents.enabled`) |
| `office_protocol` | `ai` / `OfficeAiBridge` | `FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolQuery` | Read | `office_ai.session.use` | `plan:base` (`office_ai.core.enabled`) |

---

### 5.2. Клетка `apps/central` (13 инструментов: 8 Read / 0 Mutate Auto / 5 Mutate HITL)

> *`Provisioning` отвечает за DDL/Golden Template `acc_<hex>` и в пользовательский MCP не экспонируется (0 тулов).*

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `identity_get_current_actor` | `central` / `Identity` | `FlexCrm\Modules\Identity\Application\Queries\GetCurrentActorQuery` | Read | `identity.profile.view` | `plan:base` (`ai.mcp.enabled`) |
| `identity_list_personal_tokens` | `central` / `Identity` | `FlexCrm\Modules\Identity\Application\Queries\ListPersonalTokensQuery` | Read | `identity.token.view` | `plan:base` (`ai.mcp.enabled`) |
| `tariffs_get_catalog` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Queries\GetTariffCatalogQuery` | Read | `entitlements.catalog.view` | `plan:base` (`ai.mcp.enabled`) |
| `tariffs_get_subscription_usage` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Queries\GetSubscriptionUsageQuery` | Read | `entitlements.subscription.view` | `plan:base` (`ai.mcp.enabled`) |
| `tariffs_calculate_quote` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Queries\CalculateTariffQuoteQuery` | Read | `entitlements.quote.calculate` | `plan:base` (`ai.mcp.enabled`) |
| `tariffs_list_app_seat_assignments` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Queries\ListAppSeatAssignmentsQuery` | Read | `org.seats.view` | `plan:base` (`ai.mcp.enabled`) |
| `tariffs_assign_app_seat` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Actions\AssignAppSeatAction` | Mutate HITL | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `tariffs_revoke_app_seat` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Actions\RevokeAppSeatAction` | Mutate HITL | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `tariffs_transfer_app_seat` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Actions\TransferAppSeatAction` | Mutate HITL | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `tariffs_resolve_over_quota_seats` | `central` / `Entitlements` | `FlexCrm\Modules\Entitlements\Application\Actions\ResolveOverQuotaSeatsAction` | Mutate HITL | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `billing_get_account_balance` | `central` / `Billing` | `FlexCrm\Modules\Billing\Application\Queries\GetAccountBalanceQuery` | Read | `billing.portal.view` | `plan:base` (`ai.mcp.enabled`) |
| `billing_list_invoices_and_documents` | `central` / `Billing` | `FlexCrm\Modules\Billing\Application\Queries\ListInvoicesAndDocumentsQuery` | Read | `billing.invoice.view` | `plan:base` (`ai.mcp.enabled`) |
| `billing_create_amendment_draft` | `central` / `Billing` | `FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction` | Mutate HITL | `billing.subscription.amend` | `plan:base` (`ai.mcp.write_enabled`) |

---

### 5.3. Клетка `apps/crm` — Платформенное кольцо (72 инструмента: 36 Read / 14 Mutate Auto / 22 Mutate HITL)

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `org_get_tree` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Queries\GetOrgTreeQuery` | Read | `org.tree.view` | `plan:base` (`ai.mcp.enabled`) |
| `org_list_departments` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Queries\ListDepartmentsQuery` | Read | `org.department.view` | `plan:base` (`ai.mcp.enabled`) |
| `org_get_employee_profile` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Queries\GetEmployeeProfileQuery` | Read | `org.member.view` | `plan:base` (`ai.mcp.enabled`) |
| `org_search_members` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Queries\SearchMembersQuery` | Read | `org.member.view` | `plan:base` (`ai.mcp.enabled`) |
| `org_create_department` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Actions\CreateDepartmentAction` | Mutate Auto | `org.department.create` | `plan:base` (`ai.mcp.write_enabled`) |
| `org_update_department` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Actions\UpdateDepartmentAction` | Mutate Auto | `org.department.edit` | `plan:base` (`ai.mcp.write_enabled`) |
| `org_assign_member` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Actions\AssignMemberAction` | Mutate HITL | `org.member.assign` | `plan:base` (`ai.mcp.write_enabled`) |
| `org_transfer_member` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Actions\TransferMemberAction` | Mutate HITL | `org.member.transfer` | `plan:base` (`ai.mcp.write_enabled`) |
| `org_reconcile_seats` | `crm` / `Organization` | `FlexCrm\Modules\Organization\Application\Actions\ReconcileSeatsAction` | Mutate HITL | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_get_active_context` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\GetActiveContextQuery` | Read | `access.context.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_list_permission_catalog` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\ListPermissionCatalogQuery` | Read | `access.catalog.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_list_roles` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\ListRolesQuery` | Read | `access.role.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_get_role_permissions` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\GetRolePermissionsQuery` | Read | `access.role.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_list_user_assignments` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\ListUserAssignmentsQuery` | Read | `access.assignment.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_explain_decision` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\ExplainAccessDecisionQuery` | Read | `access.audit.explain` | `plan:base` (`ai.mcp.enabled`) |
| `access_get_fls_mask` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Queries\GetFlsMaskQuery` | Read | `access.fls.view` | `plan:base` (`ai.mcp.enabled`) |
| `access_switch_active_role` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\SwitchActiveRoleAction` | Mutate Auto | `access.session.switch_role` | `plan:base` (`ai.mcp.enabled`) |
| `access_create_role` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\CreateRoleAction` | Mutate HITL | `access.role.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_update_role` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\UpdateRoleAction` | Mutate HITL | `access.role.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_assign_role` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\AssignRoleAction` | Mutate HITL | `access.assignment.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_revoke_role` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\RevokeRoleAction` | Mutate HITL | `access.assignment.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_grant_entity_share` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\GrantEntityShareAction` | Mutate HITL | `access.share.grant` | `plan:base` (`ai.mcp.write_enabled`) |
| `access_revoke_entity_share` | `crm` / `Access` | `FlexCrm\Modules\Access\Application\Actions\RevokeEntityShareAction` | Mutate HITL | `access.share.revoke` | `plan:base` (`ai.mcp.write_enabled`) |
| `settings_list_modules` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Queries\ListSettingsModulesQuery` | Read | `settings.schema.view` | `plan:base` (`ai.mcp.enabled`) |
| `settings_get_schema` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Queries\GetModuleSettingsSchemaQuery` | Read | `settings.schema.view` | `plan:base` (`ai.mcp.enabled`) |
| `settings_get_effective` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Queries\GetEffectiveSettingQuery` | Read | `settings.value.view` | `plan:base` (`ai.mcp.enabled`) |
| `settings_explain_cascade` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Queries\ExplainSettingCascadeQuery` | Read | `settings.value.explain` | `plan:base` (`ai.mcp.enabled`) |
| `settings_update_override` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Actions\UpdateSettingOverrideAction` | Mutate HITL | `settings.value.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `settings_reset_override` | `crm` / `Settings` | `FlexCrm\Modules\Settings\Application\Actions\ResetSettingOverrideAction` | Mutate HITL | `settings.value.manage` | `plan:base` (`ai.mcp.write_enabled`) |
| `entities_list_types` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Queries\ListEntityTypesQuery` | Read | `entities.type.view` | `plan:base` (`ai.mcp.enabled`) |
| `entities_get_summary` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Queries\GetEntitySummaryQuery` | Read | `entities.record.view` | `plan:base` (`ai.mcp.enabled`) |
| `entities_list_related` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Queries\ListRelatedEntitiesQuery` | Read | `entities.relation.view` | `plan:base` (`ai.mcp.enabled`) |
| `entities_get_discussion` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Queries\GetEntityDiscussionQuery` | Read | `entities.record.view` | `plan:base` (`ai.mcp.enabled`) |
| `entities_list_files` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Queries\ListEntityFilesQuery` | Read | `entities.record.view` | `plan:base` (`ai.mcp.enabled`) |
| `entities_link_related` | `crm` / `EntityDirectory` | `FlexCrm\Modules\EntityDirectory\Application\Actions\LinkRelatedEntitiesAction` | Mutate Auto | `entities.relation.link` | `plan:base` (`ai.mcp.write_enabled`) |
| `views_list_saved_views` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsQuery` | Read | `views.view.read` | `plan:base` (`ai.mcp.enabled`) |
| `views_get_saved_view` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Queries\GetSavedViewQuery` | Read | `views.view.read` | `plan:base` (`ai.mcp.enabled`) |
| `views_execute_saved_view` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewQuery` | Read | `views.view.execute` | `plan:base` (`ai.mcp.enabled`) |
| `views_create_saved_view` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewAction` | Mutate Auto | `views.view.create` | `plan:base` (`ai.mcp.write_enabled`) |
| `views_update_saved_view` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Actions\UpdateSavedViewAction` | Mutate Auto | `views.view.edit` | `plan:base` (`ai.mcp.write_enabled`) |
| `views_delete_saved_view` | `crm` / `SavedViews` | `FlexCrm\Modules\SavedViews\Application\Actions\DeleteSavedViewAction` | Mutate HITL | `views.view.delete` | `plan:base` (`ai.mcp.write_enabled`) |
| `projects_list` | `crm` / `Projects` | `FlexCrm\Modules\Projects\Application\Queries\ListProjectsQuery` | Read | `projects.project.view` | `plan:base` (`projects.core.enabled`) |
| `projects_get` | `crm` / `Projects` | `FlexCrm\Modules\Projects\Application\Queries\GetProjectQuery` | Read | `projects.project.view` | `plan:base` (`projects.core.enabled`) |
| `projects_create_from_template` | `crm` / `Projects` | `FlexCrm\Modules\Projects\Application\Actions\CreateProjectFromTemplateAction` | Mutate Auto | `projects.project.create` | `plan:base` (`projects.core.enabled`) |
| `projects_link_entity` | `crm` / `Projects` | `FlexCrm\Modules\Projects\Application\Actions\LinkProjectEntityAction` | Mutate Auto | `projects.project.edit` | `plan:base` (`projects.core.enabled`) |
| `projects_manage_members` | `crm` / `Projects` | `FlexCrm\Modules\Projects\Application\Actions\ManageProjectMembersAction` | Mutate HITL | `projects.member.manage` | `plan:base` (`projects.core.enabled`) |
| `boards_list` | `crm` / `Boards` | `FlexCrm\Modules\Boards\Application\Queries\ListBoardsQuery` | Read | `boards.board.view` | `plan:base` (`boards.core.enabled`) |
| `boards_get_cards` | `crm` / `Boards` | `FlexCrm\Modules\Boards\Application\Queries\GetBoardCardsQuery` | Read | `boards.board.view` | `plan:base` (`boards.core.enabled`) |
| `boards_move_card` | `crm` / `Boards` | `FlexCrm\Modules\Boards\Application\Actions\MoveBoardCardAction` | Mutate Auto | `boards.card.move` | `plan:base` (`boards.core.enabled`) |
| `boards_plan_sprint` | `crm` / `Boards` | `FlexCrm\Modules\Boards\Application\Actions\PlanBoardSprintAction` | Mutate Auto | `boards.sprint.plan` | `plan:base` (`boards.scrum.enabled`) |
| `boards_configure_columns` | `crm` / `Boards` | `FlexCrm\Modules\Boards\Application\Actions\ConfigureBoardColumnsAction` | Mutate HITL | `boards.board.configure` | `plan:base` (`boards.core.enabled`) |
| `sp_list_types` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Queries\ListSmartProcessTypesQuery` | Read | `smart_process.type.view` | `plan:base` (`smart_process.core.enabled`) |
| `sp_describe_type` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Queries\DescribeSmartProcessTypeQuery` | Read | `smart_process.type.view` | `plan:base` (`smart_process.core.enabled`) |
| `sp_search_records` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Queries\SearchSmartProcessRecordsQuery` | Read | `smart_process.record.view` | `plan:base` (`smart_process.core.enabled`) |
| `sp_get_record_card` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Queries\GetSmartProcessRecordCardQuery` | Read | `smart_process.record.view` | `plan:base` (`smart_process.core.enabled`) |
| `sp_create_record` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\CreateSmartProcessRecordAction` | Mutate Auto | `smart_process.record.create` | `plan:base` (`smart_process.core.enabled`) |
| `sp_update_record` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\UpdateSmartProcessRecordAction` | Mutate Auto | `smart_process.record.edit` | `plan:base` (`smart_process.core.enabled`) |
| `sp_move_stage` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\MoveSmartProcessStageAction` | Mutate HITL | `smart_process.record.move_stage` | `plan:base` (`smart_process.core.enabled`) |
| `sp_delete_record` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\DeleteSmartProcessRecordAction` | Mutate HITL | `smart_process.record.delete` | `plan:base` (`smart_process.core.enabled`) |
| `sp_evolve_schema` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\EvolveSmartProcessSchemaAction` | Mutate HITL | `smart_process.schema.manage` | `plan:base` (`smart_process.custom_create.enabled`) |
| `sp_define_custom_field` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\DefineCustomFieldAction` | Mutate HITL | `smart_process.schema.manage` | `plan:base` (`smart_process.custom_create.enabled`) |
| `sp_update_card_layout` | `crm` / `SmartProcesses` | `FlexCrm\Modules\SmartProcesses\Application\Actions\UpdateCardLayoutAction` | Mutate HITL | `smart_process.layout.manage` | `plan:base` (`smart_process.custom_create.enabled`) |
| `workflows_list_definitions` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Queries\ListWorkflowDefinitionsQuery` | Read | `workflows.definition.view` | `plan:base` (`workflows.core.enabled`) |
| `workflows_get_execution_status` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Queries\GetWorkflowExecutionStatusQuery` | Read | `workflows.execution.view` | `plan:base` (`workflows.core.enabled`) |
| `workflows_list_pending_approvals` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Queries\ListPendingApprovalsQuery` | Read | `workflows.approval.view` | `plan:base` (`workflows.core.enabled`) |
| `workflows_start_workflow` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Actions\StartWorkflowAction` | Mutate Auto | `workflows.execution.start` | `plan:base` (`workflows.core.enabled`) |
| `workflows_create_draft_from_prompt` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Actions\CreateWorkflowDraftAction` | Mutate Auto | `workflows.definition.edit` | `plan:base` (`workflows.dynamic.enabled`) |
| `workflows_submit_approval_decision` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Actions\SubmitApprovalDecisionAction` | Mutate HITL | `workflows.approval.decide` | `plan:base` (`workflows.core.enabled`) |
| `workflows_configure_ooo_delegation` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Actions\ConfigureOooDelegationAction` | Mutate HITL | `workflows.approval.delegate` | `plan:base` (`workflows.core.enabled`) |
| `workflows_cancel_execution` | `crm` / `Workflows` | `FlexCrm\Modules\Workflows\Application\Actions\CancelWorkflowExecutionAction` | Mutate HITL | `workflows.execution.cancel` | `plan:base` (`workflows.core.enabled`) |
| `verticals_list_installed` | `crm` / `VerticalHost` | `FlexCrm\Modules\VerticalHost\Application\Queries\ListInstalledVerticalsQuery` | Read | `verticals.registry.view` | `plan:base` (`ai.mcp.enabled`) |
| `verticals_get_install_status` | `crm` / `VerticalHost` | `FlexCrm\Modules\VerticalHost\Application\Queries\GetVerticalInstallStatusQuery` | Read | `verticals.registry.view` | `plan:base` (`ai.mcp.enabled`) |

---

### 5.4. Клетка `apps/crm` — Доменное кольцо (78 инструментов: 31 Read / 28 Mutate Auto / 19 Mutate HITL)

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `sales_get_entity_card` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\GetSalesEntityCardQuery` | Read | `sales.entity.view` | `plan:base` (`sales.core.enabled`) |
| `sales_search_counterparties` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\SearchCounterpartiesQuery` | Read | `sales.entity.view` | `plan:base` (`sales.core.enabled`) |
| `sales_search_requests` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\SearchRequestsQuery` | Read | `sales.request.view` | `plan:base` (`sales.core.enabled`) |
| `sales_search_leads` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\SearchLeadsQuery` | Read | `sales.lead.view` | `plan:base` (`sales.core.enabled`) |
| `sales_search_deals` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\SearchDealsQuery` | Read | `sales.deal.view` | `plan:base` (`sales.core.enabled`) |
| `sales_list_pipelines` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\ListPipelinesQuery` | Read | `sales.pipeline.view` | `plan:base` (`sales.core.enabled`) |
| `sales_list_timeline` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\ListTimelineQuery` | Read | `sales.entity.view` | `plan:base` (`sales.core.enabled`) |
| `sales_find_duplicates` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\FindDuplicateCounterpartiesQuery` | Read | `sales.entity.view` | `plan:base` (`sales.core.enabled`) |
| `sales_get_pipeline_analytics` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Queries\GetPipelineAnalyticsQuery` | Read | `sales.analytics.view` | `plan:base` (`sales.analytics.enabled`) |
| `sales_create_request` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\CreateRequestAction` | Mutate Auto | `sales.request.create` | `plan:base` (`sales.core.enabled`) |
| `sales_qualify_request` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\QualifyRequestAction` | Mutate Auto | `sales.request.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_create_lead` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\CreateLeadAction` | Mutate Auto | `sales.lead.create` | `plan:base` (`sales.core.enabled`) |
| `sales_upsert_company` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\UpsertCompanyAction` | Mutate Auto | `sales.company.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_upsert_contact` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\UpsertContactAction` | Mutate Auto | `sales.contact.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_create_deal` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\CreateDealAction` | Mutate Auto | `sales.deal.create` | `plan:base` (`sales.core.enabled`) |
| `sales_update_deal` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\UpdateDealAction` | Mutate Auto | `sales.deal.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_log_activity` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\LogActivityAction` | Mutate Auto | `sales.entity.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_link_entities` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\LinkSalesEntitiesAction` | Mutate Auto | `sales.entity.edit` | `plan:base` (`sales.core.enabled`) |
| `sales_convert_lead` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\ConvertLeadAction` | Mutate HITL | `sales.lead.convert` | `plan:base` (`sales.core.enabled`) |
| `sales_move_deal_stage` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\MoveDealStageAction` | Mutate HITL | `sales.deal.move_stage` | `plan:base` (`sales.core.enabled`) |
| `sales_record_marketing_consent` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\RecordMarketingConsentAction` | Mutate HITL | `sales.consent.manage` | `plan:base` (`sales.marketing.enabled`) |
| `sales_merge_entities` | `crm` / `Sales` | `FlexCrm\Modules\Sales\Application\Actions\MergeSalesEntitiesAction` | Mutate HITL | `sales.entity.merge` | `plan:base` (`sales.core.enabled`) |
| `tasks_search_tasks` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Queries\SearchTasksQuery` | Read | `tasks.task.view` | `plan:base` (`tasks.core.enabled`) |
| `tasks_get_task_card` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardQuery` | Read | `tasks.task.view` | `plan:base` (`tasks.core.enabled`) |
| `tasks_get_dependency_graph` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Queries\GetTaskDependencyGraphQuery` | Read | `tasks.task.view` | `plan:base` (`tasks.dependencies.enabled`) |
| `tasks_get_member_kpi` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Queries\GetMemberKpiQuery` | Read | `tasks.kpi.view` | `plan:base` (`tasks.kpi.enabled`) |
| `tasks_create_task` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\CreateTaskAction` | Mutate Auto | `tasks.task.create` | `plan:base` (`tasks.core.enabled`) |
| `tasks_update_task` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskAction` | Mutate Auto | `tasks.task.edit` | `plan:base` (`tasks.core.enabled`) |
| `tasks_transition_task_status` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusAction` | Mutate Auto | `tasks.task.transition` | `plan:base` (`tasks.core.enabled`) |
| `tasks_manage_checklist` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskChecklistAction` | Mutate Auto | `tasks.task.edit` | `plan:base` (`tasks.core.enabled`) |
| `tasks_link_dependency` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\LinkTaskDependencyAction` | Mutate Auto | `tasks.task.edit` | `plan:base` (`tasks.dependencies.enabled`) |
| `tasks_create_task_template` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateAction` | Mutate Auto | `tasks.template.create` | `plan:base` (`tasks.core.enabled`) |
| `tasks_instantiate_template` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\InstantiateTaskTemplateAction` | Mutate Auto | `tasks.task.create` | `plan:base` (`tasks.core.enabled`) |
| `tasks_configure_recurrence` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\ConfigureTaskRecurrenceAction` | Mutate Auto | `tasks.task.edit` | `plan:base` (`tasks.recurrence.enabled`) |
| `tasks_log_time_entry` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\LogTaskTimeEntryAction` | Mutate Auto | `tasks.time.log` | `plan:base` (`tasks.core.enabled`) |
| `tasks_delete_task` | `crm` / `Tasks` | `FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskAction` | Mutate HITL | `tasks.task.delete` | `plan:base` (`tasks.core.enabled`) |
| `calendar_list_calendars` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\ListCalendarsQuery` | Read | `calendar.calendar.view` | `plan:base` (`calendar.core.enabled`) |
| `calendar_list_events` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\ListCalendarEventsQuery` | Read | `calendar.event.view` | `plan:base` (`calendar.core.enabled`) |
| `calendar_get_free_busy` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\GetFreeBusyQuery` | Read | `calendar.event.view_busy` | `plan:base` (`calendar.core.enabled`) |
| `calendar_find_free_slots` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\FindFreeSlotsQuery` | Read | `calendar.event.view_busy` | `plan:base` (`calendar.core.enabled`) |
| `calendar_list_resources` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\ListBookableResourcesQuery` | Read | `calendar.resource.view` | `plan:base` (`calendar.resource_booking.enabled`) |
| `calendar_list_booking_slots` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Queries\ListBookingSlotsQuery` | Read | `calendar.booking.view` | `plan:base` (`calendar.core.enabled`) |
| `calendar_schedule_event` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\ScheduleCalendarEventAction` | Mutate Auto | `calendar.event.create` | `plan:base` (`calendar.core.enabled`) |
| `calendar_reschedule_event` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\RescheduleCalendarEventAction` | Mutate Auto | `calendar.event.edit` | `plan:base` (`calendar.core.enabled`) |
| `calendar_respond_rsvp` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\RespondRsvpAction` | Mutate Auto | `calendar.event.respond` | `plan:base` (`calendar.core.enabled`) |
| `calendar_book_resource` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\BookResourceAction` | Mutate Auto | `calendar.resource.book` | `plan:base` (`calendar.resource_booking.enabled`) |
| `calendar_release_resource_booking` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\ReleaseResourceBookingAction` | Mutate HITL | `calendar.resource.manage` | `plan:base` (`calendar.resource_booking.enabled`) |
| `calendar_share_calendar` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\ShareCalendarAction` | Mutate HITL | `calendar.calendar.share` | `plan:base` (`calendar.core.enabled`) |
| `calendar_cancel_event` | `crm` / `Calendar` | `FlexCrm\Modules\Calendar\Application\Actions\CancelCalendarEventAction` | Mutate HITL | `calendar.event.cancel` | `plan:base` (`calendar.core.enabled`) |
| `attendance_get_production_calendar` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\GetProductionCalendarQuery` | Read | `attendance.calendar.view` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_list_work_schedules` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\ListWorkSchedulesQuery` | Read | `attendance.schedule.view` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_get_my_timesheet` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\GetMyTimesheetQuery` | Read | `attendance.timesheet.view_own` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_get_employee_timesheet` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\GetEmployeeTimesheetQuery` | Read | `attendance.timesheet.view_others` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_get_team_availability` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\GetTeamAvailabilityQuery` | Read | `attendance.timesheet.view_others` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_list_pending_confirmations` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\ListPendingDayConfirmationsQuery` | Read | `attendance.day_session.confirm` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_preview_t13_summary` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Queries\PreviewT13SummaryQuery` | Read | `attendance.timesheet.view_others` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_start_work_day` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\StartWorkDayAction` | Mutate Auto | `attendance.day_session.record` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_pause_work_day` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\PauseWorkDayAction` | Mutate Auto | `attendance.day_session.record` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_stop_work_day` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\StopWorkDayAction` | Mutate Auto | `attendance.day_session.record` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_request_absence` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\RequestAbsenceAction` | Mutate Auto | `attendance.absence.request` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_request_correction` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\RequestTimeCorrectionAction` | Mutate HITL | `attendance.correction.request` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_confirm_day_session` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\ConfirmDaySessionAction` | Mutate HITL | `attendance.day_session.confirm` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_approve_absence` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\ApproveAbsenceAction` | Mutate HITL | `attendance.absence.approve` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_approve_correction` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\ApproveTimeCorrectionAction` | Mutate HITL | `attendance.correction.approve` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_assign_work_schedule` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\AssignWorkScheduleAction` | Mutate HITL | `attendance.schedule.assign` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_record_day_override` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\RecordDayOverrideAction` | Mutate HITL | `attendance.override.record` | `app:attendance` (`attendance.core.enabled`) |
| `attendance_lock_and_export_t13` | `crm` / `Attendance` | `FlexCrm\Modules\Attendance\Application\Actions\LockAndExportT13Action` | Mutate HITL | `attendance.timesheet.export` | `app:attendance` (`attendance.core.enabled`) |
| `commerce_search_catalog` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Queries\SearchCommerceCatalogQuery` | Read | `commerce.catalog.view` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_resolve_price` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Queries\ResolveProductPriceQuery` | Read | `commerce.catalog.view` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_check_stock` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Queries\CheckWarehouseStockQuery` | Read | `commerce.stock.view` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_get_quote` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Queries\GetQuoteQuery` | Read | `commerce.quote.view` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_list_orders` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Queries\ListOrdersQuery` | Read | `commerce.order.view` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_create_quote_from_deal` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\CreateQuoteFromDealAction` | Mutate Auto | `commerce.quote.create` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_sync_deal_items` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\SyncDealQuoteItemsAction` | Mutate Auto | `commerce.quote.edit` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_submit_quote_for_approval` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\SubmitQuoteForApprovalAction` | Mutate HITL | `commerce.quote.submit` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_issue_order_from_quote` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\IssueOrderFromQuoteAction` | Mutate HITL | `commerce.quote.convert` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_generate_invoice_pdf` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\GenerateInvoicePdfAction` | Mutate HITL | `commerce.invoice.issue` | `app:commerce` (`commerce.core.enabled`) |
| `commerce_manage_subscription` | `crm` / `Commerce` | `FlexCrm\Modules\Commerce\Application\Actions\UpdateCustomerSubscriptionAction` | Mutate HITL | `commerce.subscription.manage` | `app:commerce` (`commerce.subscriptions.enabled`) |

---

### 5.5. Клетка `apps/files` (25 инструментов: 12 Read / 6 Mutate Auto / 7 Mutate HITL)

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `files_search_nodes` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Queries\SearchNodesQuery` | Read | `files.node.view` | `plan:base` (`files.core.enabled`) |
| `files_list_folder` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Queries\ListFolderQuery` | Read | `files.node.view` | `plan:base` (`files.core.enabled`) |
| `files_get_node_meta` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaQuery` | Read | `files.node.view` | `plan:base` (`files.core.enabled`) |
| `files_ensure_entity_drive` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction` | Mutate Auto | `files.drive.ensure` | `plan:base` (`files.core.enabled`) |
| `files_create_folder` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\CreateFolderAction` | Mutate Auto | `files.node.create` | `plan:base` (`files.core.enabled`) |
| `files_promote_from_personal_drive` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\PromotePersonalNodeAction` | Mutate Auto | `files.node.create` | `plan:base` (`files.core.enabled`) |
| `files_move_node` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\MoveNodeAction` | Mutate HITL | `files.node.move` | `plan:base` (`files.core.enabled`) |
| `files_update_node_grant` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\UpdateNodeGrantAction` | Mutate HITL | `files.acl.manage` | `plan:base` (`files.core.enabled`) |
| `files_place_legal_hold` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldAction` | Mutate HITL | `files.legal_hold.place` | `plan:base` (`compliance.legal_hold.enabled`) |
| `files_release_legal_hold` | `files` / `DocumentVault` | `FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldAction` | Mutate HITL | `files.legal_hold.release` | `plan:base` (`compliance.legal_hold.enabled`) |
| `office_search_content` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Queries\SearchDocumentContentQuery` | Read | `collab.document.view` | `addon:collab` (`collab.core.enabled`) |
| `office_describe_document` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Queries\DescribeDocumentQuery` | Read | `collab.document.view` | `addon:collab` (`collab.core.enabled`) |
| `office_read_document_excerpt` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Queries\ReadDocumentExcerptQuery` | Read | `collab.document.view` | `addon:collab` (`collab.core.enabled`) |
| `office_get_proposal_status` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Queries\GetProposalStatusQuery` | Read | `collab.document.view` | `addon:collab` (`collab.core.enabled`) |
| `office_list_comments` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Queries\ListDocumentCommentsQuery` | Read | `collab.document.view` | `addon:collab` (`collab.core.enabled`) |
| `office_propose_document_edit` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Actions\ProposeDocumentEditAction` | Mutate Auto | `collab.document.suggest` | `addon:collab` (`collab.core.enabled`) |
| `office_add_comment` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Actions\AddDocumentCommentAction` | Mutate Auto | `collab.document.comment` | `addon:collab` (`collab.core.enabled`) |
| `office_commit_document_proposal` | `files` / `Collab` | `FlexCrm\Modules\Collab\Application\Actions\CommitDocumentProposalAction` | Mutate HITL | `collab.document.commit` | `addon:collab` (`collab.core.enabled`) |
| `sheets_describe_workbook` | `files` / `Spreadsheets` | `FlexCrm\Modules\Spreadsheets\Application\Queries\DescribeWorkbookQuery` | Read | `sheets.workbook.view` | `addon:sheets` (`sheets.core.enabled`) |
| `sheets_read_sheet_range` | `files` / `Spreadsheets` | `FlexCrm\Modules\Spreadsheets\Application\Queries\ReadSheetRangeQuery` | Read | `sheets.workbook.view` | `addon:sheets` (`sheets.core.enabled`) |
| `sheets_export_range_csv` | `files` / `Spreadsheets` | `FlexCrm\Modules\Spreadsheets\Application\Actions\ExportRangeCsvAction` | Mutate Auto | `sheets.workbook.export` | `addon:sheets` (`sheets.core.enabled`) |
| `sheets_propose_formula_or_values` | `files` / `Spreadsheets` | `FlexCrm\Modules\Spreadsheets\Application\Actions\ApplySheetProposalAction` | Mutate HITL | `sheets.workbook.edit` | `addon:sheets` (`sheets.core.enabled`) |
| `templates_list_templates` | `files` / `DocumentTemplates` | `FlexCrm\Modules\DocumentTemplates\Application\Queries\ListTemplatesQuery` | Read | `templates.template.view` | `plan:base` (`templates.core.enabled`) |
| `templates_describe_template_variables` | `files` / `DocumentTemplates` | `FlexCrm\Modules\DocumentTemplates\Application\Queries\DescribeTemplateVariablesQuery` | Read | `templates.template.view` | `plan:base` (`templates.core.enabled`) |
| `templates_render_template_from_entity` | `files` / `DocumentTemplates` | `FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateFromEntityAction` | Mutate HITL | `templates.template.render` | `plan:base` (`templates.pdf.enabled`) |

---

### 5.6. Клетка `apps/messenger` (19 инструментов: 9 Read / 7 Mutate Auto / 3 Mutate HITL)

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `messenger_ensure_or_get_discussion` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\EnsureOrGetDiscussionQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_list_channels` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\ListChannelsQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_list_messages` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\ListChannelMessagesQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_get_thread_replies` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\GetThreadRepliesQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_search_messages` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\SearchMessagesQuery` | Read | `messenger.channel.search` | `plan:base` (`messenger.core.enabled`) |
| `messenger_get_unread_summary` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\GetUnreadSummaryQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_omnichannel_list_channels` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Queries\ListOmnichannelChannelsQuery` | Read | `messenger.channel.read` | `plan:base` (`messenger.omnichannel.enabled`) |
| `messenger_post_internal_message` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\PostInternalMessageAction` | Mutate Auto | `messenger.message.post_internal` | `plan:base` (`messenger.core.enabled`) |
| `messenger_post_whisper_note` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\PostWhisperNoteAction` | Mutate Auto | `messenger.message.whisper` | `plan:base` (`messenger.omnichannel.enabled`) |
| `messenger_toggle_reaction` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\ToggleMessageReactionAction` | Mutate Auto | `messenger.message.react` | `plan:base` (`messenger.core.enabled`) |
| `messenger_mark_read` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\MarkChannelReadAction` | Mutate Auto | `messenger.channel.read` | `plan:base` (`messenger.core.enabled`) |
| `messenger_create_poll` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\CreateChatPollAction` | Mutate Auto | `messenger.message.post_internal` | `plan:base` (`messenger.core.enabled`) |
| `messenger_bind_attachment` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\BindChatAttachmentAction` | Mutate HITL | `messenger.message.attach` | `plan:base` (`messenger.core.enabled`) |
| `messenger_send_external_reply` | `messenger` / `Messenger` | `FlexCrm\Modules\Messenger\Application\Actions\SendExternalOmnichannelReplyAction` | Mutate HITL | `messenger.omnichannel.reply_external` | `plan:base` (`messenger.omnichannel.enabled`) |
| `notifications_list_inbox` | `messenger` / `Notifications` | `FlexCrm\Modules\Notifications\Application\Queries\ListInboxNotificationsQuery` | Read | `notifications.inbox.view` | `plan:base` (`notifications.core.enabled`) |
| `notifications_get_entity_subscription` | `messenger` / `Notifications` | `FlexCrm\Modules\Notifications\Application\Queries\GetEntitySubscriptionQuery` | Read | `notifications.subscription.view` | `plan:base` (`notifications.core.enabled`) |
| `notifications_mark_read` | `messenger` / `Notifications` | `FlexCrm\Modules\Notifications\Application\Actions\MarkNotificationsReadAction` | Mutate Auto | `notifications.inbox.manage` | `plan:base` (`notifications.core.enabled`) |
| `notifications_update_entity_mute` | `messenger` / `Notifications` | `FlexCrm\Modules\Notifications\Application\Actions\UpdateEntityMuteAction` | Mutate Auto | `notifications.subscription.manage` | `plan:base` (`notifications.core.enabled`) |
| `notifications_update_quiet_hours` | `messenger` / `Notifications` | `FlexCrm\Modules\Notifications\Application\Actions\UpdateQuietHoursAction` | Mutate HITL | `notifications.preferences.manage` | `plan:base` (`notifications.core.enabled`) |

---

### 5.7. Клетка `apps/feed` (16 инструментов: 8 Read / 1 Mutate Auto / 7 Mutate HITL)

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `feed_list_posts` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\ListFeedPostsQuery` | Read | `feed.post.view` | `plan:base` (`feed.core.enabled`) |
| `feed_get_post` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\GetFeedPostQuery` | Read | `feed.post.view` | `plan:base` (`feed.core.enabled`) |
| `feed_search_posts` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\SearchFeedPostsQuery` | Read | `feed.post.view` | `plan:base` (`feed.core.enabled`) |
| `feed_list_groups` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\ListFeedGroupsQuery` | Read | `feed.group.view` | `plan:base` (`feed.core.enabled`) |
| `feed_get_ack_report` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\GetAnnouncementAckReportQuery` | Read | `feed.post.publish_company` | `plan:base` (`feed.core.enabled`) |
| `feed_get_poll_results` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Queries\GetFeedPollResultsQuery` | Read | `feed.post.view` | `plan:base` (`feed.core.enabled`) |
| `feed_acknowledge_announcement` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\AcknowledgeAnnouncementAction` | Mutate Auto | `feed.post.acknowledge` | `plan:base` (`feed.core.enabled`) |
| `feed_create_post` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\CreateFeedPostAction` | Mutate HITL | `feed.post.create` | `plan:base` (`feed.core.enabled`) |
| `feed_publish_company_announcement` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\PublishCompanyAnnouncementAction` | Mutate HITL | `feed.post.publish_company` | `plan:base` (`feed.core.enabled`) |
| `feed_create_poll` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\CreateFeedPollAction` | Mutate HITL | `feed.post.create` | `plan:base` (`feed.core.enabled`) |
| `feed_vote_poll` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\VoteFeedPollAction` | Mutate HITL | `feed.post.vote` | `plan:base` (`feed.core.enabled`) |
| `feed_create_group` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\CreateFeedGroupAction` | Mutate HITL | `feed.group.create` | `plan:base` (`feed.core.enabled`) |
| `feed_manage_group_member` | `feed` / `Feed` | `FlexCrm\Modules\Feed\Application\Actions\ManageFeedGroupMemberAction` | Mutate HITL | `feed.group.manage` | `plan:base` (`feed.core.enabled`) |
| `audit_query_events` | `feed` / `Audit` | `FlexCrm\Modules\Audit\Application\Queries\QueryAuditEventsQuery` | Read | `audit.log.view` | `plan:base` (`audit.core.enabled`) |
| `audit_verify_merkle_proof` | `feed` / `Audit` | `FlexCrm\Modules\Audit\Application\Queries\VerifyMerkleProofQuery` | Read | `audit.log.view` | `plan:base` (`audit.core.enabled`) |
| `audit_export_compliance_bundle` | `feed` / `Audit` | `FlexCrm\Modules\Audit\Application\Actions\ExportComplianceBundleAction` | Mutate HITL | `audit.log.export` | `plan:base` (`audit.export.enabled`) |

---

### 5.8. Отраслевые вертикали (`modules/verticals/*`: 27 инструментов — `Construction` 17, `Hospitality` 10)

> *Любой вызов ниже требует не только наличия слота в тарифе компании ($D_1$), но и личного `AppSeat` у текущего пользователя/аппрувера ($D_2$, **включая `company_owner`**) и соблюдения PG 19 `RESTRICTIVE` RLS схемы `vert_<slug>`.*

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `construction_list_sites` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\ListConstructionSitesQuery` | Read | `construction.site.view` | `app:construction` (`construction.core.enabled`) |
| `construction_get_site_budget` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\GetSiteBudgetQuery` | Read | `construction.estimate.view` | `app:construction` (`construction.core.enabled`) |
| `construction_list_work_orders` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\ListWorkOrdersQuery` | Read | `construction.work_order.view` | `app:construction` (`construction.core.enabled`) |
| `construction_get_validation_report` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\GetSmetaValidationReportQuery` | Read | `construction.estimate.view` | `app:construction` (`construction.core.enabled`) |
| `construction_get_overbilling_headroom` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\GetOverbillingHeadroomQuery` | Read | `construction.ks_act.view` | `app:construction` (`construction.core.enabled`) |
| `construction_search_normatives` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\SearchConstructionNormativesQuery` | Read | `construction.estimate.view` | `app:construction` (`construction.core.enabled`) |
| `construction_reconcile_submission` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\ReconcileExternalSubmissionQuery` | Read | `construction.external.view` | `app:construction_external` (`construction.external_submit.enabled`) |
| `construction_validate_estimate_421pr` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\ValidateEstimate421PrQuery` | Read | `construction.estimate.validate` | `app:construction` (`construction.smeta_ai.enabled`) |
| `construction_propose_smeta_repair` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Queries\ProposeSmetaRepairQuery` | Read | `construction.estimate.validate` | `app:construction` (`construction.smeta_ai.enabled`) |
| `construction_create_request_draft` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\CreateSupplyRequestDraftAction` | Mutate Auto | `construction.request.create` | `app:construction` (`construction.core.enabled`) |
| `construction_create_work_order_draft` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderDraftAction` | Mutate Auto | `construction.work_order.create` | `app:construction` (`construction.core.enabled`) |
| `construction_log_work_progress` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\LogWorkProgressAction` | Mutate HITL | `construction.work.record` | `app:construction` (`construction.core.enabled`) |
| `construction_assemble_ks2_draft` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\AssembleKs2DraftAction` | Mutate HITL | `construction.ks_act.create` | `app:construction` (`construction.ks_acts.enabled`) |
| `construction_apply_smeta_repair` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\ApplySmetaRepairAction` | Mutate HITL | `construction.estimate.edit` | `app:construction` (`construction.smeta_ai.enabled`) |
| `construction_approve_estimate` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\ApproveEstimateAction` | Mutate HITL | `construction.estimate.approve` | `app:construction` (`construction.core.enabled`) |
| `construction_submit_ks_act` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\SubmitKsActAction` | Mutate HITL | `construction.ks_act.sign` | `app:construction` (`construction.ks_acts.enabled`) |
| `construction_submit_external_package` | `crm` / `Construction` | `FlexCrm\Verticals\Construction\Application\Actions\SubmitExternalPackageAction` | Mutate HITL | `construction.external.submit` | `app:construction_external` (`construction.external_submit.enabled`) |
| `hospitality_check_availability` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Queries\CheckRoomAvailabilityQuery` | Read | `hospitality.room.view` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_list_reservations` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Queries\ListReservationsQuery` | Read | `hospitality.booking.view` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_get_reservation` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Queries\GetReservationQuery` | Read | `hospitality.booking.view` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_get_room_board` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Queries\GetRoomChessboardQuery` | Read | `hospitality.room.view` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_calculate_stay_quote` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Queries\CalculateStayQuoteQuery` | Read | `hospitality.rate.view` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_create_booking` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Actions\CreateBookingAction` | Mutate Auto | `hospitality.booking.create` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_modify_booking` | `crm` / `Hospitality` | `FlexCrm\Modules\...\Application\Actions\ModifyBookingAction` *(FQCN: `FlexCrm\Verticals\Hospitality\Application\Actions\ModifyBookingAction`)* | Mutate Auto | `hospitality.booking.edit` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_checkin_guest` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Actions\CheckinGuestAction` | Mutate HITL | `hospitality.booking.checkin` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_checkout_folio` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Actions\CheckoutFolioAction` | Mutate HITL | `hospitality.folio.checkout` | `app:hospitality` (`hospitality.core.enabled`) |
| `hospitality_cancel_booking` | `crm` / `Hospitality` | `FlexCrm\Verticals\Hospitality\Application\Actions\CancelBookingAction` | Mutate HITL | `hospitality.booking.cancel` | `app:hospitality` (`hospitality.core.enabled`) |

*(Примечание: канонический FQCN для `hospitality_modify_booking` — `FlexCrm\Verticals\Hospitality\Application\Actions\ModifyBookingAction`.)*

---

### 5.9. Посадочный шов под будущую интеграцию `iFina` (`Deferred Post-iFina Seam Blueprint` — в счёт 262 внутрирепозиторных тулов `Phase 00..11` НЕ входит)

> *По `DECISIONS.md` (`CF-22`, `ADR-N24`) бан `aifina` в `CanonicalToolRegistry` снимается при наличии активного слота `app:accounting` и личного `AppSeat` у актора. Инструменты `aifina_*` работают в режиме `trust_tier: first_party_sibling` (собственная БД `iFina`) через прокси-диспетчер `McpHub` поверх `Proxyma` mTLS/HMAC + RFC 8707 audience token (0 token passthrough) с верификацией `schema_sha256` против Tool Poisoning / Rug-Pull и N−1 совместимостью с `AiFinaExportPort`.*

| MCP Tool Name (`<= 64`, без точек) | Клетка / Модуль | Исполнимый PHP-класс (`*Action` / `*Query` FQCN) | Режим | Required Permission | Tariff / AppSeat Slot |
|---|---|---|---|---|---|
| `aifina_get_counterparty_balance` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceQuery` | Read | `aifina.ledger.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_list_journal_entries` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Queries\AifinaListJournalEntriesQuery` | Read | `aifina.ledger.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_get_invoice_reconciliation` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetInvoiceReconciliationQuery` | Read | `aifina.reconciliation.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_list_bank_statements` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Queries\AifinaListBankStatementsQuery` | Read | `aifina.bank.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_get_tax_calendar` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Queries\AifinaGetTaxCalendarQuery` | Read | `aifina.tax.view` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_sync_accounting_facts` | `central` / `Billing` → `iFina` | `FlexCrm\Modules\Billing\Application\Actions\SyncAifinaAccountingFactsAction` | Mutate Auto | `aifina.facts.sync` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_create_payment_draft` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Actions\AifinaCreatePaymentDraftAction` | Mutate HITL | `aifina.payment.create` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_post_primary_document` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Actions\AifinaPostPrimaryDocumentAction` | Mutate HITL | `aifina.document.post` | `app:accounting` (`aifina.core.enabled`) |
| `aifina_issue_upd_document` | `federated` / `iFina` (`McpHub` proxy) | `FlexCrm\Modules\McpHub\Application\Actions\AifinaIssueUpdDocumentAction` | Mutate HITL | `aifina.upd.issue` | `app:accounting` (`aifina.upd.enabled`) |
