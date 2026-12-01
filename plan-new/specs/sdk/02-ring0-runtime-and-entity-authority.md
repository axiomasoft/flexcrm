# S01.2 — Публичные контракты Кольца 0 (`kernel`/`runtime`) и `EntityAuthority`

> **Модульный срез спецификации:** [`../S01-CORE-SDK-PHP-CONTRACTS.md`](../S01-CORE-SDK-PHP-CONTRACTS.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 2. Точный реестр публичных контрактов Кольца 0 (`packages/kernel` + `packages/runtime`)

### 2.1. Консолидированные контракты в `packages/kernel/src/` (`FlexChassis\Kernel\`)

| Путь файла | FQCN | Роль и обязательные методы | Что заменяет / исправляет на `HEAD = 47ff495` |
|---|---|---|---|
| `src/Problem/ProblemCategory.php` | `FlexChassis\Kernel\Problem\ProblemCategory` | `enum ProblemCategory: string` (`defaultHttpStatus(): int`, `isDefaultRetryable(): bool`) | Убирает ручной проброс HTTP-кодов в домен |
| `src/Problem/FieldViolation.php` | `FlexChassis\Kernel\Problem\FieldViolation` | `final readonly class FieldViolation(string $pointer, string $code, string $detail)` | Унифицирует ошибки валидации полей |
| `src/Problem/DomainProblem.php` | `FlexChassis\Kernel\Problem\DomainProblem` | `final class DomainProblem extends RuntimeException` (`httpStatus()`, `isRetryable()`, `legacyV1Code()`) | Заменяет все **54** разрозненных `*Problem` / `*Exception` в модулях |
| `src/Entitlements/TariffGatePort.php` | `FlexChassis\Kernel\Entitlements\TariffGatePort` | `decide(EntitlementCheckRequest $req): EntitlementDecision` (поддерживает `minimumPolicyEpoch`, `readStaleWindow`, `requiresUserSeat` и `seatOrdinal`) | Ликвидирует дубль `FlexChassis\Kernel\Ports\TariffGatePort` (split-brain #12) |
| `src/Sql/SqlLexer.php` | `FlexChassis\Kernel\Sql\SqlLexer` | `tokenize(string $sql): list<SqlToken>`, `extractTargetRelations(list<SqlToken> $tokens): list<QualifiedTable>`, `extractMutatedColumns(list<SqlToken> $tokens): list<string>` | Ликвидирует двойную токенизацию `SqlMutationColumns` + `SqlTokens` и баг ложных срабатываний `TenantSqlGuard` (#10) |
| `src/Database/StateMachineSqlGuard.php` | `FlexChassis\Kernel\Database\StateMachineSqlGuard` | Экземплярное состояние (0 `private static`!), `enter(ConnectionInterface $db, string $entityType, string $qualifiedTable, string $gucName): GuardScope` | Исправляет P0 обход FSM (#5): мутация таблицы `A` больше не разблокирует `UPDATE table_b SET status = ...` |
| `src/StateMachine/StateMachine.php` | `FlexChassis\Kernel\StateMachine\StateMachine` | `fire(string $entityType, string $table, object $entity, string $targetState, callable $apply): mixed`; `extractState()` использует `method_exists($entity, $m)` вместо `is_callable()` | Исправляет P0 падение на Eloquent `__call()` (#6) |
| `src/Database/TenantSqlTransaction.php` | `FlexChassis\Kernel\Database\TenantSqlTransaction` | `run(...)`: `SET TRANSACTION ISOLATION LEVEL` строго первым внутри `BEGIN`; 1-RTT CTE (`public.tenant_binding` + `flexcrm.*` GUC); сохраняет флаг `poisoned` в `WeakMap<ConnectionInterface, bool>` до закрытия соединения; 0 лишних `pg_backend_pid()` перед `COMMIT` | Исправляет баг стирания `poisoned` и лишние RTT (#9) |
| `src/Scope/ScopeContext.php` | `FlexChassis\Kernel\Scope\ScopeContext` | Конструктор канонически сортирует и дедуплицирует `$visibleScopeIds` (`sort($ids, SORT_STRING)`) | Исправляет ложный `TenantContextSwitchException` во вложенных TX (#11) |
| `src/Database/FlexTenantMigration.php` | `FlexChassis\Kernel\Database\FlexTenantMigration` | `final public function up()/down()`: `$connection = null`, проверка `acc_<hex> \| template_flexcrm_v<N>`, `SET LOCAL ROLE`, `MigrationDownGuard` | Чинит 17 сломанных tenant-миграций и Golden Template |
| `src/Database/RlsPolicyBuilder.php` | `FlexChassis\Kernel\Database\RlsPolicyBuilder` | `enforceCompanyScopedRls(...)`, `gucUuidExpr(...)` — генерирует строго 4 раздельные политики с `(SELECT ...)` `InitPlan` | Запрещает `FOR ALL` RLS без `WITH CHECK` |
| `src/Database/ExternalIoGuard.php` | `FlexChassis\Kernel\Database\ExternalIoGuard` | `assertOutsideTransaction(ConnectionInterface $db, string $sinkName): void` | Единый runtime-барьер S04 для HTTP/S3/SMTP/Redis-стримов |

### 2.2. Движки компиляции и исполнения в `packages/runtime/src/` (`FlexChassis\Runtime\`)

| Путь файла | FQCN | Назначение и контракт |
|---|---|---|
| `src/Http/CellBootstrap.php` | `FlexChassis\Runtime\Http\CellBootstrap` | Единая фабрика `bootstrap/app.php` (`<= 20 LOC`) для всех 6 клеток: регистрирует `ContextRequestBoundaryMiddleware` (исправленный под стандартный Laravel pipeline: `try { $response = $next($request); } finally { ConnectionHygiene::resetAll(); }` + RFC 9457 рендер!), `ProblemExceptionHandler`, `Schedule::alwaysOnOneServer()->useCache('redis_locks')`. |
| `src/Json/StrictJsonLexicalGuard.php` | `FlexChassis\Runtime\Json\StrictJsonLexicalGuard` | Побайтовый лексер сырого HTTP/Wire/MCP JSON-тела до `json_decode()`: мгновенно отклоняет дублирующиеся ключи на любом уровне вложенности (`S02`, `400 invalid_json_duplicate_key`) и экспоненциальные/дробные числа в денежных полях. |
| `src/Operations/SchemaCompiler.php` | `FlexChassis\Runtime\Operations\SchemaCompiler` | На этапе сборки рефлексирует `readonly` конструктор `*Input` / `*Output` DTO, строит строгую JSON Schema Draft 2020-12 (`additionalProperties: false`) и прогоняет `RecursiveBoundarySchemaValidator` (запрет `tenant_id`, `account_id`, `company_id`, `active_company_id`, `actor_id`, `actor_user_id`, `active_role_id`, `scope`, `grants`, `policy_epoch`, `incarnation`, а также `type: number` без явного non-monetary маркера на **любой глубине** `properties` / `items` / `oneOf` / `anyOf` / `allOf` / `$defs`). |
| `src/Operations/ManifestCompiler.php` | `FlexChassis\Runtime\Operations\ManifestCompiler` | Принимает список `ModuleManifest` и `VerticalModuleContract` клетки, компилирует `bootstrap/cache/flex_manifest.php` (OPcache static array) и детерминированно записывает `contracts/<cell>/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}` с JCS-подписью. |
| `src/Operations/OperationPipeline.php` | `FlexChassis\Runtime\Operations\OperationPipeline` | Универсальный 3-фазный конвейер исполнения любой зарегистрированной операции (`REST`, `Wire RPC`, `MCP` и `in-process`):<br>1. **`Tx0` (вне БД TX):** `StrictJsonLexicalGuard` → JSON Schema 2020-12 → `ScopeContext` → `TariffGatePort` (вкл. персональный `AppSeat`) → `AzGuard` `ActiveRole` + `Permission` → FLS Write Guard → 2-фазный `ConfirmationGate` (для HITL) → Rate Limit.<br>2. **`Tx1` (внутри `TenantSqlTransaction::run()`):** 1-RTT CTE (`public.tenant_binding` + `flexcrm.*` GUC + `access.verify_epoch_fence_v1`) → идемпотентный барьер `at1:` JCS (`pg_try_advisory_xact_lock` → `409 command_in_progress` при гонке) → десериализация `*Input` → `$action->execute($input, $ctx)` → сохранение квитанции идемпотентности и `integration.events` → `COMMIT`.<br>3. **`Tx0-post` (после `COMMIT`):** FLS Read Projector (рекурсивное удаление `Hidden` и маскирование `Masked`) → проекция ответа в REST JSON / подписанный HMAC Wire 200 / MCP `CallToolResult(structuredContent + TextContent)` → сигнал в Redis Dirty-Set. |
| `src/Http/ProblemProjector.php` | `FlexChassis\Runtime\Http\ProblemProjector` | Единый проектор `DomainProblem`: формирует RFC 9457 v2 JSON (`application/problem+json` + `legacy_error_code` для N−1), подписывает HMAC-SHA256 все 4xx/5xx ответы Wire (исправляя баг #1 бесконечных ретраев `WireOutcome::Unknown`), формирует структурированный `isError: true` для MCP. |

---

## 3. Межклеточный контракт `EntityAuthority` (Wire RPC, закрытие хардкода сущностей)

Каждая клетка, владеющая бизнес-сущностями (`crm`, `files`, `feed`), автоматически экспонирует через `OperationPipeline` три стандартизированных батчевых Wire-метода (до `100` элементов за вызов, с обязательным соблюдением резерва `WireDeadlineBudget`: вызов допускается при остатке бюджета родителя `>= 201ms`, получатель принимает при `>= 151ms`):

1. **`POST /internal/v1/<domain>/entities/resolve-access-batch`** (`<domain>.entities.resolve_access_batch`, `mutation: false`):
   - **Request:** `{ "purpose": "discussion_bind | drive_bind | feed_attach | rag_citation | relation_link", "items": [{ "type": "sales.deal", "id": "0195...", "min_acl_version": 12 }] }` (идентичность субъекта, `active_role_id` и `licensed_app_slots` берутся **строго** из подписанного заголовка `FlexCrm-Context`, никогда из тела!).
   - **Response:** `{ "results": [{ "type": "sales.deal", "id": "0195...", "visible": true, "allowed_actions": ["view", "comment", "attach_file"], "acl_version": 14, "lifecycle_state": "open", "principal_group_urn": "urn:flex:deal:0195...:participants" }] }`.
   - **Инвариант анти-оракула:** при `visible: false` поля `allowed_actions = []`, `lifecycle_state = null`, `principal_group_urn = null` — вызывающая клетка не может отличить «запись не существует» от «нет прав доступа».
2. **`POST /internal/v1/<domain>/entities/get-summary-batch`** (`<domain>.entities.get_summary_batch`, `mutation: false`):
   - Возвращает FLS-спроецированные карточки превью (`title`, `subtitle`, `status_badge`, `updated_at`, `acl_version`) для таймлайнов, чатов, ссылок и глобального поиска (если у пользователя есть базовое место `plan:base`, превью вертикальной карточки рендерится как `RedactedEntityBadge` без падения с `403`, не раскрывая защищённые коммерческие поля вертикали).
3. **`POST /internal/v1/<domain>/entities/exists-batch`** (`<domain>.entities.exists_batch`, `mutation: false`):
   - Служебный метод (разрешён **только** системным воркерам сверки целостности связей и оркестратору стирания 152-ФЗ).

### Семь канонических Outbox-событий жизненного цикла сущностей (`integration.events`):
1. `core.entity.created.v1`
2. `core.entity.updated.v1`
3. `core.entity.acl_changed.v1` *(содержит монотонную `acl_version`)*
4. `core.entity.company_transferred.v1` *(содержит `old_company_id`, `new_company_id`, `acl_version`)*
5. `core.entity.merged.v1` *(переводит обсуждение источника в `read_only_merged`, перепривязывает `EntityRef` связей)*
6. `core.entity.archived.v1` / `core.entity.deleted.v1`
7. `core.entity.erasure_requested.v1` *(запускает 152-ФЗ конвейер с проверкой 402-ФЗ `LegalHold`)*

---

## 4. Чеклист верификации для исполнителей карточек Core SDK

- [ ] `composer validate --strict` в корне, в `packages/sdk` и во всех 6 `apps/*` проходит с кодом `0`.
- [ ] `grep -rnE '(Illuminate\\|PDO|Redis|curl_|file_get_contents|getenv)' packages/sdk/src/` возвращает **0 совпадений** (`SdkZeroIoPurityTest`).
- [ ] `grep -rniE '(flexcrm|company_id|vaulter|comms|cns|aifina|tariffler|billium|commerz|azguard)' packages/{kernel,wire,outbox,runtime,testing}/src/` возвращает **0 совпадений** (`ChassisProductLiteralTest`, инвариант `S17`).
- [ ] `vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml --fail-on-uncovered` проходит с **0 нарушений и 0 непокрытых классов**.
- [ ] Двукратный запуск `tools/bin/manifest-compile` на одних и тех же исходниках порождает побайтово идентичные `contracts/<cell>/{openapi.yaml,wire.json,mcp-tools.json}` с совпадающим `jcs-sha256-v1:` хешем.
