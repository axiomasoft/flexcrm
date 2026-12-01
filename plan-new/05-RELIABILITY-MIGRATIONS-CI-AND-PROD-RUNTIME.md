# 05. Надёжность шасси, развязка клеток, миграции PG 19 RLS, 100% CI-гейт и Production Runtime (`plan-new/05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md`)

> **Статус:** Нормативная корневая спецификация реализации, подчинённая замороженной Конституции [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (`ADR-N05`, `ADR-N06`, `ADR-N07`, `ADR-N08`, `ADR-N26`, `ADR-N27`, `ADR-N29`, `ADR-N34`, `ADR-N35`, `ADR-N36`, `ADR-N37`; закрытие конфликтов `CF-04`, `CF-07`, `CF-08`, `CF-10`, `CF-13`, `CF-14`, `CF-16`, `CF-20`, `CF-21` и `C1..C12`).
> **Базовый стек:** PHP `8.6.0` · Laravel `13.35–13.44` · PostgreSQL `19.0` · PgBouncer `1.26.1` · Redis `7.4` · ClamAV `1.5.5` · Laravel Reverb `:8081` · Typst `0.13.1` · LibreOffice `26.2.7`.
> **Базовый срез кода:** `HEAD = 47ff495` (включая аудит среза `276c957` с верификацией живого кода и `.private-vendor/*`).

---

## Оглавление

1. [Закалка шасси `packages/{kernel,runtime,wire,outbox,testing}`, S17 и Composer Path Repositories](#1-закалка-шасси-packageskernelruntimewireoutboxtesting-s17-и-composer-path-repositories)
2. [Завершение сплита `comms` → `messenger` + `feed` (14 точек рассинхрона, 33 роли PG 19, `SocKit` без `Chatom`, `cells.json`)](#2-завершение-сплита-comms--messenger--feed-14-точек-рассинхрона-33-роли-pg-19-sockit-без-chatom-cellsjson)
3. [Клетка `apps/files`: 9 недостающих Wire-операций (13+ всего), Control/Data-Plane (`S04`) и 152-ФЗ vs 402-ФЗ (`S12`)](#3-клетка-appsfiles-9-недостающих-wire-операций-13-всего-controldata-plane-s04-и-152-фз-vs-402-фз-s12)
4. [Единый DAG `tenant-migrations.json`, `meta.schema_migrations`, `FlexTenantMigration`, `RlsPolicyBuilder`, `ai.ai_catalog_mounts` и `AuditSchema` V1](#4-единый-dag-tenant-migrationsjson-metaschema_migrations-flextenantmigration-rlspolicybuilder-aiai_catalog_mounts-и-auditschema-v1)
5. [12-шаговый `tools/bin/gate` (100% из `354+` тестов), PHPStan L8/L9, 9 AST-коллекторов, Deptrac 3.0 и Production Runtime](#5-12-шаговый-toolsbingate-100-из-354-тестов-phpstan-l8l9-9-ast-коллекторов-deptrac-30-и-production-runtime)

---

## 1. Закалка шасси `packages/{kernel,runtime,wire,outbox,testing}`, S17 и Composer Path Repositories

### 1.1. Конституционные рамки Кольца 0 (`ADR-N01`, `ADR-N05`, `ADR-N06`, `S17`)

Нейтральное шасси Кольца 0 (`packages/{kernel,wire,outbox,runtime,testing}`, Composer `axiomasoft/flex-{kernel,wire,outbox,runtime,testing}`, PSR-4 `FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\`) обязано содержать **ноль продуктовых литералов** (`S17`). Все продуктовые политики (список клеток, имена ролей БД, клеймы `company_id`/`company_mode`, статусы custody-эффектов, `packman.*`) передаются из хоста через DI-конфигурацию и контракты `packages/sdk` (`FlexCrm\Sdk\`).

### 1.2. Полная матрица закрытия всех 19 P0/P1/P2 багов шасси

#### Контур A — `packages/wire` (Баги #1–#4)

```mermaid
sequenceDiagram
    participant W as "IntentWorker / Caller"
    participant C as "WireClient + WireProtocol"
    participant N as "Network / Proxy"
    participant K as "WireKernel (Remote Cell)"
    participant R as "RedisNonceReplayStore"

    W->>C: "call(op, ctx, opId, idempKey, json)"
    C->>N: "Signed HTTP request (FlexCrm-* headers, JCS digest)"
    N->>K: "WireRequest"
    alt "WireError (4xx: invalid_json, duplicate_json_key, invalid_route, stale_context, invalid_signature)"
        K->>K: "Validate correlation headers (opId, digest, traceparent, sig syntax)"
        alt "Valid Wire correlation headers"
            K-->>C: "HTTP 4xx SIGNED envelope (v1-response, outcome=not_applied, retryable=false|true)"
            C-->>W: "WireReceipt(NotApplied) -> DeadLetter (0 infinite retries)"
        else "Malformed non-Wire garbage"
            K-->>N: "HTTP 400 unsigned RFC 9457 application/problem+json"
        end
    else "Valid signature + context"
        opt "Read operation (op.mutation === false)"
            K->>R: "SET wire:nonce:v1:{local}:{issuer}:{nonce} 1 PX 65000 NX"
            alt "Already exists (Replay)"
                K-->>C: "HTTP 409 SIGNED NotApplied (error_code=replay_detected, retryable=false)"
            end
        end
        K->>K: "TenantSqlTransaction (1-RTT CTE with statement_timeout)"
        K-->>C: "HTTP 200 SIGNED envelope (outcome=applied)"
    else "MITM / Unsigned 502 / Timeout"
        N-->>C: "Unsigned 502 or timeout"
        C-->>W: "WireReceipt(Unknown, status=502, retryable=true) -> Uncertain -> Reconcile by operation_id"
    end
```

| # | Sev | Пакет и точные файлы | Корневая причина бага | Инженерное исправление | Обязательный негативный регрессионный тест |
|---:|:---:|---|---|---|---|
| **1** | **P0** | [`WireKernel.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L56-L81), [`WireProtocol.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L99-L273), [`IntentWorker.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L255-L270), [`RemoteCustodyEffectStore.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L240-L257) | `WireKernel::handle()` отдаёт неподписанный `badRequest()` на любую ошибку `verifyRequest()`; клиент превращает неподписанный 4xx в `502 Unknown (retryable: true)` → бесконечные ретраи `IntentWorker`. | Добавить `WireProtocol::rejectRequest()`: при синтаксически валидных корреляционных заголовках (`operation_id`, `digest`, `traceparent`, `signature`) сервер подписывает `4xx` своим ключом с domain separator `v1-response` и `outcome=not_applied`. В `IntentWorker`/`RemoteCustodyEffectStore`: подписанный `NotApplied` с `retryable=false` (`400/401/403/404/422`) немедленно переводит интент в `DeadLetter`/`failureStatus`; неподписанный `502`/MITM остаётся `Unknown` → `Uncertain`. | `SignedWireRejectionTest`: отправка `duplicate_json_key` / `invalid_route` / плохой клиентский `kid` → клиент получает подписанный `NotApplied (retryable: false)` и переводит intent в `DeadLetter` за 1 попытку; поддельный unsigned `400` от прокси → `Unknown (502, retryable: true)` → `Uncertain`. |
| **2** | **P1** | [`WireProtocol.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L39-L133), [`WireSignatureVerifier.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireSignatureVerifier.php#L9-L40) | `WireContext::$nonce` проверяется только по окну `±30s`; read-операции (`mutation === false`) не идут в `WireCommandStore` и допускают неограниченный replay за 60 с. | Ввести `NonceReplayStoreInterface`, `RedisNonceReplayStore` (`SET wire:nonce:v1:{local}:{issuer}:{nonce} 1 PX 65000 NX`) и `InMemoryRingNonceStore`. Проверять `claimOnce()` **строго после** криптографической проверки HMAC (защита от флуда Redis). При отказе Redis — fail-closed `503 replay_guard_unavailable (retryable: true)` (`S11`). | `ReadNonceReplayProtectionTest`: повтор того же подписанного read-запроса → подписанный `409 replay_detected (retryable: false)`; падение Redis → `503 replay_guard_unavailable (retryable: true)`; запрос с битой подписью не пишет ключ в Redis. |
| **3** | **P1** | [`CurlWireTransport.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/CurlWireTransport.php#L30-L90), [`WireProtocol.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L74-L132) | Нет `CURLOPT_NOSIGNAL => true` (ложные `CURLE_OPERATION_TIMEDOUT` при `< 1000ms` на libcurl без c-ares); `CURLOPT_POSTFIELDS` безусловно шлётся на `GET`/`HEAD` (нарушение RFC 9110 §9.3.1). | Выставить `CURLOPT_NOSIGNAL => true`; для `GET` использовать `CURLOPT_HTTPGET => true` (для `HEAD` — `CURLOPT_NOBODY => true`) с запретом непустого тела. В `WireProtocol` для `GET`/`HEAD`: HTTP-тело пустое `''`, канонический дайджест `JcsDigest::ofCanonical('{}')`, без заголовка `Content-Type`. | `CurlWireTransportMethodAndSignalTest`: `GET` с телом бросает `LogicException`; bodyless `GET` проходит сквозной round-trip `request() -> verifyRequest()` без `CURLOPT_POSTFIELDS` и с `CURLOPT_NOSIGNAL=true`. |
| **4** | **P2** | [`JcsCanonicalizer.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Jcs/JcsCanonicalizer.php#L42-L84) → перенос в `packages/kernel/src/Json/JcsCanonicalizer.php` | `ini_set('serialize_precision', '-1')` мутирует глобальный INI-параметр PHP и несовместим с `disable_functions=ini_set` в FPM prod. | Переписать `formatEcmaNumber(float)` на чистый PHP 8.6 + `Brick\Math\BigInteger` (алгоритм **Dragon4** с IEEE-754 binary64 round-to-even и точным форматированием ECMA-262 §6.1.6.1.20 / RFC 8785 §3.2.2.3, `0` вызовов `ini_set()`). | `JcsDragon4Rfc8785VectorTest`: прогон всех официальных RFC 8785 векторов чисел (`1e-6`, `1e-7`, `1e20`, `1e21`, `-0.0`, субнормальные, `PHP_FLOAT_MAX`, `NaN`/`INF` → `JsonException`) при `serialize_precision=14` и запрете `ini_set`. |

#### Контур B — `packages/kernel`, `packages/runtime` и `OrgScopeFacility` (Баги #5–#13)

**Сокращение RTT на корневую Wire/Tenant транзакцию (−60% сетевых RTT: с `6–8` до `2–3`):**
1. `ConnectionHygiene::resetAll()`: `2 → 1` RTT (в PG 19 `DISCARD ALL` уже вызывает `UnlockAllSessions()`, убран лишний `pg_advisory_unlock_all()`).
2. `PostgresIdentity::verifyOnce(PDO)`: `1 → 0` RTT на каждую транзакцию (кэш в `WeakMap<PDO, string>` на жизнь хэндла).
3. `TenantSqlGuard::warmUpIfIdle()`: до `N → 0` RTT внутри TX (`1` batch-запрос `pg_class`/`pg_attribute` через `unnest()` до `BEGIN`).
4. `WireKernel::pinTimeout()` удалён: `statement_timeout` уходит в `ScopeContext::withStatementTimeoutMs()` внутри единого 1-RTT CTE (`TenantContextStatement`).
5. `SELECT pg_backend_pid()` перед `COMMIT` (+2 на savepoint) заменён 0-RTT проверкой идентичности `PDO` (`spl_object_id`) + `inTransaction()` + `depth` + кросс-транзакционной сверкой `knownBackendPid` из CTE следующего TX (`strictPidProbeOnCommit` сохранён как опция).

| # | Sev | Пакет и точные файлы | Корневая причина бага | Инженерное исправление | Обязательный негативный регрессионный тест |
|---:|:---:|---|---|---|---|
| **5** | **P0** | [`StateMachineSqlGuard.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/StateMachineSqlGuard.php#L16-L238) | `$entityType` не проверяется — активный `StateMachine::fire()` для сделок открывает raw `UPDATE` колонки `status` в любой чужой таблице; `leave()` игнорирует `$gucName`; `private static` стеки ломают изоляцию инстансов. | Заменить `static` на экземплярный `WeakMap<ConnectionInterface, list<Frame>>` (регистрируется singleton в DI). Обязать передачу явного `non-empty-list<string> $allowedTables` (запрет `'*'`). `assertAnalysisAllowed()` разрешает мутацию **только** для таблицы, авторизованной верхним фреймом. `leave()` проверяет точное совпадение `$gucName` и `$expectedToken` (`hash_equals`). | `StateMachineCrossTableBypassTest`: внутри `runGuarded('deal', ['sales.crm_deals'], ...)` попытка `UPDATE tasks.tsk_tasks SET status = 'done'` бросает `DirectStateMutationException`; вызов `leave()` с чужим `$gucName` бросает исключение. |
| **6** | **P0** | [`StateMachine.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/StateMachine/StateMachine.php#L78-L118) | `is_callable([$entity, $method])` возвращает `true` для любого метода Eloquent-модели из-за `__call()`; `get_object_vars()` не видит magic-свойства `__get()`. | Заменить `is_callable` на `method_exists` + `ReflectionMethod` (`isPublic && !isStatic && requiredParams === 0`), затем `get_object_vars`, затем `isset($entity->{$prop})` + нормализация `BackedEnum` (строго 0 импортов `Illuminate\Database\Eloquent\*` в `kernel`). | `StateMachineMagicObjectExtractTest`: объект с `__call()` (кидающим `BadMethodCallException`) и `__isset`/`__get` для `status` (вкл. `BackedEnum`) корректно извлекает статус без вызова `__call()`. |
| **7** | **P0** | [`SqlGuardChain.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlGuardChain.php#L21-L61) | Передача `$this->stateTables[$conn] ?? []` затирает `DEFAULT_PROTECTED_TABLES = ['*' => ['status', 'stage_id', 'state']]` → по умолчанию защищено 0 таблиц; повторная токенизация каждого SQL (`SqlTokens` + `SqlMutationColumns`). | Объединять `DEFAULT_PROTECTED_TABLES` с per-connection регистрациями (`effectiveProtectedTables()`); перевести цепочку на **однопроходный** `FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer::analyze($sql)` (`SqlTableReference` + `SqlColumnMutation` + CTE-исключение, запрет `U&"..."`). | `SqlGuardChainDefaultProtectionTest`: на чистом соединении без `protectState()` raw `UPDATE t SET status = 'x'` блокируется `DirectStateMutationException`; SQL токенизируется ровно 1 раз. |
| **8** | **P0** | [`ContextRequestBoundaryMiddleware.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php#L23-L104), [`RecoveryGenerationFence.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/RecoveryGenerationFence.php#L34-L37) | Возвращает пустой dummy `Response 200` и откладывает `$next($request)` до `Response::send()` — ломает CORS, OTel, `TestResponse`; ошибки отдаются не в RFC 9457 (`{"code":"..."}`). | Синхронное выполнение через нативный `Tenant\Laravel\Http\ContextRequestBoundary::handle($request, $pipeline)`; все ошибки (`ContextDenied`, `ScopeRequired`, `BindingMismatch`, `StaleIncarnation`, `StaleRoute`, `RecoveryGenerationFence`, `TenantFailure`) отдаются как RFC 9457 `application/problem+json` с `trace_id`, `error_code`, `retryable`. Потоковые загрузки отцепляются от фрейма (`X-Accel-Redirect` / presigned S3 — `S04`). | `ContextRequestBoundarySyncPipelineTest`: внешний middleware видит реальный статус `422`/`201` и заголовки до `send()`; отказ контекста отдаёт `Content-Type: application/problem+json` с RFC 9457 полями; попытка вернуть `StreamedResponse` внутри фрейма отклоняется `500`. |
| **9** | **P1** | [`TenantSqlTransaction.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantSqlTransaction.php#L84-L255), [`TenantTransactionRunner.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantTransactionRunner.php), [`WireKernel.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L92-L189), [`SafeTenantRuntime.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SafeTenantRuntime.php#L23-L39), [`PostgresIdentity.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/PostgresIdentity.php), [`ConnectionHygiene.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ConnectionHygiene.php#L49-L72) | `finally { unset($frames[$db]); }` стирает флаг `poisoned`, позволяя переиспользовать отравленный `PDO`; дубль `TenantTransactionRunner`; 3–4 лишних RTT на каждую транзакцию. | Вынести состояние отравления в `WeakMap<PDO, array{knownBackendPid: ?int, poisoned: bool}>`, переживающее `finally` и снимаемое **только** после успешного `ConnectionHygiene::resetAll()` (`DISCARD ALL`). Слить `TenantTransactionRunner` в `TenantSqlTransaction::run(..., customInitializer:)`; внедрить `PostgresIdentity::verifyOnce()` и `ScopeContext::withStatementTimeoutMs()`. | `PoisonedPdoSurvivesFinallyTest`: после `TenantConnectionLostException` следующая `TenantSqlTransaction::run()` на том же `PDO` немедленно падает с `TenantConnectionLostException` до успешного `ConnectionHygiene::resetAll()`. |
| **10** | **P1** | [`TenantSqlGuard.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/TenantSqlGuard.php#L44-L114) | Плоский `in_array($table, $tokens)` даёт ложные срабатывания на колонки/алиасы/CTE и путает одноимённые таблицы в разных схемах; cache miss в `assertAllowed()` на оборванной TX затирает `SQLSTATE 25P02` исключением `LogicException`. | Принимать `SqlStatementAnalysis` (только `FROM/JOIN/INTO/UPDATE/DELETE/MERGE/TRUNCATE/LOCK/COPY` с учётом схемы и `search_path`). Добавить `warmUpIfIdle()` (batch `unnest()` до `BEGIN`). В `assertAllowed()` явно пробрасывать `SQLSTATE 25P02` без маскировки. | `TenantSqlGuardAbortedTxAndSchemaTest`: колонка `deals` в `SELECT deals FROM other_table` не триггерит гард; запрос к `schema_b.items` не путается с `schema_a.items`; на aborted TX (`25P02`) при cache miss вылетает `PDOException(25P02)`, а не `LogicException`. |
| **11** | **P1** | [`ScopeContext.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Scope/ScopeContext.php#L116-L184) | `visibleScopeIds` дедуплицируется, но не сортируется → вложенная TX с `['b','a']` внутри `['a','b']` падает с `TenantContextSwitchException`. | Вызывать `sort($normalizedVisible, SORT_STRING)` в конструкторе `ScopeContext` (аналогично `ksort` для `extensionGucs`). | `ScopeContextVisibleOrderNestedTxTest`: вложенная `TenantSqlTransaction::run()` с переставленным `visibleScopeIds` успешно открывает savepoint без `TenantContextSwitchException`. |
| **12** | **P1** | [`OrgScopeFacility.php`](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/OrgScopeFacility.php#L40-L124) → `packages/runtime/src/Tenancy/{ScopeFacility,ActiveScopeFrame}.php` | `final readonly class OrgScopeFacility` присваивает неинициализированные `readonly`-свойства в `prepare()` → фатальный `Error: Cannot modify readonly property` при повторном входе в рамках FPM-воркера. | Создать stateless реентерабельный `FlexChassis\Runtime\Tenancy\ScopeFacility` и иммутабельный VO `ActiveScopeFrame`: все данные кадра хранятся строго в `FrameState` (`$state->put('previous'|'current', ...)`), `0` мутаций свойств `$this`. `OrgScopeFacility` остаётся тонкой фабрикой; `FlexCrmTenantSqlTransaction` читает `ActiveScopeFrame`. | `ScopeFacilityReentrancyTest`: два последовательных и вложенный вызов `prepare -> activate -> restore -> verify` на одном инстансе `ScopeFacility` проходят без `Error` и с полным восстановлением предыдущего кадра. |
| **13** | **P2** | [`ProgressHeartbeat.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ProgressHeartbeat.php#L14-L33), [`TenantBindingAdapter.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantBindingAdapter.php#L84-L181), [`IntentWorker.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L209), [`MigrationDownGuard.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php#L137), [`TestResourceGuard.php`](file:///home/vostrikov/projects/flexcrm/packages/testing/src/TestResourceGuard.php#L36-L41) | Wall-clock `time()`/`filemtime()` ломается при NTP-скачке (`S03`); жёсткий `array_diff_key($pdoOptions)` отвергает `PDO::ATTR_TIMEOUT`/`ATTR_ERRMODE`; `IntentWorker` проверяет TTL по PHP-часам; `===`/`!==` вместо `hash_equals()` для подтверждений. | `ProgressHeartbeat` перевести на `hrtime(true)` + Linux `/proc/sys/kernel/random/boot_id` + atomic `rename()`. В `TenantBindingAdapter`: allowlist безопасных PDO-опций + сверка `expires_at` с PG `clock_timestamp()`. В `claim_intents_v1()`: вычислять `is_expired` по PG `clock_timestamp()`. В `MigrationDownGuard` и `TestResourceGuard`: строго `hash_equals()`. | `MonotonicHeartbeatAndClockSkewTest`: сдвиг wall-clock не роняет `ProgressHeartbeat::isFresh()`; `PDO::ATTR_TIMEOUT => 5` проходит `TenantBindingAdapter`, а `PDO::ATTR_PERSISTENT => true` отвергается `BindingMismatch`; истёкший по PG-часам intent уходит в `expired_stale`. |

#### Контур C — `packages/outbox` (Баги #14–#19) и модульная декомпозиция `integration_schema_installer.php`

Монолитный 2 086-строчный не-PSR-4 скрипт [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php) разбивается на 6 чистых PSR-4 классов под `FlexChassis\Outbox\Schema\`: `OutboxSchemaConfig`, `OutboxRoleMap`, `SchemaDdlBuilder`, `RoutineDdlBuilder` (унифицированный `snake_case_v1` + 1-релизные deprecated-алиасы), `GrantDdlBuilder`, `PartitionMaintainer`.

| # | Sev | Пакет и точные файлы | Корневая причина бага | Инженерное исправление | Обязательный негативный регрессионный тест |
|---:|:---:|---|---|---|---|
| **14** | **P0** | [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1073-L1317) (`release_delivery_v1`, `claim_deliveries_v1`) | Перевод доставки в `dead_letter` по `out_of_order_timeout` (в `release_delivery_v1`) и по `attempts >= 12` (в `claim_deliveries_v1`) оставляет родительский `events.published_at = NULL` → `ReconciliationSweeper` навечно возвращает аккаунт в Dirty-Set. | В обоих PL/pgSQL-функциях при переходе в `dead_letter` выполнять `UPDATE integration.events SET published_at = COALESCE(published_at, v_now)` если `NOT EXISTS` оставшихся `pending`/`leased` доставок для `(event_created_at, event_id)`. | `OutOfOrderDlqClosesParentEventTest`: после достижения `max_deferrals` (и после `attempts >= 12` sweep) `events.published_at IS NOT NULL`, и `ReconciliationSweeper` не возвращает аккаунт в Dirty-Set. |
| **15** | **P0** | [`Service.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Service.php#L44-L53), [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1394-L2012) | `/ready` вызывает `integration.consumer_diagnostics_v1()` под HTTP-ролью `*_runtime`, но `GRANT EXECUTE` был только у `*_worker`/`operator` → `42501` → `/ready` всегда отдаёт `503`. | Объявить `consumer_diagnostics_v1()` как `LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, "integration", pg_temp SET statement_timeout = '2s'`; в `GrantDdlBuilder` выдавать `GRANT EXECUTE` всем `readinessRoles` (`*_runtime`, `*_worker`, `operator`). | `ReadyEndpointRuntimeRoleTest`: запрос `/ready` под непривилегированной ролью `*_runtime` возвращает `200 OK` без `42501` и с `0` PII в payload. |
| **16** | **P0** | [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1730-L1773) (`transition_intent_v1`) | `transition_intent_v1()` не проверяет `lease_expires_at > pg_catalog.clock_timestamp()`, позволяя зависшему воркеру коммитить просроченный переход; `COALESCE(p_error_redacted, '')` заменяет `NULL` на `''`. | Применить lock-then-clock CTE: сначала `SELECT ... FOR UPDATE`, затем `UPDATE ... WHERE li.lease_expires_at IS NOT NULL AND li.lease_expires_at > pg_catalog.clock_timestamp()`; сохранять `NULL` для `last_error_redacted` если `p_error_redacted IS NULL`. | `ExpiredIntentLeaseTransitionRejectedTest`: воркер с истёкшей лизой получает `false` от `transition_intent_v1()` даже до запуска `expire_submitting_intents_v1()`. |
| **17** | **P1** | [`FencedConsumer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L84-L298) | В `consumeBatch()` передаётся `$workerLease` (`null` при авто-захвате) вместо `$lease`; `claimBatch()` автозахватывает лизу без освобождения; `$db->transactionLevel()` пропускает сырые `PDO::beginTransaction()`. | Передавать `$lease` во все `releaseDelivery`/`failDelivery`/`ackDelivery`; сделать `WorkerLease $workerLease` обязательным в `claimBatch()`; проверять `TransactionState::isOpen($db)` вместо `$db->transactionLevel()`; освобождать автозахваченную лизу в `finally`. | `FencedConsumerAutoLeaseAndRawPdoTxTest`: автозахваченная лиза корректно передаётся в `ackDelivery` и освобождается в `finally`; хэндлер, оставивший сырую `PDO::beginTransaction()`, бросает `RuntimePoisonedException`. |
| **18** | **P1** | [`FaultIsolatedWorkerLoop.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php#L85-L94), [`PartitionMaintainer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L435-L476) | `requeueTail()`/`complete()` вне `try/catch` — обрыв Redis после успешной БД-работы роняет воркер и/или карантинит здорового тенанта; `detachPartitionConcurrently()` не сбрасывает сессионные `lock_timeout`/`statement_timeout` в `finally`. | Обернуть `requeueTail()`/`complete()` в `try/catch`: при ошибке Redis **не** карантинить тенанта, вызвать `onSettlementError` и выйти с `EX_TEMPFAIL` (75) — лиза истечёт сама за 30 с. В `PartitionMaintainer::detachPartitionConcurrently()` сохранять предыдущие `lock_timeout`/`statement_timeout` и восстанавливать их в `finally`. | `WorkerLoopRedisSettlementFaultTest` + `PartitionDetachTimeoutRestoreTest`: падение Redis на `complete()` не отправляет тенанта в quarantine; после `detachPartitionConcurrently()` (успешного или упавшего) `lock_timeout` соединения восстановлен. |
| **19** | **P1** | [`DeliverySettlement.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/DeliverySettlement.php#L179), [`IntentWorker.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L274), [`ReconciliationSweeper.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/ReconciliationSweeper.php#L138), [`PhpRedisDirtySetClient.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php#L130-L144), [`RedisDirtySetCoordinator.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L26-L81) | Сырой `$error->getMessage()` (SQL-биндинги, PII, Bearer-токены) пишется в БД; `EVAL` вместо `EVALSHA`; `CLAIM_LUA_SCRIPT` всегда сканирует с `offset = 0` до `maxScan = 512` → бесконечное голодание аккаунта №513+ при карантине/inflight. | Ввести `FlexChassis\Outbox\Support\ErrorRedactor::redact()` (срез `(Connection:`/`(SQL:`, маскировка токенов/creds/email/телефонов/hex/литералов, `<= 512` байт). Перевести `evalLua()` на `EVALSHA` с `NOSCRIPT -> SCRIPT LOAD`. Ввести единый `DirtySetKeySchema` + rotating cursor `outbox:claim:cursor:{shard}` и lazy-прунинг карантинных элементов из `dirty` в `CLAIM_LUA_SCRIPT`. | `ErrorRedactorNoPiiLeakTest` + `DirtySetFairCursorOver512Test`: `QueryException` с email/Bearer не утекает в `last_error_detail`; при 600 карантинных аккаунтах в шарде аккаунт №601 забирается за `<= 2` итерации claim. |

### 1.3. Ликвидация всех 7 утечек нейтральности `S17`, ремонт `in-tx-allowlist` и `packages/testing` (`S09`/`S18`)

| ID | Затронутые файлы в `packages/*` | Запрещённые продуктовые литералы | Целевой нейтральный контракт / конфиг |
|---|---|---|---|
| **S17-1** | [`WireContext.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireContext.php#L17-L89), [`WireKernel.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L204), [`WireCommandStore.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireCommandStore.php#L163) | `companyId`, `companyMode`, `'company_id'`, `'company_mode'` | Переименовать свойства `WireContext` в `$scopeId` / `ScopeMode $scopeMode`; параметризовать JSON-клеймы в `WireHeaderConfig` (`$scopeIdClaim = 'scope_id'`, `$scopeModeClaim = 'scope_mode'`). FlexCRM задаёт их в `config/wire.php`. |
| **S17-2** | [`WireHeaderConfig.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireHeaderConfig.php#L15-L16) | `['central','crm','files','comms','ai']`, `'central'` | Удалить дефолты `$cells` и `$controlPlaneCell` — сделать оба параметра обязательными (`non-empty-list<string>`), передаваемыми из хоста. |
| **S17-3** | [`FencedConsumer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L315), [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L179-L1028) | `company_id`, `p_company_id`, `'company', 'department', 'vertical'` | Ввести `OutboxSchemaConfig(schema: 'integration', scopeColumn: 'scope_id', allowedOriginScopeTypes: ['control_plane', 'account', 'scope', 'entity'])`; передавать `$scopeColumn` в `FencedConsumer` и DDL/PLpgSQL-билдеры. |
| **S17-4** | [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L35-L46) | 10 хардкодных ролей `cp_*`, `crm_core_*`, `office_files_*`, `comms_social_*`, `ai_gateway_*` | Удалить `DEFAULT_ROLE_TO_CELL_MAP`; ввести обязательный `OutboxRoleMap` (пустая карта → `InvalidArgumentException`). |
| **S17-5** | [`TenantRefBridge.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantRefBridge.php#L11-L35) | `$vaulterHostUuid`, `toVaulterHostUuid()`, `file custody` | Переименовать в `$hostUuid` и `toHostUuid()`; делегировать проверку в `FlexChassis\Kernel\Identifiers\UuidV7::isValid()`. |
| **S17-6** | [`RemoteCustodyEffectStore.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L189-L190), [`CustodyEffectRepository.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/CustodyEffectRepository.php#L203), `integration_schema_installer.php:380,1890` | `'mark_recorded'`, `'archive_pending'`, `'archive_completed'`, `'archive_failed'` | Ввести `CustodyStateMap` с нейтральными дефолтами (`pending`, `submitting`, `uncertain`, `completed`, `failed`); передавать его в хранилища и DDL/PLpgSQL-билдеры. |
| **S17-7** | [`RuntimeServiceProvider.php`](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/RuntimeServiceProvider.php#L21-L23), [`EpochFenceReaderInterface.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/EpochFenceReaderInterface.php#L13-L14) | `'packman.schema.auto_load_migrations'`, `access.verify_epoch_fence_v1`, `access.acc_epoch_fence` | **7a:** В `RuntimeServiceProvider` заменить хардкод на конфиг `runtime.pinned_config_false` (плюс обязательный `cache.serializable_classes => false`); FlexCRM передаёт `['packman.schema.auto_load_migrations']`. **7b:** Очистить PHPDoc `EpochFenceReaderInterface`. |

**Сопутствующая закалка `kernel` и `testing`:**
- **Единый `ChassisProductLiteralTest` (`packages/kernel/tests/`):** схлопывает 4 разрозненных дубля, сканирует все `packages/*/{src,database}/**/*.{php,sql}` на продуктовые литералы, `Illuminate\Database\Eloquent`, `PDO::PGSQL_*`, сырой `curl_init`, `CURL_LOCK_DATA_COOKIE` и `pg_(try_)?advisory_lock(`.
- **Ремонт [`in-tx-allowlist.schema.json`](file:///home/vostrikov/projects/flexcrm/architecture/schemas/in-tx-allowlist.schema.json) и [`LocalPortTransactionGuard.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/LocalPortTransactionGuard.php):** разрешить поля `signature` (`^[0-9a-f]{64}$`) и `oneOf: [method, methods]` в схеме, заполнить `method`/`methods` в [`in-tx-allowlist.json`](file:///home/vostrikov/projects/flexcrm/architecture/manifests/in-tx-allowlist.json) и заменить самописный `canonicalJson()` на `FlexChassis\Kernel\Json\JcsCanonicalizer::canonicalizeValue()` (RFC 8785 UTF-16BE).
- **Консолидация дублей шасси:**
  - `SqlStatementAnalyzer` (`packages/kernel/src/Database/Sql/`) заменяет `SqlTokens.php` и `SqlMutationColumns.php`;
  - `FlexChassis\Kernel\Json\{JcsCanonicalizer,StreamingJsonLexer,JcsDigest}` — единый владелец JCS;
  - `FlexChassis\Kernel\Identifiers\UuidV7` (RFC 9562 с монотоническим 12-битным `rand_a`) заменяет 3 дубля в `wire`, `runtime`, `outbox`;
  - `DirtySetKeySchema` устраняет копипасту ключей в `RedisDirtySetCoordinator` и `TenantQuarantinePolicy`;
  - `MigrationDownGuardConfig` унифицирует проверку `MigrationDownGuard`.
- **`packages/testing` (`S09` + `S18`):**
  - В [`GuardedPostgresProvisioner.php`](file:///home/vostrikov/projects/flexcrm/packages/testing/src/GuardedPostgresProvisioner.php#L158-L190) удалить запрещённый `S09` сессионный `pg_advisory_lock(hashtextextended(?, 0))` → заменить на `flock(LOCK_EX)` в приватном каталоге `0700` с проверкой UID владельца (для многонодового CI — строковая таблица лиз `public.test_provisioner_leases` в короткой TX, 0 `pg_advisory_lock`).
  - В [`TenantTxIsolationOrderLivePgTest.php`](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php#L33-L52) удалить `markTestSkipped()` (`S18`) и перевести на `GuardedPostgresProvisioner` + `self::fail()` при отсутствии live PG-конфигурации.

### 1.4. Нативное подключение через Composer Path Repositories и ликвидация `packages/kernel/vendor/` (`ADR-N05`)

1. **Единые требования PHP `^8.6` и полные манифесты во всех 6 пакетах (`packages/{kernel,wire,outbox,runtime,testing,sdk}/composer.json`):**
   - `packages/kernel`: `brick/math ^1.0`, `illuminate/database ^13.0`, `ext-{hash,json,mbstring,pdo}`;
   - `packages/wire`: `axiomasoft/flex-kernel ^1.0`, `illuminate/database ^13.0`, `ext-{curl,hash,json,mbstring,pdo}`;
   - `packages/outbox`: **удалить неиспользуемый `psr/clock`**, оставить `flex-{kernel,wire} ^1.0`, `illuminate/database ^13.0`, `ext-{hash,json,pdo,redis}`;
   - `packages/runtime`: **добавить недостающие `axiomasoft/tenant ^1.0`, `axiomasoft/tenant-laravel ^1.0`**, `flex-{kernel,wire,outbox} ^1.0`, `laravel/framework ^13.44`;
   - `packages/testing`: `flex-{kernel,runtime} ^1.0`, `laravel/framework ^13.44`, `phpunit/phpunit ^12.0 || ^13.0`;
   - `packages/sdk`: `axiomasoft/flex-sdk` (`FlexCrm\Sdk\`), строго `0` I/O-зависимостей (`0` `laravel/framework`, `0` PDO/Redis/HTTP).
2. **Подключение во всех 6 `apps/{central,crm,files,messenger,feed,ai}/composer.json`:**
   - Явные `path`-репозитории для `../../packages/*` и разрешённых `../../modules/<cell>/*` (через `tools/bin/sync-vendor-repos`, без wildcard `../../.private-vendor/*/*` и без `wikimedia/composer-merge-plugin`):
     ```json
     {
       "require": {
         "php": "^8.6",
         "axiomasoft/flex-kernel": "1.0.0",
         "axiomasoft/flex-wire": "1.0.0",
         "axiomasoft/flex-outbox": "1.0.0",
         "axiomasoft/flex-runtime": "1.0.0",
         "axiomasoft/flex-sdk": "1.0.0"
       },
       "require-dev": {
         "axiomasoft/flex-testing": "1.0.0"
       },
       "repositories": [
         {
           "type": "path",
           "url": "../../packages/*",
           "options": {
             "symlink": true,
             "reference": "config",
             "versions": {
               "axiomasoft/flex-kernel": "1.0.0",
               "axiomasoft/flex-wire": "1.0.0",
               "axiomasoft/flex-outbox": "1.0.0",
               "axiomasoft/flex-runtime": "1.0.0",
               "axiomasoft/flex-testing": "1.0.0",
               "axiomasoft/flex-sdk": "1.0.0"
             }
           }
         }
       ]
     }
     ```
3. **Полная ликвидация `packages/kernel/vendor/` и ручных `spl_autoload_register`:**
   - Автономный `tools/composer.json` + `tools/composer.lock` (`config.platform.php = "8.6.0"`, `allow-plugins: false`) держит PHPStan `2.3.7`, Larastan `^3.13`, Deptrac `^3.0`, ShipMonk `^1.8.4`, Rector `^2.8`, PHPUnit/ParaTest, Opis JSON Schema `^2.6` (при запрете `laravel/framework` в корневом [`composer.json`](file:///home/vostrikov/projects/flexcrm/composer.json)).
   - Заменить все 4 ссылки на `packages/kernel/vendor/bin/phpunit` в [`Makefile`](file:///home/vostrikov/projects/flexcrm/Makefile#L6-L7), [`compose.scenarios.yaml`](file:///home/vostrikov/projects/flexcrm/compose.scenarios.yaml#L33), [`tools/bin/suite`](file:///home/vostrikov/projects/flexcrm/tools/bin/suite#L89) и `packages/{wire,outbox}/tests/bootstrap.php` на `tools/vendor/bin/*` / `vendor/autoload.php`.
   - Удалить `packages/runtime/src/bootstrap.php`, все 25 его `require_once`, все ручные `spl_autoload_register` в `apps/{central,crm,files}/bootstrap/providers.php` (закреплено PHPStan-правилом `NoDirectSplAutoloadRule`), удалить нетрекаемый `packages/kernel/vendor/`, добавить `packages/*/vendor/` в `.gitignore` и проверку `test ! -d packages/kernel/vendor` в шаг `01` `tools/bin/gate`.

---

## 2. Завершение сплита `comms` → `messenger` + `feed` (14 точек рассинхрона, 33 роли PG 19, `SocKit` без `Chatom`, `cells.json`)

### 2.1. Целевая топология 6 макро-клеток и канон владения (`ADR-N07`, `ADR-N08`)

Финальная топология закреплена Конституцией [`DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md): **6 физически изолированных макро-клеток (`central`, `crm`, `files`, `messenger`, `feed`, `ai`)** с **0** общих PG-ролей, схем, секретов, Redis-префиксов, очередей и контейнеров.

В строгом соответствии с `ADR-N08` (`DECISIONS.md` §1) 4 плоских модуля нормализуются в двухуровневую структуру **`modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}`** с PSR-4 `FlexCrm\Modules\<Module>\` и Composer `flexcrm/mod-<slug>`:

| Подсистема | Клетка (`apps/*`) | Канонический путь модуля (`ADR-N08`) | Composer | PG 19 схемы (владение 1:1) | PG 19 роли (10 из 33) | Внешний движок (`.private-vendor`) |
|---|---|---|---|---|---|---|
| **Messenger** (`Chatom`, `EntityDiscussions`, `Omnichannel`, `Reverb`) | `apps/messenger` | `modules/messenger/Messenger/` | `flexcrm/mod-messenger` | `messenger` *(бывш. `comms`)* | `messenger_{owner,migrator,maintenance,runtime,worker}` | 4 пакета `axiomasoft/chatom*` (единственный владелец) |
| **Notifications** (`ntf_*`, inbox, digest, Reverb intents) | `apps/messenger` | `modules/messenger/Notifications/` | `flexcrm/mod-notifications` | `notifications` *(вынесена из `audit`)* | `messenger_{owner,migrator,maintenance,runtime,worker}` | — |
| **Feed** (корпоративная лента, объявления, опросы, activity stream) | `apps/feed` | `modules/feed/Feed/` | `flexcrm/mod-feed` | `feed` *(бывш. `social`)* | `feed_{owner,migrator,maintenance,runtime,worker}` | `axiomasoft/sockit*` (**0 `chatom*`!**) |
| **Audit** (WORM `sys_audit_log`, Merkle Ed25519 + **Outbound Webhooks** + **152-ФЗ Erasure Orchestrator**) | `apps/feed` | `modules/feed/Audit/` | `flexcrm/mod-audit` | `audit` *(очищена от `ntf_*`, вмещает `webhook_*` и `sys_erasure_*`)* + `integration` (owner `feed_owner`) | `feed_{owner,migrator,maintenance,runtime,worker}` | — |

```mermaid
flowchart LR
    subgraph MSG["Cell: messenger (roles: messenger_*, Redis: messenger_, /run/secrets/messenger)"]
        M_MOD["modules/messenger/Messenger\n(Chatom 3 spaces, Omnichannel, Reverb :8081)"]
        N_MOD["modules/messenger/Notifications\n(ntf_*, ntf_group_members_ref)"]
        M_DB[("Schemas: messenger, notifications\nsearch_path: messenger,notifications,integration,ext,pg_temp")]
    end

    subgraph FEED["Cell: feed (roles: feed_*, Redis: feed_, /run/secrets/feed)"]
        F_MOD["modules/feed/Feed\n(Pure SocKit, FeedPolls, 0 Chatom)"]
        A_MOD["modules/feed/Audit\n(WORM + Merkle + Outbound Webhooks + 152-FZ Erasure)"]
        F_DB[("Schemas: feed, audit, integration\nsearch_path: feed,audit,integration,ext,pg_temp")]
    end

    F_MOD -- "Wire RPC: messenger.notifications.dispatch_batch\n(<=50 recipients/batch, 0 SQL in feed.*)" --> N_MOD
    A_MOD -- "Wire RPC: messenger.erasure.{purge_subject,get_status}" --> M_MOD
    A_MOD -- "Intra-cell contract: FeedSubjectErasure" --> F_MOD
    A_MOD -- "Wire RPC: files.nodes.{request_erasure,get_erasure_status}\nai.knowkit.purge_subject\nai.proxyma.deliver_webhook" --> EXT["Cells: files, ai, crm"]
```

### 2.2. Закрытие всех 14 точек рассинхрона сплита `comms` → `messenger` + `feed`

| # | Артефакты на `HEAD` | Фактический дефект | Обязательное действие устранения |
|---:|---|---|---|
| **1** | [`apps/comms/`](file:///home/vostrikov/projects/flexcrm/apps/comms) | Брошенная директория старой клетки (`storage/runs/.../laravel.log`). | `rm -rf apps/comms`; добавить CI-проверку: множество `apps/*` строго равно `cells.json[].id`. |
| **2** | [`modules/messenger/composer.json`](file:///home/vostrikov/projects/flexcrm/modules/messenger/composer.json), [`apps/messenger/composer.json`](file:///home/vostrikov/projects/flexcrm/apps/messenger/composer.json), `Presentation/Http/Erasure/`, `SignedCommsEntitlements.php` | Конфликт имени `flexcrm/messenger`; инвертированный PSR-4 `Audit\*\Webhooks` внутри `messenger`; 2 Messenger middleware в папке `Erasure/`; общий верификатор тарифа в `messenger/Webhooks`. | Нормализовать в `modules/messenger/Messenger` (`flexcrm/mod-messenger`); перенести 23 файла `Webhooks` в `modules/feed/Audit/src/*/Webhooks`; переместить `RequireMessengerTariff` и `RequireOmnichannelWebhookEntitlement` в `Presentation/Http/Middleware/`; извлечь `FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate` в `packages/runtime`; очистить `apps/messenger/composer.json` от всех `FlexCrm\Modules\Audit\*`. |
| **3** | [`modules/feed/composer.json`](file:///home/vostrikov/projects/flexcrm/modules/feed/composer.json), [`apps/feed/composer.json`](file:///home/vostrikov/projects/flexcrm/apps/feed/composer.json), [`apps/feed/bootstrap/providers.php`](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/providers.php), `apps/feed/config/{chatom,broadcasting}.php` | `apps/feed` требует 4 пакета `axiomasoft/chatom*`, маппит `Messenger\*\Erasure`, грузит `Chatom*ServiceProvider`, `MessengerAccess` и 2 дубля `CompanyFeedServiceProvider`, тянет `modules/messenger/config/chatom.php` и `reverb-state.php`. | Нормализовать в `modules/feed/Feed` (`flexcrm/mod-feed`); удалить все 4 пакета `axiomasoft/chatom*` из `require` и `repositories`; удалить `apps/feed/config/chatom.php`, `ChatomFeedStore.php` и дубль `CompanyFeedServiceProvider`; перенести 21 файл `Erasure` в `modules/feed/Audit/src/*/Erasure` (смена namespace `Messenger\*\Erasure` → `Audit\*\Erasure`); перевести `CompanyFeedStore` на чистый `SocKitPostStore` (см. §2.3). |
| **4** | [`architecture/manifests/modules.json`](file:///home/vostrikov/projects/flexcrm/architecture/manifests/modules.json), `tools/deptrac/modules-{messenger,feed}.yaml` | Кросс-клеточные циклы `Notifications → Audit`, `Messenger → Audit`, `Feed → Messenger, Notifications`; костыль `namespace_aliases`; regex-исключения в Deptrac. | Чистый intra-cell DAG: `Notifications(messenger): []`, `Messenger(messenger): [Notifications]`, `Feed(feed): []`, `Audit(feed): [Feed]`; удалить `namespace_aliases` из `modules.json` и `modules.schema.json`; вычистить все исключения из Deptrac. |
| **5** | [`NatsJetStreamEventPublisher.php`](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Transport/NatsJetStreamEventPublisher.php), [`PostgresOutboxEventPublisher.php`](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Transport/PostgresOutboxEventPublisher.php), [`PgFeedEvents.php`](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Repositories/PgFeedEvents.php) | Прямой импорт `WebhookControl`/`OutboundWebhookOutboxConsumer` из кода `messenger` и фильтр `producerCell === 'comms'`. | После переноса `Webhooks` в `Audit` ввести декларативную маршрутизацию outbox (`OutboxConsumerNames::WEBHOOK_OUTBOUND = 'audit.webhook_outbound'`), убрать прямой импорт из `PgFeedEvents` и принимать события всех авторизованных tenant-клеток из `cells.json`. |
| **6** | [`FeedFeaturesServiceProvider.php`](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/FeedFeaturesServiceProvider.php), [`ErasureBindings.php`](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/ErasureBindings.php), [`CommsRuntimeBindings.php`](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Infrastructure/CommsRuntimeBindings.php), [`apps/messenger/routes/console.php`](file:///home/vostrikov/projects/flexcrm/apps/messenger/routes/console.php) | `apps/feed` биндит `ChatomBindings`, `ReverbRealtimePublisher`, `CommsEventConsumer`, `reverb_state`; `apps/messenger` импортирует `AuditProcessScope`, `AuditActiveSession`, `PgAuditEpochFence` из `modules/audit`. | Переписать `FeedFeaturesServiceProvider` и `ErasureBindings` строго на `feed`/`audit` + новый Wire-клиент `WireErasureMessenger` (0 `Chatom`/`Notifications`/`Reverb`); вынести `CellProcessScope` в `packages/runtime` и `WireActiveSession`/`PgAccessEpochFence` в `packages/wire`; удалить `CommsRuntimeBindings`; перенести команды `comms:webhooks:*` → `audit:webhooks:*` в `apps/feed/routes/console.php`. |
| **7** | `apps/{feed,messenger}/config/database.php`, `apps/messenger/bootstrap/app.php`, `apps/messenger/config/reverb.php` | Общие `DB_DATABASE=comms`, `search_path=comms,social,audit,integration,ext,pg_temp`, Redis-префикс `comms_`; `apps/feed` подключает `reverb_state` (Redis DB 4). | `messenger`: `search_path=messenger,notifications,integration,ext,pg_temp`, Redis prefix `messenger_`, Reverb scaling channel `flexcrm:messenger:reverb`. `feed`: удалить `reverb_state`, `search_path=feed,audit,integration,ext,pg_temp`, Redis prefix `feed_`. |
| **8** | `apps/{messenger,feed}/service.json`, `apps/{messenger,feed}/config/runtime.php` | Общие `role_prefix: "comms_social"`, `/run/secrets/comms`, `queue_namespace: "comms"`, Wire issuer `'comms'`. | Полное разведение: `messenger` (`role_prefix: "messenger"`, `schemas: ["messenger","notifications"]`, `/run/secrets/messenger`, `queue_namespace: "messenger"`) vs `feed` (`role_prefix: "feed"`, `schemas: ["feed","audit","integration"]`, `/run/secrets/feed`, `queue_namespace: "feed"`). |
| **9** | [`contracts/comms/`](file:///home/vostrikov/projects/flexcrm/contracts/comms) (`openapi.yaml`, `asyncapi.yaml`, `wire.json`, `mcp-tools.json`) | Неразделённые контракты старой клетки `comms`. | Сплит на `contracts/messenger/*` (25 REST, 6 Inbound / 7 Outbound Wire, 10 AsyncAPI, 14 MCP) и `contracts/feed/*` (21 REST, 2 Inbound / 11 Outbound Wire, 24 AsyncAPI, 16 MCP); `git rm -r contracts/comms`. |
| **10** | [`wire-envelope.schema.json`](file:///home/vostrikov/projects/flexcrm/contracts/_shared/wire-envelope.schema.json), [`outbox-event.schema.json`](file:///home/vostrikov/projects/flexcrm/contracts/_shared/outbox-event.schema.json) | Enum `CellName` и `producer_cell` ограничены `["central","crm","files","comms","ai"]`. | Обновить enum до `["central","crm","files","messenger","feed","ai"]` с автоматической проверкой против `architecture/manifests/cells.json`. |
| **11** | [`WireHeaderConfig.php`](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireHeaderConfig.php), [`integration_schema_installer.php`](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php), [`ClusterRoleCatalog.php`](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php), [`NotificationEvents.php`](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Outbox/NotificationEvents.php), [`PgNotificationEvents.php`](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/PgNotificationEvents.php) | Хардкод `'comms'` и `comms_social_*`; `PgNotificationEvents::forTargets()` делает прямой `SELECT` в `social.feed_announcement_targets` и `social.feed_post_meta`; `NotificationSchema` вешает RLS на `social.*`; `can_subscribe_realtime_scope_v1('group', ...)` читает `social.sck_group_members`. | Убрать хардкод из шасси (`S17`); расширить `ClusterRoleCatalog` на **33 роли**; перенести курсорное чтение `feed_announcement_targets` в `FeedAnnouncementFanoutJob` (клетка `feed` шлёт пачки `<= 50` через Wire `messenger.notifications.dispatch_batch`); удалить `SELECT`/`GRANT`/`CREATE POLICY` на `social.*` из `Notifications`; завести локальную проекцию `notifications.ntf_group_members_ref` (обновляется по `soc.group.member_{joined,left}`). |
| **12** | [`architecture/generated/ast-facts/`](file:///home/vostrikov/projects/flexcrm/architecture/generated/ast-facts) | Нет `messenger.json` и `feed.json` (нарушение `S14`). | Сгенерировать и закоммитить `ast-facts/{messenger,feed}.json` всеми 9 AST-коллекторами; привязать проверку свежести к `cells.json`. |
| **13** | [`architecture/manifests/capabilities.json`](file:///home/vostrikov/projects/flexcrm/architecture/manifests/capabilities.json#L178-L259) | Обе клетки делят `/internal/v1/comms`; `webhooks.comms_social.outbound` привязан к `messenger`. | Разделить: `wire.messenger.*` → `/internal/v1/messenger`, `/internal/v1/notifications`; `wire.feed.*` → `/internal/v1/audit`, `/internal/v1/erasure`; `webhooks.feed.outbound` → `owner_cell: "feed"`, таблицы `audit.webhook_*`. |
| **14** | [`docker/app.Dockerfile`](file:///home/vostrikov/projects/flexcrm/docker/app.Dockerfile#L80-L81), [`compose.prod.yaml`](file:///home/vostrikov/projects/flexcrm/compose.prod.yaml#L240-L370), [`CellAssertions.php`](file:///home/vostrikov/projects/flexcrm/tools/tests/Gate/CellAssertions.php#L51-L77) | В образ `feed` пакуются все 4 модуля; `compose.prod.yaml` задаёт `comms_social_*` и `/run/secrets/comms`; `CellAssertions` содержит 2 исключения для `feed`. | Позитивный `ALLOWED_MODULES` в `Dockerfile` (`messenger`: `modules/messenger/*`; `feed`: `modules/feed/*`); разделить роли, секреты и очереди в `compose.prod.yaml`; удалить оба исключения из `CellAssertions.php`. |

### 2.3. Удаление `Chatom` из `apps/feed` и чистый `SocKit` + перенос `Webhooks` и разделение `152-ФЗ Erasure`

1. **Чистый `SocKit` в `apps/feed` (G1–G6 зелёные):**
   - `PublishFeedPostAction::execute()` перестраивается по нативному протоколу `SocKit\Operations` (`transactionLevel() === 0` на входе): **Tx1** вызывает `SocKit\Posts::create()` с `CommandKey` (атомарно пишет `feed.sck_posts`, `sck_post_revisions`, `sck_receipts`, `sck_outbox`); **Tx2** идемпотентно (`ON CONFLICT DO NOTHING`) заполняет host-проекции `feed_post_meta`, `feed_stream_entries`, `feed_announcement_targets` и `integration.publish_event_v1()` (догоняется ретранслятором `feed.sck_outbox` за `<= 1s` при падении между Tx1 и Tx2).
   - Единственный вызов `MessageDocument::fromPlainText()` в `ChatomFeedStore` заменяется локальным VO `FeedRichDocument::fromPlainText()` (~20 LOC). `ChatomFeedStore` и все 4 пакета `axiomasoft/chatom*` удаляются из `apps/feed`. `FeedPolls` работает автономно на `feed.feed_poll_*`.
2. **Перенос Outbound Webhooks в `Audit` (`apps/feed`):**
   - 23 файла `Webhooks` + тесты + миграция `audit.webhook_{subscriptions,deliveries,dlq}` переносятся в `modules/feed/Audit/src/*/Webhooks/` (PSR-4 `FlexCrm\Modules\Audit\*\Webhooks` становится нативным); AES-ключи хранятся в `/run/secrets/feed/webhooks/`; egress data-plane идёт через `ai.proxyma.deliver_webhook`. В `messenger` остаются только входящие омниканал-вебхуки `/webhooks/omni/{provider}/{binding_key}`.
3. **Кросс-клеточное разделение `152-ФЗ Erasure`:**
   - Оркестратор переносится в `modules/feed/Audit/src/*/Erasure/` (`FlexCrm\Modules\Audit\*\Erasure`, таблицы `audit.sys_erasure_{jobs,receipts,certificates}` рядом с `audit.audit_merkle_roots`, секреты `/run/secrets/feed/erasure/`).
   - Локальная зачистка `feed.*` идёт через intra-cell контракт `FlexCrm\Modules\Feed\Contracts\FeedSubjectErasure` (`CF-04`).
   - Зачистка `messenger.*` + `notifications.*` + отзыв Redis/Reverb-сессий выполняется строго через новые подписанные Wire RPC **`messenger.erasure.purge_subject`** (`POST /internal/v1/messenger/erasure/purge-subject`) и **`messenger.erasure.get_status`** (`GET /internal/v1/messenger/erasure/{erasure_job_id}`) с локальной таблицей идемпотентности `messenger.msg_erasure_executions` и локальными GUC `messenger.erasure_job` / `messenger.erasure_lease`.
   - Зачистка файлов (`files.nodes.request_erasure`) и AI RAG/PII (`ai.knowkit.purge_subject`) координируется тем же 6-фазным оркестратором по `operation_id = erasure_job_id` с выпуском подписанного Ed25519 сертификата РКН № 179.

### 2.4. 33 фиксированные роли кластера PG 19, `cells.json` и 4-фазный Zero-Downtime Cutover

- **Канон 33 ролей кластера (`DECISIONS.md` §1, `ClusterRoleCatalog`, `data-ownership.json`):**
  - 6 префиксов клеток (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`) × 5 ролей (`_owner`, `_migrator`, `_maintenance`, `_runtime`, `_worker`) = **30 ролей** + 3 узкие служебные роли (`org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`) = **33 фиксированные роли**.
  - Схемы `comms` → `messenger`, `social` → `feed`, выделяется схема `notifications` (владелец `messenger_owner`), `audit` и `integration` принадлежат `feed_owner`. `RoleMatrixVerifier` проверяет **полную матрицу** (все 10 `*_runtime`/`*_worker` Plane 2 × **100%** таблиц чужих схем, 0 `LIMIT 1`), гарантируя `SQLSTATE 42501` на `messenger_* → {feed,audit}.*` и `feed_* → {messenger,notifications}.*`.
- **Единый Single Source of Truth — `architecture/manifests/cells.json` + `tools/bin/sync-cells --check`:**
  - Хранит `id`, `plane`, `app_path`, `contracts_path`, `ast_facts_path`, `deptrac_config`, `module_dirs`, `db_role_prefix`, `owned_schemas`, `cross_cell_schema_usage`, `search_path`, `redis_prefix`, `secrets_dir`, `queue_namespace`, `wire_prefixes`, `processes`.
  - В CI проверяет попарную дизъюнктность всех ресурсов клеток (`G-CELL-01`..`G-CELL-08`) и равенство с `contracts/_shared/*.schema.json`, `architecture/schemas/*.schema.json`, `data-ownership.json`, `docker/app.Dockerfile`, `compose.prod.yaml`, `apps/*` и `ast-facts/<cell>.json`.
- **4-фазный Zero-Downtime Cutover для существующих БД `acc_<hex>`:**
  1. **Expand:** провижининг 10 новых ролей `messenger_*`/`feed_*` рядом с `comms_social_*`; dual-issuer в `WireHeaderConfig` и `integration.publish_event_v1()`; монтирование `/run/secrets/{messenger,feed}` и поднятие очередей `messenger:*`/`feed:*`.
  2. **Migrate (per-account maintenance, `SET LOCAL lock_timeout = '2s'`):** остановка `erasure:advance` до завершения активных lease (`<= 30s`), затем в одной TX: `CREATE SCHEMA notifications`, `ALTER TABLE audit.ntf_* SET SCHEMA notifications`, перенос `comms.msg_erasure_*` → `audit.sys_erasure_*` и `comms.webhook_*` → `audit.webhook_*`, `ALTER SCHEMA comms RENAME TO messenger`, `ALTER SCHEMA social RENAME TO feed`, смена владельцев всех таблиц и **всех дочерних партиций `pg_inherits`** (`audit.sys_audit_log`, `integration.*`) на `feed_owner`/`feed_maintenance`, пересоздание RLS и прогон `GrantsApplier` + `RoleMatrixVerifier`.
  3. **Rolling Cutover:** переключение контейнеров `messenger-*`/`reverb` и `feed-*` на новые роли, секреты, Redis-префиксы и очереди; одноразовый drain legacy-очередей `comms:*` и `integration.deliveries WHERE consumer_name = 'comms'` до `0`.
  4. **Contract:** удаление `comms_social_*` из `publish_event_v1()`, `WireHeaderConfig` и `contracts/_shared/*`; `DROP ROLE comms_social_*` после проверки `pg_shdepend = 0`; удаление `/run/secrets/comms`.

---

## 3. Клетка `apps/files`: 9 недостающих Wire-операций (13+ всего), Control/Data-Plane (`S04`) и 152-ФЗ vs 402-ФЗ (`S12`)

### 3.1. Закрытие дефектов `HEAD` и разделение Control-Plane vs Data-Plane (`ADR-N26`, `S04`)

Перед расширением Wire-поверхности в `apps/files` закрываются все структурные дефекты среза `HEAD`: удаляется незащищённый дубль `FilesVaultRoutes.php`, удаляется `agentools/sdk` из `apps/files/composer.json`, удаляется `spl_autoload_register` и 2 глобальных класса из `apps/files/bootstrap/providers.php` (выносятся в `SpreadsheetsScopeServiceProvider` и `SyncSpreadsheetsTariffCommand`), исправляется PSR-4 в `FlexCrmNodeDeletionGuard` и `FlexCrmSubjectEnumerator`, 21 файл `Presentation` выносится из `Infrastructure/`, 4 рендерера ошибок консолидируются в `DomainProblem` + `ProblemProjector`, жёсткий `$connection = 'pgsql'` снимается во всех 7 миграциях, `comms` в `caller_service` заменяется на `messenger` и `feed`.

**Жёсткое разделение двух плоскостей:**
1. **Control-Plane (`OperationPipeline`, `Tx0 -> Tx1 -> Tx0`):**
   - Единый стек защиты HTTP: `['api', 'auth:flexcrm', EnsureScopeContext::class, EnforceAppSeat::class, IdleTxGuard::class]`.
   - Все REST, 13+ Wire и 23 автогенерируемые MCP-операции (`files_*`, `office_*`, `sheets_*`, `templates_*`, `0` точек по `CF-09`, потолок каталога `4 000` токенов) исполняются через `*Action::execute()` / `*Query::execute()` с `#[\NoDiscard]`.
2. **Data-Plane (`ZeroTxStream`, строгое `S04`):**
   - Потоковая загрузка **TUS `1.0.0`** (`HEAD`/`PATCH`, `VerifyTusUploadTokenMiddleware`) и скачивание (`NodeStreamDownloadController` через `X-Accel-Redirect` / presigned URL):
     1. Короткая TX создания/чтения метаданных (`<= 2–3 мс`) → `COMMIT`.
     2. Жёсткий барьер **`IdleTxGuard::assertZeroTransactions()`** (`DB::transactionLevel() === 0`, немедленный возврат соединения в PgBouncer `transaction mode`).
     3. Однопроходный стриминг чанками **`4 MiB` (`4 194 304` байт)**: `SHA-256` + `ClamAV 1.5.5` (`zINSTREAM\0`) + шифрование `SegmentedSecretStreamCipher` (**XChaCha20-Poly1305**) → запись в S3 с заголовком **`If-None-Match: "*"`** (**0 байт открытого текста в S3 и на диске**).
     4. Короткая атомарная TX фиксации метаданных и `scan_status` (`<= 3 мс`).
3. **4 профиля дисков и гибридный ACL (`CF-16`):**
   - Профили `CompanyDrive`, `PersonalDrive` (ссылки из CRM запрещены — перенос CoW без копирования S3-блоба; при `org.employee.offboarded` включается `custodian_read`), `ProjectDrive` (`UUIDv5`, слоты `/Документы`, `/Таблицы`, `/Материалы задач`, `/Внешний доступ`), `EntityDrive`.
   - Гибрид ACL: неизменяемые групповые URN (`urn:flex:project:{id}:owner|moderator|member|guest`, `urn:flex:org:dept:{ltree}` с дельтой в `files.acl_principal_memberships`) **+** зеркало прав сущностей `files.entity_acl_mirrors` (`acl_seq`, синхронизация по `core.entity.*.v1`) **+** **4-векторный `pv` забор** (`FourVectorPermissionVersionService`), разрывающий устаревшие WebSocket-сессии Hocuspocus v4 и Univer за **`< 200 мс`** (в `read`/`LegalHold` выставляет `readOnly = true`).
4. **Песочница рендеринга и коллаборация (`OfficeCollab` / `Spreadsheets`):**
   - `env -i bwrap --unshare-all --new-session --die-with-parent` под cgroup v2 `flexcrm_render.slice` (`6 144 MiB`, `memory.swap.max = 0`): пул **Typst `0.13.1`** (`8 × 256 MiB`, `pids.max=32`, timeout `10s`, PDF/A-2b) + пул **LibreOffice `26.2.7`** (`4 × 768 MiB`, `pids.max=64`, timeout `45s`, `-env:UserInstallation=file:///tmp/lo_profile_${SLOT_ID}`, при очереди `> 16` → `202 Accepted`).
   - `OfficeCollab`: Yjs `strict_profile = true`, AI-предложения в `v_document_suggestions` по `Y.encodeRelativePosition` без мутации `Y.Doc`; `files.collab_rooms` create-only (`ON CONFLICT DO NOTHING`). `Spreadsheets`: `GuardedWorkbookRuntime` (`:3100`), принудительный `t = 4` без права на формулы, нейтрализация CSV-инъекций (`CWE-1236`).

### 3.2. Реестр всех 13+ Wire-операций `apps/files` (4 существующие + 9 недостающих P0)

Все операции используют пооперационные URL `POST /internal/v1/files/<resource>/<kebab-action>` (или `GET` для bodyless status), заголовки `FlexCrm-*` (без `X-`), HMAC-подпись на 100% ответов (вкл. 4xx/5xx), убывающий бюджет `WireDeadlineBudget` (`>= 201ms` caller / `>= 151ms` receiver, `CF-14`), RFC 8785 JCS-идемпотентность и 4-командный `InitPlan` RLS на `flexcrm.account_id`.

| № | Wire Operation ID | Статус (`HEAD`) | Разрешённые `caller_service` | Идемпотентность (RFC 8785 JCS) | Авторизация, TX-бюджет и `S04` | Коды ошибок `DomainProblem` (RFC 9457 v2 + N−1 `problem:files:*`) |
|---:|---|---|---|---|---|---|
| 1 | `files.nodes.get_meta_batch` | Есть (фикс `comms`) | `messenger`, `feed`, `crm`, `ai`, `audit`, `verticals` | Read-only | `FlexCrmDrivePermissionGuard::filterReadable()` + RLS; 1 Read (`<= 5мс`), 0 S3 I/O | `invalid_batch_size` (400), `tenant_mismatch` (403) |
| 2 | `files.nodes.detach_pointers` | Есть (фикс `comms`) | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, owner_cell, owner_entity_id, pointer_ids)`, 24ч | `owner_cell === caller_service` + `LegalHold`; 1 PG TX (`<= 5мс`), S3 GC async | `blocked_by_legal_hold` (423), `caller_cell_forbidden` (403) |
| 3 | `files.nodes.copy_to_entity_drive` | Есть (фикс `comms`) | `messenger`, `feed`, `crm`, `ai` | JCS `(account_id, source_node_id, target_entity, target_folder)`, 24ч | Read source + `files.nodes.create` target; 1 PG TX (CoW `blob_id`, 0 S3 копий) | `source_not_found` (404), `quota_exceeded` (507), `access_denied` (403) |
| 4 | `files.revisions.commit_rendered` | Есть (фикс `comms`) | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, render_job_id, target_node_id)`, 24ч | `ApprovedCommandContextResolver` + `LegalHold`; 1 PG TX (`<= 6мс`) | `blocked_by_legal_hold` (423), `blob_not_clean` (422), `occ_conflict` (409) |
| **5** | **`files.drives.ensure_entity_drive`** | **Новый (P0, #1/9)** | `crm`, `messenger`, `feed`, `verticals` | `ON CONFLICT` + JCS, 24ч | Вход: `entity_type`, `entity_id`, `drive_profile_code?`, `entity_display_name?`, `expected_acl_seq?`. Опц. pull ACL до TX → 1 PG TX (`<= 8мс`). Выход: `drive_id`, `root_folder_id`, `subfolders[]`, `acl_seq`, `created_now`. | `unknown_drive_profile` (422), `entity_archived` (409), `access_denied` (403) |
| **6** | **`files.uploads.create_session`** | **Новый (P0, #2/9)** | `messenger`, `feed`, `crm`, `ai`, `verticals` | JCS `(account_id, caller_service, client_upload_key, byte_size, sha256)`, 2ч | Вход: `client_upload_key`, `file_name`, `mime_type`, `byte_size` (`<= 5GiB`), `expected_sha256`, `target_folder_id?`. Квота + `AppSeat`; 1 PG TX (`<= 4мс`), **0 S3/ClamAV I/O**. Выход: `upload_session_id`, `blob_id`, `protocol: "tus-1.0.0"`, `tus_endpoint`, `upload_token`, `chunk_size_bytes: 4194304`, `expires_at`. | `quota_exceeded` (507), `mime_not_allowed` (415), `payload_too_large` (413) |
| **7** | **`files.blobs.bind_pointer`** | **Новый (P0, #3/9)** | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, caller_service, owner_entity_id, blob_id)`, 24ч | Вход: `upload_session_id`, `blob_id`, `expected_sha256`, `owner_entity_type`, `owner_entity_id`, `subject_person_ids[]` (`<= 50`). Проверка `scan_status = clean`, `sha256`, `account_id`; 1 PG TX (`<= 4мс`). Выход: `pointer_id`, `blob_id`, `sha256_plain`, `byte_size`, `mime_type`, `scan_status: "clean"`, `bound_at`. | `blob_scan_pending` (425), `blob_infected` (422), `sha256_mismatch` (422), `blob_not_found` (404) |
| **8** | **`files.legal_hold.place`** | **Новый (P0, #4/9)** | `feed` (`audit`), `crm`, `central`, `verticals` | JCS `(account_id, scope_type, scope_id, hold_category, external_ref)`, 7д | Вход: `scope_type` (`node\|folder_subtree\|entity_drive`), `scope_id`, `hold_category` (`402fz_accounting_primary\|litigation\|tax_audit\|regulatory_investigation`), `legal_basis_code`, `reason` (`>= 15`), `external_reference?`, `retain_until?`. 1 PG TX (`<= 6мс`) + Outbox `files.legal_hold.placed.v1`. Выход: `hold_id`, `status: "active"`, `placed_at`, `retain_until`. | `insufficient_capability` (403), `invalid_retention_period` (422), `target_already_erased` (410) |
| **9** | **`files.legal_hold.evaluate_batch`** | **Новый (P0, #5/9)** | `feed` (`audit`), `crm`, `messenger` | Read-only (до 500 целей) | Вход: `targets[{target_type: node\|blob_pointer\|entity_drive, target_id}]` (`1..500`). 1 Read CTE (`<= 8мс`). Выход: `results[{target_type, target_id, is_blocked, active_holds[]}]`. | `batch_limit_exceeded` (400), `tenant_mismatch` (403) |
| **10** | **`files.documents.get_read_snapshot`** | **Новый (P0, #6/9)** | `ai`, `crm` | Read-only (AEAD `read_token`, TTL 900с) | Вход: `node_id`, `block_cursor?`, `max_blocks` (`1..200`), `max_token_budget` (`256..12000`). `documents.read` + FLS + 4-Vector Fence; RPC в `vaulter-collab-hub` **вне write TX**. Выход: `node_id`, `revision_id`, `read_token`, `read_token_expires_at`, `blocks[{block_id, block_type, text, yjs_anchor_start, yjs_anchor_end}]`, `next_block_cursor`, `has_more`. | `document_not_found` (404), `access_denied` (403), `cursor_out_of_range` (416) |
| **11** | **`files.documents.apply_proposal`** | **Новый (P0, #7/9)** | `ai` | JCS `(account_id, node_id, proposal_id)`, 24ч | Вход: `node_id`, `proposal_id`, `read_token`, `base_revision_id`, `apply_mode` (`suggestion\|commit`), `approval_ticket?` (обязателен для `commit` через `ConfirmationGate`), `rationale`, `operations[1..50]`. Hub вне TX → PG `v_document_suggestions`. Выход: `proposal_id`, `applied_mode`, `result_revision_id`, `suggestion_ids[]`. | `read_token_expired` (401), `occ_revision_conflict` (409), `anchor_text_drifted` (409), `blocked_by_legal_hold` (423) |
| **12** | **`files.nodes.request_erasure`** | **Новый (P0, #8/9)** | `feed` (`audit`/Erasure) | JCS `(account_id, orchestrator_run_id, subject_person_id)`, 30д | Вход: `orchestrator_run_id`, `subject_person_id?`, `explicit_node_ids[]` (`<= 5000`), `legal_basis` (`152fz_art21_p3\|p4\|p5\|p5_1`), `statutory_deadline_at`. Фаза 1 TX (DEK shred + Hold check), Фаза 2 S3 Purge после PITR. Выход: `erasure_job_id`, `state`, `total_matched_items`, `shredded_immediately_count`, `blocked_by_legal_hold_count`, `pitr_safe_after`. | `invalid_subject_scope` (422), `erasure_already_in_progress` (409) |
| **13** | **`files.nodes.get_erasure_status`** | **Новый (P0, #9/9)** | `feed` (`audit`/Erasure) | Read-only | Вход: `erasure_job_id`. 1 Read Query (`<= 3мс`). Выход: `erasure_job_id`, `orchestrator_run_id`, `state`, `counts{total, dek_shredded, s3_purged, blocked_by_hold}`, `blocked_items[]`, `rkn_order_179_evidence`. | `erasure_job_not_found` (404) |

*Сопутствующие операции расширения (`13+` в `contracts/files/wire.json`):* `files.acl.evaluate_batch` (онлайн-фильтрация top-40 чанков `KnowledgeRag` с 0 мс лага отзыва прав), `files.nodes.create_collab_document`, `files.nodes.create_univer_sheet`, `files.templates.render_to_folder`, `files.nodes.promote_from_personal_drive`.

### 3.3. Двухфазное стирание 152-ФЗ vs 402-ФЗ (`LegalHold` + крипто-шреддинг DEK + PITR `S12`, `ADR-N27`)

```mermaid
stateDiagram-v2
    [*] --> Inventory: "files.nodes.request_erasure (152-ФЗ ст. 21: 10 р.д. / 30 дн.)"
    Inventory --> LegalHoldEval: "PgLegalHoldRepository::evaluateBatch() + GIN subject_person_ids"

    LegalHoldEval --> blocked_by_legal_hold: "Есть активный LegalHold (402-ФЗ ст. 29 >=5/10 лет, суд, налоговая)"
    blocked_by_legal_hold --> LegalHoldEval: "files.legal_hold.released.v1 (SoD + reason>=20 + dual_control)"

    LegalHoldEval --> Phase1_DekShred: "Нет активных LegalHold"
    Phase1_DekShred --> awaiting_pitr_horizon: "Tx <=10ms: dek_wrapped=NULL, очистка PII метаданных, dek_shred_lsn"
    awaiting_pitr_horizon --> Phase2_S3Purge: "Строго после NOW() > pitr_safe_after (S12)"
    Phase2_S3Purge --> s3_purged: "S3 DeleteObject + HeadObject === 404 (вне TX, S04)"
    s3_purged --> Completed_RKN179: "Выпуск rkn179_log_extract_jsonb + rkn179_act_node_id (хранение >=3 лет)"
    Completed_RKN179 --> [*]
```

- **Инвариант SoD на `files.legal_holds`:** на уровне БД задано `CHECK (released_by_user_id <> placed_by_user_id)`, обязательны `release_reason` (`>= 20` символов) и `dual_control_approver_id`, а политика `FOR DELETE` RLS **безусловно запрещена (`USING (false)`)** — записи удержаний не удаляются, только закрываются.
- **Карантин `blocked_by_legal_hold` (ч. 6 ст. 21 152-ФЗ):** документ немедленно исключается из поиска, выдачи пользователям и AI/RAG, ключи DEK сохраняются до истечения `retain_until` или снятия удержания по SoD.
- **Крипто-шреддинг + барьер PITR (`S12`, NIST SP 800-88 Rev. 2 `Purge`):** в Фазе 1 (`<= 10 мс`) обнуляется `dek_wrapped = NULL`, затираются ПДн в метаданных и фиксируется `dek_shred_lsn PG_LSN`; в Фазе 2 строго после прохождения горизонта резервного копирования (`NOW() > pitr_safe_after`) выполняется `S3 DeleteObject` + верификация `HeadObject === 404` (`s3_purged`) и формируются 2 документа по **Приказу РКН от 28.10.2022 № 179** (`rkn179_log_extract_jsonb` и `rkn179_act_node_id`, подписанный ЭП по 63-ФЗ, хранение `>= 3` лет).

---

## 4. Единый DAG `tenant-migrations.json`, `meta.schema_migrations`, `FlexTenantMigration`, `RlsPolicyBuilder`, `ai.ai_catalog_mounts` и `AuditSchema` V1

### 4.1. Топологический DAG `architecture/manifests/tenant-migrations.json` (`ADR-N34`)

- **JSON Schema 2020-12 (`architecture/schemas/tenant-migrations.schema.json`):** `schema_version: 1`, `target_pg_major: 19`, `tracking_table: {schema: "meta", table: "schema_migrations"}`, `role_contours`, `phases`, `migrations[]`.
- **Контракт записи миграции:** `seq` (`>= 1`), `migration_id` (`<cell>:<YYYY_MM_DD_NNNNNN_slug>`), `cell` (`meta|crm|files|messenger|feed|ai|vertical`), `vertical_slug?` (`vert_*`), `phase`, `path`, `checksum_sha256` (64 hex), `target_schemas[]`, `ddl_phase` (`expand|validate|contract`), `transactional` (`bool`), `max_lock_timeout_ms` (`100..5000`, def `2000`), `max_statement_timeout_ms` (`1000..300000`, def `30000`), `depends_on[]`.
- **Выравнивание ролевого владения под 33 фиксированные роли Конституции (`C1`, `C3`):**
  - Вся таблица схем `acc_<hex>` подчиняется правилу «1 схема = 1 владелец» строго в рамках 5 тенантных клеточных префиксов (`crm_core_*`, `office_files_*`, `messenger_*`, `feed_*`, `ai_gateway_*`):
    - `crm_core_owner`: `meta`, `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `mod`, `vert_<slug>`, `ext` (и маркер `public.tenant_binding`);
    - `office_files_owner`: `files`;
    - `messenger_owner`: `messenger`, `notifications`;
    - `feed_owner`: `feed`, `audit`, `integration`;
    - `ai_gateway_owner`: `ai`, `ai_agt`, `ai_knk`, `ai_pxm`.
  - Доступ всех `*_migrator` к журналу `meta.schema_migrations` выполняется **строго через `SECURITY DEFINER` API** (`meta.list_applied_migrations_v1()`, `meta.record_migration_applied_v1()`), **без** членства `*_migrator` в `crm_core_owner` → инвариант `CatalogVerifier` V1 (ровно 1 членство `<prefix>_migrator ∈ <prefix>_owner`) соблюдается на 100%, а число кластерных ролей строго равно **33**.
- **4 топологические фазы исполнения:**
  1. `bootstrap_meta` (`seq: 1`): `meta.schema_migrations` + `SECURITY DEFINER` API + `public.tenant_binding`.
  2. `kernel_infra` (`seq: 2..3`): `integration` (outbox через PSR-4 `FlexChassis\Outbox\Schema\*`) → `audit` (`AuditSchema` V1, WORM + `MAINTAIN`).
  3. `core_cells` (`seq: 4..48+`): `crm` (разведены дубли номеров `000003..000009`) → `files` (7 миграций без `$connection = 'pgsql'`) → `messenger` (5 чистых миграций, §2.2/4.3) → `feed` (5 чистых миграций без `2026_06_06_000003`) → `ai` (консолидированные миграции без regex `^acc_` и без дубля `ai_catalog_mounts`).
  4. `vertical_packs`: `modules/verticals/<Vertical>/database/migrations/*` строго в `vert_<slug>` (создаются пустыми в Golden Template — `0` runtime DDL при активации тарифа).
- **`ManifestValidator`:** проверяет `seq(dep) < seq(curr)`, `target_schemas ⊆ owned_schemas(cell)`, 100% биекцию файлов на диске и записей в манифесте, совпадение `checksum_sha256`.

### 4.2. `meta.schema_migrations`, 3-уровневый запрет `public.migrations` и `LaravelTenantMigrationExecutor`

- **`meta.schema_migrations`:** `(seq UNIQUE, migration_id PK, cell_id, phase, ddl_phase, checksum_sha256 char(64), executed_by_role, execution_time_ms, applied_at)` + `ENABLE/FORCE RLS` + 4 покоммандовые политики `InitPlan` (`meta.migration_cell`, `flexcrm.migration_down_authorized`) + 1 `FOR ALL TO crm_core_maintenance` + `GRANT MAINTAIN` (`0` прав у любых `*_runtime`/`*_worker`).
- **`SECURITY DEFINER` API (`SET search_path = pg_catalog, meta, pg_temp`):** `meta.list_applied_migrations_v1()` и `meta.record_migration_applied_v1(...)` проверяют `session_user ~ '_migrator$'` (иначе `SQLSTATE 42501`) и расхождение `checksum_sha256` (`SQLSTATE P0002`).
- **3-уровневый запрет `public.migrations` (`V3`):**
  1. `config/database.php`: `meta.schema_migrations` во всех 5 tenant-клетках; `provisioning.schema_migrations` в `central` (`FlexControlMigration`, `cp_owner`).
  2. `KernelServiceProvider`: перехват `CommandStarting` (`migrate*`) вне `central` → `LogicException`.
  3. PG 19: `REVOKE CREATE ON SCHEMA public FROM PUBLIC`.
- **`LaravelTenantMigrationExecutor::executePending()`:** принимает целевые БД строго по `^(acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$` (запрет `flexcrm_control`), сверяет SHA-256 файла с манифестом и `meta.schema_migrations`, проверяет `instanceof FlexTenantMigration`, `$instance->getConnection() === null`, `cell()`, `ddl_phase` и `depends_on`, открывает соединение под `<cell>_migrator` и оборачивает транзакционную миграцию в одну TX с `meta.record_migration_applied_v1()`.

### 4.3. Запечатанный `FlexTenantMigration` и 4-командный `RlsPolicyBuilder` (PG 19 `InitPlan`)

- **`FlexTenantMigration` (`packages/kernel`):**
  - `final public function getConnection(): ?string { return null; }` (устраняет 17 миграций с хардкодом `$connection`).
  - `final up()` / `final down()` делегируют в `runInGuardedRoleSession()` → `migrateUp(SafeMigrationConnection $db)` / `migrateDown(SafeMigrationConnection $db)`; в `down()` обязателен 4-факторный `MigrationDownGuard::assertAuthorized()`.
  - Автоматически выставляет `SET LOCAL ROLE "<owner>"`, `SET LOCAL lock_timeout` (`100..5000ms`), `SET LOCAL statement_timeout` (`1000..300000ms`), `SET LOCAL search_path = pg_catalog, <owned_schemas>, pg_temp` (в нетранзакционном режиме — `SET` + обязательный `finally { RESET ... }`).
  - `DB::listen` блокирует прямые `DB::*`/`Schema::*` в обход `SafeMigrationConnection`.
  - `SafeMigrationConnection` перед каждым DDL проверяет `current_user === expectedOwnerRole`, в фазе `expand` блокирует destructive DDL (`DROP`, `ALTER COLUMN ... TYPE`, `RENAME`) и даёт идемпотентный `createIndexConcurrentlyIdempotent()` (проверка `pg_index.indisvalid`, при `false` — `DROP INDEX CONCURRENTLY` и перестройка).
- **`RlsPolicyBuilder` (`packages/kernel`, с исправлением опечаток `C12` — экранированная точка `\.[a-z_]` в `assertValidGucName()` и `$isWormOrRo`):**
  - Режимы: `companyScoped()`, `accountScoped()`, `workerLeaseScoped(accountCol, accountGuc, ?leaseGuc)`, `appendOnlyWorm()`, `readOnlyForRuntime()`, `asLeafPartition()`, `forRuntimeRoles()` (запрещает `public`, `*_owner`, `*_migrator`, `*_maintenance`), `withMaintenanceRole('<prefix>_maintenance')`.
  - **Строгий префикс GUC `flexcrm.*` (`CF-07`, `C5`):** `flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree` (+ валидируемые клеточные GUC `vaulter.tenant_id`, `messenger.erasure_{job,lease}`, `audit.erasure_{job,lease}`, `meta.migration_cell`, `flexcrm.migration_down_authorized`).
  - **Обязательный `InitPlan` предикат (`CF-08`):** `("col" = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.*', true), '')::uuid))` (1 вычисление на запрос + защита от `''` → `22P02`).
  - **`apply()` генерирует:** `ENABLE + FORCE ROW LEVEL SECURITY`, `REVOKE ALL FROM PUBLIC`, `GRANT MAINTAIN TO <maint>`, `REVOKE TRUNCATE`, ровно **4 покоммандовые политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`; запрещённые ветки WORM/RO/LegalHold = `false`) + **1 `FOR ALL TO <maint> USING (true) WITH CHECK (true)`** (листовые партиции: `REVOKE ALL` у runtime/worker).
  - Инварианты PG 19: ведущая колонка RLS-фильтра в B-Tree индексе; все `VIEW` обязаны иметь `WITH (security_invoker = true)`; `0` политик `TO PUBLIC` (`polroles = '{0}'`); `0` `btree_gist` на `inet/cidr`.

### 4.4. Консолидация конфликта двух `CREATE TABLE ai.ai_catalog_mounts` (`CF-21`) и ремонт `AuditSchema` V1

1. **Устранение конфликта `ai.ai_catalog_mounts` (`CF-21` — верифицировано на `HEAD = 47ff495`):**
   - **Факт расхождения двух миграций на диске:**
     - [`2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php`](file:///home/vostrikov/projects/flexcrm/apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php#L43-L58): задаёт `max_disclosure_mode IN ('snippet', 'reference_only')`, `tariff_feature_key CHECK (<> '')`, `state DEFAULT 'active'`, `manifest_digest COLLATE "C"`, `REVOKE INSERT, UPDATE ON ai.ai_catalog_mounts FROM ai_gateway_runtime`, плюс содержит `hashtextextended(..., 0)` (нарушение `S09` `seed = 0` в триггере `ai.rag_fence_source_binding()`!).
     - [`2026_12_01_000001_create_ai_catalog_mounts.php`](file:///home/vostrikov/projects/flexcrm/apps/ai/database/migrations/2026_12_01_000001_create_ai_catalog_mounts.php#L13-L28): повторно делает `CREATE TABLE ai.ai_catalog_mounts` (ломает чистую сборку БД!), меняет допустимые значения на `max_disclosure_mode IN ('citation', 'snippet')`, теряет `DEFAULT 'active'`, `CHECK (tariff_feature_key <> '')` и `REVOKE INSERT, UPDATE ... FROM ai_gateway_runtime`.
   - **Каноническое решение:**
     - Оставить **единственное** определение таблицы `ai.ai_catalog_mounts` в `2026_07_06_000002` (переведённой на `FlexTenantMigration` + `RlsPolicyBuilder` 4-policy `InitPlan` `readOnlyForRuntime()`), объединённо принимая `CHECK (max_disclosure_mode IN ('citation', 'snippet', 'reference_only'))`, `pg_catalog.uuidv7()`, `pg_catalog.now()`, `DEFAULT 'active'`, `CHECK (tariff_feature_key <> '')`, `manifest_digest COLLATE "C"` и `REVOKE INSERT, UPDATE ON ai.ai_catalog_mounts FROM ai_gateway_runtime`.
     - В триггере `ai.rag_fence_source_binding()` заменить запрещённый `seed = 0` в `hashtextextended(..., 0)` на ненулевую доменную константу `hashtextextended(..., 7102)` (`S09`).
     - Превратить `2026_12_01_000001` (для N−1 апгрейда существующих БД) в идемпотентную `ALTER`-нормализацию ограничений/дефолтов (или удалить её из `tenant-migrations.json` для чистых `template_flexcrm_v(N+1)` с отдельной N−1 проверкой в CI).
2. **Фикс `AuditSchema` V1 (`SECURITY DEFINER` + PG 19 `MAINTAIN`):**
   - `audit.sys_audit_log` (`PARTITION BY RANGE (recorded_at)`, PK `(recorded_at, id)` с `uuidv7()`) принадлежит `feed_owner` (вместо `comms_social_maintenance`, устраняется запрещённое членство `*_migrator ∈ *_maintenance` → `V1 PASS`).
   - `GRANT SELECT, INSERT` → `feed_runtime, feed_worker`; `GRANT MAINTAIN` → `feed_maintenance` (в PG 19 `MAINTAIN` даёт `VACUUM`/`ANALYZE`/`REINDEX`/`REPACK (CONCURRENTLY)` без владения таблицей).
   - WORM-триггер `trg_sys_audit_log_worm` (`BEFORE UPDATE OR DELETE FOR EACH ROW`, автоматически наследуется партициями в PG 19) → `SECURITY DEFINER audit.prevent_worm_mutation_v1()` (`ERRCODE = '55000'`, `SET search_path = pg_catalog, audit, pg_temp`).
   - `audit.ensure_partition_v1(date)` (`SECURITY DEFINER`, `GRANT EXECUTE` → `feed_maintenance, feed_migrator`): создаёт партицию (`LIKE`), ставит `CHECK` на границы месяца, включает `ENABLE/FORCE RLS`, делает `REVOKE ALL FROM PUBLIC, runtime, worker`, `GRANT MAINTAIN`, вешает 5 политик V5, делает `ATTACH PARTITION` (`SHARE UPDATE EXCLUSIVE` на родителе) и удаляет временный `CHECK`.
   - `audit.assert_partition_detachable_v1(part_name, pitr_window DEFAULT '35 days')` (`SECURITY DEFINER`, `S12`): проверяет `upper_bound < clock_timestamp() - pitr_window`, `public.tenant_binding.legal_hold_active = false`, `0` активных `audit.legal_holds` (иначе `55000`).
   - Физический `DETACH PARTITION ... CONCURRENTLY` выполняется строго вне транзакции (`SQLSTATE 25001`) через `PartitionLifecycleManager::detachExpiredPartitions()` под `feed_migrator → SET ROLE feed_owner` (сначала `DETACH ... FINALIZE` при `inhdetachpending = true`, затем `assert_partition_detachable_v1`, затем `DETACH ... CONCURRENTLY`).

### 4.5. `public.tenant_binding`, `BuildTemplateCommand` (`SchemaDigest` Ed25519) и Zero-Downtime Fleet Waves

- **`public.tenant_binding` (singleton `binding_id = 1`):** `plane_kind IN ('tenant_template', 'tenant_data')`, `resource_ref` строго `^template:template_flexcrm_v[0-9]+$` или `^account:<uuid>$` (выравнивание `tools/bin/db:62` под `ProvisionSimVerifier.php:74`), `template_version`, `schema_digest char(64)`, `legal_hold_active`.
- **9-шаговый `flexcrm:template:build {version}`** (`config('provisioning.template')`, вместо хардкода `port === 5432` — проверка `SELECT current_setting('pgbouncer.pool_mode', true) IS NULL`, откат `DROP DATABASE` при сбое):
  1. `CREATE DATABASE template_flexcrm_vN TEMPLATE template0 ENCODING 'UTF8' STRATEGY WAL_LOG` (autocommit);
  2. `GrantsApplier::bootstrapDatabaseHygieneAndExtensions()`;
  3. `LaravelTenantMigrationExecutor::executePending()` (все 4 фазы + пустые `vert_*`);
  4. `PartitionLifecycleManager::ensureFuturePartitions(+3 мес)` для всех 5 партиционированных таблиц (`sales.crm_timeline_entries`, `audit.sys_audit_log`, `integration.events`, `integration.deliveries`, `ai_pxm.cllm_metering_records`);
  5. `GrantsApplier::applyCanonicalGrants()` (`ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner`);
  6. `CatalogVerifier::verifyAllOrFail()` (`V1–V8`, объединённый: multi-schema, `FOR ALL USING (true)` строго для `*_maintenance`, `VIEW security_invoker=true`, `SECURITY DEFINER search_path` — `C2`) + `RoleMatrixVerifier::verifyFullCatalogOrFail()` (`0 LIMIT 1`);
  7. `SchemaDigestCalculator::computeAndSign()`: интроспекция `pg_catalog` → канонический JSON → SHA-256 + подпись **Ed25519** → запись в `public.tenant_binding`;
  8. `pg_terminate_backend` + `ALTER DATABASE ... WITH IS_TEMPLATE = true ALLOW_CONNECTIONS = false`;
  9. Регистрация `READY` в `flexcrm_control.provisioning.golden_templates`.
- **Пост-клон `acc_<hex>`:** `REVOKE ALL ON DATABASE ... FROM PUBLIC`, `GRANT CONNECT` рабочим ролям, запись `account:<uuid>` в `public.tenant_binding`, сверка `SchemaDigest`.
- **Fleet Waves (`Expand -> Validate -> Contract`):**
  - 4 канареечные волны с 5-мин bake window: **W1** (`1%`, `c=4`) → **W2** (`+9%`, `c=16`) → **W3** (`+40%`, `c=32`) → **W4** (`+50%`, `c=48`); оценка Expand (`T_tx = 180 мс`): `5.6 с` на 1 000 БД, `55.9 с` на 10 000 БД.
  - Pre-flight `SchemaDigest == v(N-1)`, троттлинг по WAL lag `< 64 МБ`, claim `FOR UPDATE SKIP LOCKED`, post-flight `SchemaDigest == signed vN`; при `55P03`/`40P01` — rollback + до 5 ретраев (`500ms * 2^attempt + jitter`, `lock_timeout 1000..2000ms`), далее `DEFERRED_LOCK_CONTENTION` с логом `pg_blocking_pids()`.
  - **Circuit Breaker:** W1 — стоп на **1-й ошибке**; W2–W4 — стоп при `error_rate > 1.0%`.

---

## 5. 12-шаговый `tools/bin/gate` (100% из `354+` тестов), PHPStan L8/L9, 9 AST-коллекторов, Deptrac 3.0 и Production Runtime

### 5.1. 12-шаговый `tools/bin/gate` (`S13`, `ADR-N35`) и 100% исполнение `354+` тестов

На `HEAD` гейт запускал лишь `52` тестовых файла (`> 82%` из `354+` `*Test.php` оставались в слепой зоне), 10 тестов подменяли PG 19 на SQLite, 3 гейта падали (`workspace facts-check`, `workspace check` с `service_provider_max_loc: 80`, `prod-doctor`).

| Шаг | Имя шага | Профиль (`pr-fast` <120с / `full` <5м / `nightly` <=20м) | Проверяемые инварианты (Fail-Closed) |
|---:|---|---|---|
| **01** | `runtime-preflight` | `pr-fast`, `full`, `nightly` | PHP `>= 8.6.0`, `test ! -d packages/kernel/vendor`, свежесть `tools/composer.lock`, `tools/bin/sync-cells --check` (`G-CELL-01/02`). |
| **02** | `orphan-tests-guard` | `pr-fast`, `full`, `nightly` | `OrphanedTestFileCheck`: 100% биекция всех `*Test.php` (`354+` файлов на `HEAD`) со сьютами корневого `phpunit.xml`; запрет локальных `apps/*/phpunit*.xml*`. |
| **03** | `workspace-and-prod-doctor` | `pr-fast`, `full`, `nightly` | AST-метрики провайдеров (`CC <= 3`/метод, `0` БД/сети/`env()` в `register()`, `<= 60` инструкций, потолок `160` LOC вместо `80`); `prod-doctor --strict-compose` (поиск `minio/minio` строго по прод-путям `apps/`, `deploy/`, `docker/`, `compose.prod.yaml`, `.github/workflows/`; PHP `>= 8.6`, `session.upload_progress.enabled = 0`, `pm.max_requests ∈ [250..2000]` [`C8`], `ConnectionHygieneMiddleware`). |
| **04** | `composer-deps` | `pr-fast`, `full`, `nightly` | `shipmonk/composer-dependency-analyser ^1.8.4` (`0` теневых и неиспользуемых зависимостей; `0` `chatom*` в `apps/feed`, `0` `agentools/*` в `apps/files`). |
| **05** | `deptrac-arch` | `pr-fast`, `full`, `nightly` | Deptrac `^3.0` (`--report-uncovered --fail-on-uncovered`) по **16 слоям** (`SharedContracts`, `ChassisKernel`, `ChassisRuntimeWireOutbox`, `ChassisTesting`, `FlexCrmSdk`, `Module{Contracts,Domain,Application,Infrastructure,Presentation}`, `Vertical{Contracts,Domain,Application,Infrastructure,Presentation}`, `AppCompositionRoot`, `FrameworkAndVendor`) + группы `Modules`, `Verticals`, `Apps`, `Packages`, **`VendorDomainPackages`** (0 утечек `Vaulter\*`/`Chatom\*`/`SocKit\*`/`Proxyma\*` вне `Infrastructure/`). |
| **06** | `phpstan-and-facts` | `pr-fast`, `full`, `nightly` | PHPStan `2.3.7` **Level 8** (весь монорепо, `tests/` включены, `reportUnmatchedIgnoredErrors: true`) + **Level 9** (`packages/*`, `Domain/`, `Contracts/`), Larastan `^3.13`, `strict-rules ^2.0.12`, **10 кастомных правил (`0-baseline`)** + **9 AST-коллекторов** + детерминированная JCS-сверка SHA-256 всех 6 `ast-facts/*.json` (`facts-check` через `.build/ast-facts-verify/`). |
| **07** | `contract-parity` | `pr-fast`, `full`, `nightly` | `oasdiff breaking` против N−1 контрактов, Opis JSON Schema `^2.6`, MCP `2026-03-26` (W9 сверка 1:1 с `#[ExposeMcp]`, `0` точек), `flex:manifest:compile --check` (0 diff), `tools/bin/impact` (`CallEdge` + `modules.json`). |
| **08** | `unit-tests-100pct` | `pr-fast`, `full`, `nightly` | 100% unit-сьютов (`unit-{packages,modules,apps,tools}`) в sinkhole `TestEnvironment` (`0` DB/Net, `enforceTimeLimit` `2s`, `failOnSkipped/Incomplete/Risky/Warning/Notice/Deprecation="true"`). |
| **09** | `db-template-and-rls` | `full`, `nightly` | `tools/bin/db prepare-template` (PG 19 `template_flexcrm_<hash>` под `<cell>_migrator`, `VACUUM FREEZE ANALYZE`, чистка старых `flexcrm_w_%` >30 мин) + `CatalogVerifier` (`V1–V8`) + `RoleMatrixVerifier` (полная 5×16 матрица) + `provision-sim` (`account:<uuid>`). |
| **10** | `live-tests-100pct` | `full`, `nightly` | Кумулятивный прогон **100% из `354+` `*Test.php`** (`integration-{packages,modules,tools}`, `feature-apps`, `0` skipped, `0` SQLite) через ParaTest (`^7.30.0` / `^7.17.0` с выровненным XSD `phpunit.xml`), где каждый воркер клонирует `CREATE DATABASE flexcrm_w_<token>_<slot> TEMPLATE template_flexcrm_<hash> STRATEGY = WAL_LOG` (0 `pg_advisory_lock`) и подключается под непривилегированной ролью (`NOBYPASSRLS`). |
| **11** | `compliance-and-security-suites` | `full`, `nightly` | 4 Contract Compliance Suites (`ModuleComplianceSuite`, `VerticalComplianceSuite`, `McpOperationParityTest`, `FlsAntiOracleTestCase` по 6 векторам), `TenantLeakCanaryTest`, `PiiScrubberComplianceTest`, `FpmPoisonReplacementTest`, `schedule:list --json` (`onOneServer === true`), `DockerHardeningSmokeTest`. |
| **12** | `evidence-attest` | `full`, `nightly` | `EvidenceAttestor` компилирует `capabilities.lock.json` (`evidence_tier` 1→5: `declared_in_catalog` → `contract_locked` → `bound_live` → `tested_with_double` → `verified_in_live_env`) и подписывает **in-toto Statement v1 → RFC 8785 JCS → DSSE v1.0 PAE → Ed25519** (`release-receipt.dsse.json`). В `--mode=nightly`: `tests/Nightly` (20-conn PG 19 stress), Fault Matrix `F01–F15`, KnowKit backpressure, MCP Indirect Prompt Injection Red-Team, `verify-oci-attestations.sh`. |

### 5.2. 10 кастомных правил PHPStan (`0-baseline`) и ремонт всех 9 AST-коллекторов (`S14`)

- **10 правил (`tools/phpstan/Rules/*`, все с `RuleErrorBuilder->identifier(...)`, `0-baseline`):**
  1. `NoControllerInInfrastructureRule` — бан `Controller|Route|Request|McpToolContributor` в `*\Infrastructure\*`.
  2. `NoRawProblemExceptionRule` — все `*Problem` обязаны наследовать `FlexChassis\Kernel\Problem\DomainProblem`.
  3. `NoHardcodedRoleSlugRule` — бан `'company_owner'`, `'company_admin'`, `'super_admin'`, `'account_owner'` вне `#[RoleBootstrapSeeder]`.
  4. `NoHardcodedEntityTypeListRule` — бан массивов/`match` из `>= 2` слагов сущностей вне `EntityTypeContributor`.
  5. `NoFloatInMoneyOrSchemaRule` — рекурсивный бан `float` в DTO денег, квот, тарифов и схем.
  6. `NoDirectSplAutoloadRule` — бан `spl_autoload_(un)register`.
  7. `NoGlobalNamespaceClassRule` — бан неанонимных классов без namespace.
  8. `NoS17BusinessLiteralsInPackagesRule` — бан продуктовых литералов (`flexcrm`, `company_id`, `vaulter`, `comms`, `cns`, `aifina`, `crm_`, `msg_`, `feed_`, `FlexCrm\Modules\`, `FlexCrm\Verticals\`) в `packages/{kernel,wire,outbox,runtime,testing}/src/`.
  9. `RequireAppSeatOnVerticalEntrypointRule` — обязательный `#[RequiresAppSeat]` на входах `FlexCrm\Verticals\*`.
  10. `BanMarkTestSkippedAndSqliteRule` — бан `markTestSkipped()`, `markTestIncomplete()`, `'sqlite'`, `':memory:'`, `'pdo_sqlite'` в `tests/`.
- **Ремонт всех 9 AST-коллекторов (PHPStan 2.3 `Scope&DependencyTracker` + `ManifestsResultCacheMetaExtension`):**
  1. `CallEdgeCollector` — замена regex `~/modules/(?:[^/]+)/([^/]+)/~` на `ManifestPathResolver` (longest-prefix по `modules.json`).
  2. `SqlTableAccessCollector` *(бывш. `EloquentTableAccessCollector`)* — перехватывает `Model::$table`, `DB::*`, `Builder::join*`, `ConnectionInterface::*`, `PDO::prepare/query/exec`; разрешает строки через `PgTableReferenceScanner` (`packages/kernel`, чистый PHP 8.6 без `libpg_query`: `--`, вложенные `/* */`, `'...'`, `$$...$$`, CTE pre-pass с обходом тел CTE, подавление `FROM` в `EXTRACT/TRIM/SUBSTRING/OVERLAY/POSITION/IS DISTINCT FROM`, фильтрация SRF и системных схем, классификация `READ`/`WRITE`/`DDL`); неразрешимый SQL → fail-closed `dynamic_sql_unverifiable: true`.
  3. `RlsMigrationCollector` — сканирует миграции и `*Schema` (`AuditSchema::install()`), фиксирует и усиления (`ENABLE/FORCE_RLS`, `CREATE_POLICY`), и ослабления (`DISABLE_RLS`, `NO_FORCE_RLS`, `DROP_POLICY`, `BYPASSRLS`).
  4. `McpToolBindingCollector` — собирает `#[ExposeMcp]`/`OperationDefinition`, считает JCS SHA-256 `contract_hash`, сверяет W9 1:1 с `mcp-tools.json`.
  5. `TariffGateCollector` — `#[RequiresTariffFeature]`, `#[RequiresQuota]`, `#[RequiresAppSeat]`.
  6. `AzGuardPermissionCollector` — `#[RequiresPermission]` и вызовы AzGuard против `contracts/<cell>/permissions.json`.
  7. `CapabilityUseCollector` — `#[ProvidesCapability]` + `#[CoversCapability(mode: EvidenceMode::*)]`.
  8. `ContainerPortBindingCollector` — биндинг контракта модуля $M$ строго внутри $M$; 0 мутабельного request-state в `singleton()`.
  9. `WireHandlerBindingCollector` — маршрутизация и идемпотентность подписчиков против `contracts/<cell>/asyncapi.yaml`.
  - **`ExportAstFactsRule`:** исправление `ownsPrefix` → `ownsTableStrict` (`$table === $p || str_starts_with($table, $p.'_')`, чинит ложное `"sys_saved_view"`), инициализация всех 6 клеток из `cells.json` и защита от PHPStan Issue `#15659` (запись только при `FLEX_EXPORT_AST_FACTS=1`, `!$node->isOnlyFilesAnalysis()` и полноте маркеров всех 6 клеток).

### 5.3. Двухступенчатый Production Runtime (`ADR-N36`, `CF-13`, `CF-20`, `S10`, `S16`)

#### 1. Двухступенчатая квалификация PHP-FPM `pm.max_requests` (`1 → 950..1050`) и 6 инвариантов гигиены

- **Правило допуска (`CF-20`):** сохранять **`pm.max_requests = 1`** до зелёного прохождения интеграционного стенда **`FpmPoisonReplacementTest`** под живым PHP-FPM master + `axiomasoft/tenant` (моделирование отравления воркера открытой транзакцией / активным tenant frame → доказательство корректного ответа клиенту до `fastcgi_finish_request()`, контролируемого `exit(75)`, физической смены PID дочернего воркера и `0` утечек состояния на следующем запросе тенанта B). После прохождения включается джиттер в `entrypoint-prod.sh`: `FPM_MAX_REQUESTS=$((950 + RANDOM % 101))` (**`950..1050`**), повышающий потолок 8-ядерного узла с `~491` до `~940 RPS` (**+91.6% RPS**, в 1000× меньше `fork()`).
- **Пулы `zz-flexcrm-prod.conf`:** `pm = static`: `central-http` (16 / 1024M), `crm-http` (40 / 2176M), `files-http` (24 / 1408M), `messenger-http` (32 / 1792M); `pm = dynamic`: `feed-http`, `ai-http` (`max_children=20, start=6, min=4, max=10` / 1152M); `process_control_timeout = 25s`, `request_terminate_timeout = 30s`, `request_slowlog_timeout = 5s`.
- **6 инвариантов гигиены процесса (закрывают 10 векторов ОС-утечек):**
  1. `PDO::ATTR_PERSISTENT => false` + Redis `persistent => false` (префикс `acc:{account_id}:`) во всех 6 клетках.
  2. Неизменяемые `php_admin_value`/`php_admin_flag`: `session.upload_progress.enabled=off`, `fatal_error_backtraces=0`, `memory_limit=256M`, `opcache.validate_timestamps=0`, `opcache.protect_memory=1`, `zend.exception_ignore_args=On`, `serialize_precision=-1`, `LC_ALL=C.UTF-8`.
  3. `disable_functions = ini_set,ini_alter,putenv,apache_setenv,register_tick_function,dl,exec,passthru,shell_exec,system,popen,proc_open,pcntl_exec` — задаётся **строго только в `zz-flexcrm-prod.conf` (FPM)**, не в общем `php.ini` (`C10`), чтобы не ломать `soffice`/`typst` в `files-worker-heavy` и `pcntl_async_signals(true)` в `FencedConsumer`.
  4. `ConnectionHygiene::assertIdle($app)` (0 активных фреймов `SafeTenantRuntime` и 0 открытых транзакций) + отключение `TestGuardConfig`/`LaravelDestructiveGuard` при `APP_ENV === 'production'`.
  5. `ConnectionHygiene::resetAll($app)`: `forgetScopedInstances()`, принудительный `rollBack(0)` + `DB::purge()`, дренаж `openssl_error_string()`, зачистка `/tmp/req_<128bit_hex>` (`0700`), проверка `getcwd()`/`umask()`.
  6. Контролируемый `exit(75)` (`EX_TEMPFAIL`) строго **после** `fastcgi_finish_request()` при `RuntimePoisonedException` (без `502 Bad Gateway` клиенту). Circuit breaker `ReverbRealtimePublisher` вынесен в APCu SHM (`SystemSharedState`).

#### 2. 6 контейнеров `<cell>-scheduler`, воркеры и Laravel Reverb (`CF-13`)

- **Принцип `1 процесс = 1 контейнер` (`S10`):** 100% сервисов с `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges:true`, `pids_limit: 256`, `deploy.resources.limits`, раздельные Liveness и Readiness `healthcheck:`.
- **6 отказоустойчивых планировщиков `<cell>-scheduler` (`php artisan schedule:work`):** восстанавливают все регламентные задания (`outbox:reconcile`, `audit:partitions:ensure`, `audit:merkle:seal`, `audit:webhooks:*`, `audit:erasure:advance`, `files:gc:sweep`, `notifications:consume`, `messenger:intents:reconcile`, `feed:events:consume`, `feed:polls:close`, `integration:partitions:*`). В `packages/runtime` включены **`Schedule::alwaysOnOneServer()`** + **`Schedule::useCache('redis_locks')`** при дефолтном `CACHE_STORE=redis` (для `schedule:interrupt`); все замыкания имеют `->name(...)` (контролируется через `schedule:list --json`).
- **Очереди и пробы:** `6x <cell>-worker-fast` (`--timeout=25`, `stop_grace_period: 35s`) + `{files,ai}-worker-heavy` (`--timeout=120`, `stop_grace_period: 135s`); `agent-hub` (Rust + `bwrap`, `cap_drop: [ALL]`, `seccomp:./docker/seccomp/agent-hub-bwrap.json`, `BWRAP_BIND_EXISTING_PROC=true`). Пробы: HTTP liveness `/fpm-ping`, readiness `/ready` (`/tmp/draining` + PgBouncer + Redis, APCu 2 с); воркеры/планировщики — монотонический `ProgressHeartbeat` (`/tmp/heartbeat.<role>.json`) + `artisan runtime:progress-check`.
- **Laravel Reverb (`:8081`, `CF-13`, `ADR-N29`):** единственный production WebSocket-брокер (`ext-uv`, `nofile=65536`), курсорное дочитывание истории (`ProjectOfficeStream` + outbox intents), изоляция каналов `{accountId}`, Redis Streams wakeup для частых AI-кадров, **`0` PG `LISTEN/NOTIFY`** (100% совместимость с PgBouncer transaction mode), мониторинг `/up` и расхождения `/apps/{appId}/channels`.

#### 3. 7-стадийный `docker/app.Dockerfile` (`cell-slim` vs `cell-files-heavy`) и Supply-Chain (`S16`)

- **Стадии:** `base-php` → `artifact-fetcher` → `frontend-builder` (Node `26.13.1` не попадает в prod) / `composer-prod` (`--no-dev --classmap-authoritative`, позитивный `ALLOWED_MODULES` из корневого `modules/` [`C9`], 0 `tools/`/`phpunit`) → **`cell-slim`** (**~515 МБ**, −77% от ~2.26 ГБ; без `curl`; `UID/GID 10001:10001`; `STOPSIGNAL SIGQUIT`; используется в 19 из 20 PHP-сервисов) → **`cell-files-heavy`** (**~1.31 ГБ**; **единственно `files-worker-heavy`**; удалён дубль `apt libreoffice-*-nogui` — ровно 1 копия `/opt/libreoffice26.2/program/soffice` из `.deb` + `/usr/local/bin/typst` `0.13.1`; `STOPSIGNAL SIGTERM`) + `dev-tools`.
- **Верифицированные SHA-256 (`docker/artifacts.lock`, `curl --proto '=https' --tlsv1.3` + `sha256sum -c`, fail-closed):**
  - `php:8.6-fpm-trixie`: `sha256:0659ea0018b61bb1b5fe714c6deaff80910703e6d82f764023d7582b43e13dbd`
  - `node-v26.13.1-linux-x64.tar.xz`: `5c063e46bab0fbc1c17cc445d7ff129cbdcd0471be6ed83b6ab864f8143bc864` (`arm64`: `89e1853138db51e8b82d3e98ba9c0d3f2956a28e5e55ea1b7e12d25aae92d5dd`)
  - `postgres:19.0-trixie`: `sha256:4ea94de574c17f0372722806c949757050fbb1cd7648410fe45d6bba275cc00e`
  - `pgbouncer-1.26.1.tar.gz`: `00886a2994b4844cd37110970df777772cfc42a74c400522c82fba509a3f42d9`
  - `clamav/clamav:1.5.5-debian13-slim`: `sha256:85f35b3eee903dbd96c5ca250c5aa13d230d97987c0f876f7d46f001f9414239`
  - `redis:7.4-bookworm`: `sha256:663092a3c4fb6b7281053a6e6a9e6faad7c7cb0b61f41654fbaddece1a6bfa1d`
  - `LibreOffice_26.2.7.2_Linux_x86-64_deb.tar.gz`, `typst 0.13.1`, `composer 2.8.6` — строго через `LO_SHA256`, `TYPST_SHA256`, `COMPOSER_SHA256` в `docker/artifacts.lock` (`C12`).
- **OCI-аттестация (`verify-oci-attestations.sh`):** `crane digest --platform` → `cosign verify` + `verify-attestation --type slsaprovenance1` + `--type cyclonedx` с локальным `--trusted-root` + отказ при наличии `phpunit`/`phpstan`/`psalm` в SBOM.

#### 4. 4-контурная Zero-Trust сеть, Edge Proxy, PgBouncer `1.26.1`, Graceful Shutdown и 152-ФЗ OTel

```mermaid
flowchart LR
    INET(("Internet / Clients")) --> EDGE["net-edge (internal: false)\nEdge Proxy: Caddy 2.9+ / Envoy 1.36+\nTLS 1.3, 404 /internal/*, rate-limit,\nTUS 10GB stream, HRW sticky collab"]
    EDGE --> MESH["net-mesh (internal: true)\n6x <cell>-http :9000, reverb :8081,\nvaulter-collab-hub :1234, sheets :3000,\nagent-hub, knowkit-docling, otel-collector"]
    MESH --> DATA["net-data (internal: true, 0 internet)\n6x <cell>-scheduler, workers,\nPgBouncer 1.26.1 :6432 -> PG 19.0 :5432,\nRedis 7.4, ClamAV 1.5.5"]
    MESH --> EGRESS["net-egress (internal: false)\nProxyma L7 allowlist :3128\n(agent-hub + audit webhooks),\nclamav-freshclam"]
```

- **Edge Proxy (Caddy `2.9+` + `caddy-ratelimit` / Envoy `1.36+`; Nginx `<= 1.29` запрещён из-за 5 RCE вкл. `CVE-2026-123007`):** TLS 1.3, прямой FastCGI на `<cell>-http:9000`, жёсткий `404` RFC 9457 на `/internal/*`, `/fpm-status*`, `/fpm-ping*`, `/metrics*`; rate-limit `auth` 20 req/min, `api`/`mcp` 600 req/min; лимиты тела `8MB` JSON API, `4MB` `/mcp`, `10GB` потоковый TUS (`flush_interval -1`); HRW consistent-hash sticky routing для `/collab/docs/*` (`docId`) и `/collab/sheets/*` (`unitId`).
- **PgBouncer `>= 1.26.1` (закрывает SCRAM auth bypass `CVE-2026-107350` на `*` и DoS `CVE-2026-107349/48`):**
  - `pool_mode = transaction`, wildcard `* = host=postgres port=5432`, `auth_type = scram-sha-256` (`auth_query`), TLS 1.3 (`server_tls_sslmode = verify-full`), `max_prepared_statements = 200`, пустой `server_reset_query =`, `pool_idle_timeout = 300`, `autodb_idle_timeout = 600`, `server_idle_timeout = 45`, `idle_transaction_timeout = 15`, `transaction_timeout = 60`, `query_wait_timeout = 15`.
  - Квотирование `max_user_connections` по ролям из `ClusterRoleCatalog`; rolling-рестарт через `so_reuseport = 1` + `[peers]` (вместо удалённого `-R`).
  - **Сайзинг (`SV_Cap <= 85%` от PG `max_connections`):**
    - **100 БД:** 1 PgB (~45 МБ), `max_client_conn=1500`, `SV_Cap 170 / PG 200` (32 ГБ RAM, 8 vCPU).
    - **1 000 БД:** 2 PgB `so_reuseport` (~102 МБ), `max_client_conn=4000`, `SV_Cap 340 / PG 400` (`central:15, crm:55, files:28, messenger:37, feed:18, ai:17` ×2; 96 ГБ RAM, 16–24 vCPU).
    - **5 000 БД:** 4 PgB или 2 шарда × 2500 (~230 МБ), `max_client_conn=10000`, `SV_Cap 680 / PG 800` (256 ГБ RAM, 48–64 vCPU).
  - **PG 19 `postgresql.conf`:** `max_locks_per_transaction = 512` (`C6`, блокировка отката на `64` в Patroni), `jit = off`, `default_toast_compression = lz4`, `ssl_min_protocol_version = 'TLSv1.3'`, `log_lock_waits = on`, `idle_in_transaction_session_timeout = '15s'`.
  - **`DatabaseConfigFactory::make($cell)` (`packages/runtime`):** `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`, `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` (1 RTT `PQexecParams`), `sslmode=verify-full`, клеточный `search_path` из `cells.json` (`C4`); 3 коннекта: `control`, `tenant` (`pgbouncer:6432`) и `pgsql_direct` (`postgres:5432` под `<cell>_migrator`).
- **Graceful Shutdown:** `*-http`: `touch /tmp/draining` (`/ready` → `503`, 5 с пауза) → **`SIGQUIT`**; `*-scheduler`: `schedule:interrupt` + `hasBeenInterruptedSince()` → `SIGTERM`; `FencedConsumer`: `pcntl_async_signals(true)` + синхронный `DELETE FROM worker_leases` в `finally`; `vaulter-collab-hub` (Hocuspocus v4): `isDraining=true` → `await loadingDocuments` → закрытие сокетов `1001 Going Away` → `await server.destroy()`.
- **152-ФЗ OTel Observability & 16 SLO:** OTLP gRPC `:4317` → `otel-collector-contrib` → VictoriaMetrics + VictoriaLogs/Loki + Grafana Tempo; 7-hop W3C `traceparent` + `baggage` (`SpanLink` в outbox consumer, `opentelemetry-sqlcommenter` в PG 19); 2-эшелонный PII Scrubber (in-process `AiPiiMap::__debugInfo()` + Monolog Scrubber → collector `redaction/152fz` с `hmac-sha256` и RE2-масками РФ ПДн); 16 multi-window multi-burn-rate SLO (`14.4x` Critical / `6x` Warning) на Wire RPC (`99.95%`, p99 >180/400 мс), HTTP (`99.90%`), ACL Revocation Lag (`99.99% <= 2 с`), Outbox lag, FPM exhaustion, `exit(75)` rate, DLQ, Collab staleness, Heartbeat age, PgBouncer `cl_waiting`/`maxwait`, PG lock waits/XID age/Disk, Redis `noeviction`, Reverb channel divergence и `bwrap`/ClamAV.
