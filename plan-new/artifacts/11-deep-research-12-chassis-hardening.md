# Спецификация исследования #12: Закалка шасси FlexCRM (`packages/{kernel,runtime,wire,outbox,testing}`), очистка от S17-утечек и консолидация дублей

> Верифицировано напрямую по исходному коду репозитория (`/home/vostrikov/projects/flexcrm`) и установленным контрактам `axiomasoft/tenant` `1.0.0` ([ContextRequestBoundary.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/packages/laravel/src/Http/ContextRequestBoundary.php), [Facility.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/packages/core/src/Contracts/Runtime/Facility.php), [FrameState.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/tenant/packages/core/src/Contracts/Runtime/FrameState.php)). Целевой стек: **PHP 8.6**, **Laravel 13.44**, **PostgreSQL 19**, **Redis 7**.

---

## 1. Конкурентный и SOTA-бенчмарк (RPC Signing, PG 1-RTT, Middleware, Sharded Outbox)

### 1.1 Эталонные индустриальные паттерны

| Узел | Индустриальный SOTA-бенчмарк | Текущий разрыв в FlexCRM | Целевое решение |
|---|---|---|---|
| **Signed RPC & Error Classification** | **Stripe Internal RPC / Envoy + gRPC status codes**: аутентифицированный сервер подписывает *любой* ответ (включая 4xx `INVALID_ARGUMENT` / `FAILED_PRECONDITION`) с отдельным domain separator (`v1-response\n...`), привязанным к `request_signature`; неподписанный 502/400 от прокси/MITM классифицируется как `UNKNOWN` (retryable). | [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L59-L63) возвращает неподписанный `badRequest()` на любую ошибку `verifyRequest()`; клиент ([WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L188-L235)) превращает его в `502 Unknown (retryable: true)` → бесконечные ретраи `IntentWorker`. | Разделение на **authenticated signed `NotApplied`** (с привязкой к `request_signature`, `operation_id`, `input_hash`, `traceparent`) и **unsigned garbage** (только при отсутствии корреляционных заголовков). Read-replay закрывается через `NonceReplayStoreInterface` (`SET NX PX 65000`). |
| **PG 19 1-RTT Tx & SQL Guard** | **PgBouncer / CockroachDB / Citus**: single-pass SQL AST/lexer + прогрев каталогов RLS до `BEGIN` + 0-RTT проверки транспорта (`PDO` identity + `inTransaction`) и 1-RTT `WITH binding ... SELECT set_config(...)`. | Двойная токенизация каждого SQL ([SqlTokens.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlTokens.php) + [SqlMutationColumns.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/SqlMutationColumns.php)), +3–4 лишних RTT (`pg_backend_pid`, `pinTimeout`, `PostgresIdentity::verify`, `pg_advisory_unlock_all`), `poisoned` стирается в `finally`, cache miss в `TenantSqlGuard` маскирует `25P02`. | Единый single-pass `SqlStatementAnalyzer` в `packages/kernel`; `WeakMap<PDO, TransportHealth>` для `poisoned` и `knownBackendPid`; `statement_timeout` внутри 1-RTT CTE; batch pre-warm RLS до `BEGIN`; `PostgresIdentity::verifyOnce()` per-PDO. |
| **Request-Scoped Tenancy Middleware** | **Symfony HttpKernel / Laravel TerminableMiddleware / Nginx `X-Accel-Redirect`**: синхронное исполнение `$next($request)` внутри `try/finally` фрейма тенанта; streaming-ответы освобождают БД до отдачи байт (S04). | [ContextRequestBoundaryMiddleware.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php#L64-L102) возвращает пустой `Response 200`, откладывая `$next($request)` до `Response::send()` — ломает CORS, OTel, `TestResponse`, RFC 9457. | Синхронный `$this->boundary->handle($request, $pipeline)` (используя нативный `ContextRequestBoundary::handle()` из `axiomasoft/tenant` `1.0.0`) + RFC 9457 `application/problem+json` + detached streaming (`X-Accel-Redirect` / presigned S3 / front-controller `send()`). |
| **Transactional Outbox & Sharded Dirty-Set** | **Debezium / Temporal / BullMQ**: `EVALSHA` script caching, fair cursor-based scheduling без head-of-line starvation, DB-side `clock_timestamp()` lease check под `FOR UPDATE`, нулевые сырые exception-сообщения в БД. | `EVAL` с полной передачей Lua на каждый вызов, `maxScan = 512` (starvation при `>512` карантинных/inflight аккаунтах), `releasedelivery` не ставит `published_at`, `transition_intent_v1` не проверяет `lease_expires_at`, сырой `$error->getMessage()` в БД. | `EVALSHA` с `NOSCRIPT → SCRIPT LOAD`, lazy-прунинг карантина из `dirty` + rotating cursor `outbox:claim:cursor:{shard}`, единый `DirtySetKeySchema`, `ErrorRedactor`, lock-then-clock проверка лизы в PL/pgSQL. |

### 1.2 Критический аудит и сравнение архитектурных вариантов (A / B / C)

#### Узел 1: Подпись 4xx-ошибок Wire и Read Replay Protection
- **Сохранить:** Domain separation (`v1\n` vs `v1-response\n`), привязка ответа к `request_signature` + `status` + `JcsDigest`, `ON CONFLICT ... DO SELECT FOR NO KEY UPDATE RETURNING WITH (OLD AS prior)` в PG 19 ([WireCommandStore.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireCommandStore.php#L89-L98)), `pg_try_advisory_xact_lock(..., 6051)`.
- **Переделать:** Неподписанный `badRequest()` в `WireKernel::handle()`, отсутствие nonce replay store для read-операций, `CURLOPT_POSTFIELDS` на `GET` и отсутствие `CURLOPT_NOSIGNAL`, `ini_set('serialize_precision', '-1')`.

| Критерий | Вариант A (Рекомендован): Signed 4xx с привязкой к `request_signature` + Redis `SET NX PX` Nonce | Вариант B: Подписывать только post-auth 4xx; на pre-auth клиент доверяет HTTP 400 без подписи | Вариант C: Таблица PG `wire_read_nonces` для всех read-вызовов |
|---|---|---|---|
| **Надёжность / Security** | **Высокая**: MITM/прокси не могут подделать `NotApplied`; pre-auth 4xx подписывается ключом сервера только при валидных корреляционных заголовках (не является signing oracle из-за `v1-response` + `outcome=not_applied`). | **Низкая (уязвимость)**: любой MITM или сломанный nginx 400 заставит `IntentWorker` отменить custody (`DeadLetter`). | **Высокая**, но ломает read-only реплики и создаёт write-amplification в PG на каждый `GET`/read. |
| **Простота / DX** | Простой единый конверт `WireResponse`; нулевые изменения в `WireReceipt`. | Две ветки разбора ответов у клиента. | Сложная очистка/партиционирование таблицы nonces. |
| **Производительность** | ~1 µs HMAC; 1 Redis RTT (~0.2 ms) только в `Tx0` для read-операций. | ~1 µs. | +1 PG write TX на каждый read-запрос (деградация throughput в 3–5×). |
| **Риски** | Зависимость read replay от доступности Redis → закрывается `ReplayFailureMode::FailClosed` (default) / `LocalRingFallback`. | Пробой S05 (ложная потеря custody). | WAL bloat и блокировки на `acc_*`. |

#### Узел 2: Single-Pass SQL Guard & 1-RTT `TenantSqlTransaction`
- **Сохранить:** Строгий порядок FM-09 (`SET TRANSACTION ISOLATION LEVEL` строго первым после `BEGIN`), 1-RTT CTE с верификацией `public.tenant_binding`, `WeakMap`-кэширование per-`PDO`, запрет `U&"..."`.
- **Переделать:** Двойную токенизацию (`SqlTokens` + `SqlMutationColumns`), плоский `in_array` в `TenantSqlGuard::targets()`, отсутствие привязки `StateMachineSqlGuard` к таблице, обнуление дефолтных state-таблиц в `SqlGuardChain`, стирание `poisoned` в `finally`, лишние RTT (`pg_backend_pid()`, `pinTimeout()`, `PostgresIdentity::verify()`, `pg_advisory_unlock_all()`), дубль `TenantTransactionRunner`.

| Критерий | Вариант A (Рекомендован): Single-Pass Lexer + Lightweight Clause Parser в `kernel` + `WeakMap<PDO, TransportHealth>` | Вариант B: FFI/PECL `libpg_query` (полный C-парсер PG) | Вариант C: Оставить regex/flat-tokens и переложить защиту целиком на PG триггеры |
|---|---|---|---|
| **Надёжность** | **Высокая**: корректно различает `FROM/JOIN/INTO/UPDATE/DELETE/MERGE`, CTE, колонки и алиасы; fail-closed на `U&"..."` и `DO`/dynamic SQL. | **Максимальная** грамматическая точность PG 19. | **Низкая**: ложные срабатывания `TenantSqlGuard`, утечка `25P02`, нет PHP-side fail-fast. |
| **Простота / DX** | Чистый PHP 8.6, 0 новых C-расширений, ~260 LOC, работает в любом CLI/CI. | Требует сборки/сопровождения C-расширения `pg_query` под PHP 8.6 + PG 19 в каждом образе. | Расщепление инвариантов. |
| **Производительность** | 1 проход на запрос (~15–40 µs), 0 лишних RTT на TX. | ~5–15 µs, но FFI overhead в PHP-FPM. | +3–4 лишних RTT на транзакцию. |
| **Стоимость внедрения** | Низкая (прямая замена `SqlTokens` + `SqlMutationColumns`). | Высокая (supply-chain/SLSA/Docker/CI). | Средняя + деградация DX. |

#### Узел 3: `ContextRequestBoundaryMiddleware` и Streaming Downloads
- **Сохранить:** Использование `Tenant\Laravel\Http\ContextRequestBoundary` и `Tenant\Contracts\Runtime\Facility` / `FrameState` из `axiomasoft/tenant` `1.0.0`, `ProcessBoundary`, сброс resident state (`session` / `auth`).
- **Переделать:** Анонимный dummy `Response 200`, откладывающий `$next($request)` до `send()`; не-RFC-9457 JSON `{"code": "..."}`; мутацию `readonly`-свойств в `OrgScopeFacility::prepare()`.

| Критерий | Вариант A (Рекомендован): Синхронный `boundary->handle()` в middleware + S04 Presigned/`X-Accel-Redirect` для downloads | Вариант B: Полный перенос boundary в `public/index.php` (`$boundary->send($request, $kernel)`) | Вариант C: `TerminableMiddleware` с `enter()`/`restore()` |
|---|---|---|---|
| **Надёжность** | **Максимальная**: реальный `Response` в Laravel pipeline + `TestResponse` + нулевое удержание DB/tenant фрейма при скачивании гигабайтных файлов (S04). | **Высокая** для prod, но в Laravel Feature/HTTP тестах (`$this->get()`) `public/index.php` не выполняется — нужен отдельный test harness. | **Опасная**: при исключении между `handle()` и `terminate()` или в `ExceptionHandler` возможна утечка фрейма (`FrameLeak`). |
| **Совместимость с `axiomasoft/tenant` 1.0** | 100% нативный `ContextRequestBoundary::handle()`. | 100% нативный `ContextRequestBoundary::send()`. | Обходит `ContextRequestBoundary::dispatch()`. |
| **Масштабируемость** | PHP-FPM воркер освобождается мгновенно; Nginx/SeaweedFS отдаёт стрим. | PHP-FPM воркер и tenant-фрейм заблокированы на всё время загрузки клиента. | Риск `RuntimePoisoned`. |

---

## 2. Закалка `packages/wire` (Баги #1–#4)

### Диаграмма обработки 4xx / 5xx / Unknown в `WireProtocol`

```mermaid
sequenceDiagram
    participant W as "IntentWorker / Caller"
    participant C as "WireClient + WireProtocol"
    participant N as "Network / Proxy"
    participant K as "WireKernel (Remote Cell)"
    participant R as "NonceReplayStore (Redis)"

    W->>C: "call(op, ctx, opId, idempKey, json)"
    C->>C: "JCS canonicalize + HMAC sign (v1)"
    C->>N: "HTTP request (signed headers)"
    N->>K: "WireRequest"
    alt "Pre-auth / Post-auth WireError (4xx: invalid_json, duplicate_json_key, invalid_route, invalid_deadline, replay_detected, invalid_signature)"
        K->>K: "Verify correlation headers (opId, digest, traceparent, sig)"
        alt "Valid Wire correlation headers present"
            K-->>N: "HTTP 4xx SIGNED envelope (v1-response, outcome=not_applied, retryable=false|true)"
            N-->>C: "Signed 4xx WireResponse"
            C->>C: "Verify remoteCell HMAC + opId + input_hash + traceparent"
            C-->>W: "WireReceipt(outcome=NotApplied, retryable=false)"
            W->>W: "Transition -> DeadLetter / failureStatus (NO infinite retries)"
        else "Malformed non-Wire garbage request"
            K-->>N: "HTTP 400 unsigned RFC 9457 application/problem+json"
        end
    else "Valid signature + context"
        opt "Non-mutation read (op.mutation === false)"
            K->>R: "SET wire:nonce:v1:{local}:{issuer}:{nonce} 1 PX 65000 NX"
            alt "Already exists (Replay)"
                K-->>C: "HTTP 409 SIGNED NotApplied (error_code=replay_detected, retryable=false)"
            end
        end
        K->>K: "TenantSqlTransaction (1-RTT CTE with statement_timeout)"
        K-->>C: "HTTP 200 SIGNED envelope (outcome=applied)"
        C-->>W: "WireReceipt(outcome=Applied)"
    else "MITM / Unsigned 502 / Transport timeout"
        N-->>C: "Unsigned 502 or timeout"
        C-->>W: "WireReceipt(outcome=Unknown, status=502, retryable=true)"
        W->>W: "Keep state=Uncertain -> reconcile by operation_id"
    end
```

---

### Баг #1 `[P0]`: Unsigned 4xx превращается в retryable 502 `Unknown` (бесконечные ретраи)

- **Файлы и методы:**
  - [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L56-L81) — `WireKernel::handle()`
  - [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L99-L146), [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L180-L273) — `WireProtocol::verifyRequest()`, `verifyResponse()`, `signedRejection()`, `badRequest()`
  - [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L255-L270) — `IntentWorker::runPass()`
  - [RemoteCustodyEffectStore.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L240-L257) — `RemoteCustodyEffectStore::executeThreePhase()`
- **Причина:**
  1. `WireKernel::handle()` ловит *любой* `WireError` из `verifyRequest()` (включая `invalid_json`, `duplicate_json_key`, `content_digest_mismatch`, `invalid_route`, `invalid_deadline`, `stale_context`, `invalid_audience`, `invalid_signature`) и возвращает неподписанный `WireProtocol::badRequest($error)` (`Content-Type: application/problem+json`, без `envelope_kind: "response"` и без `signature_hmac_sha256`).
  2. `WireProtocol::verifyResponse()` отклоняет любой неподписанный ответ и возвращает `WireOutcome::Unknown` (HTTP `502`, `invalid_signature`, `retryable: true`).
  3. `IntentWorker` и `RemoteCustodyEffectStore` переводят `WireOutcome::Unknown` в `uncertain`, запуская бесконечные ретраи на детерминированный постоянный 4xx.
- **Эталонный патч (PHP 8.6):**

#### `packages/wire/src/WireProtocol.php` (фрагмент `signedRejection()`, `verifyRequest()`, `verifyResponse()`)

```php
// packages/wire/src/WireProtocol.php

/**
 * Signs a deterministic WireOutcome::NotApplied rejection bound to the caller's exact
 * request correlation headers whenever those headers are syntactically valid.
 * Falls back to unsigned RFC 9457 badRequest() only for malformed non-Wire requests.
 */
public function rejectRequest(WireRequest $request, WireError $error, ?int $remainingMs = null): WireResponse
{
    try {
        $requestSignature = $request->header($this->headers->signature()) ?? '';
        $operationId = $request->header($this->headers->operationId()) ?? '';
        $traceparent = $request->header('Traceparent') ?? '';
        $rawDigest = $request->header($this->headers->digest()) ?? '';
    } catch (WireError) {
        return $this->badRequest($error);
    }

    if (
        !WireSignatureVerifier::hasValidSyntax($requestSignature)
        || !\FlexChassis\Kernel\Identifiers\UuidV7::isValid($operationId)
        || !self::validTraceparent($traceparent)
    ) {
        return $this->badRequest($error);
    }

    try {
        $digest = new JcsDigest($rawDigest);
    } catch (InvalidArgumentException) {
        return $this->badRequest($error);
    }

    $result = $this->failure($error, $traceparent, WireOutcome::NotApplied);
    $clampedRemaining = max(0, min(WireDeadlineBudget::MAX_MS, $remainingMs ?? 0));

    $envelope = [
        'envelope_kind' => 'response',
        'operation_id' => $operationId,
        'input_hash' => $digest->value,
        'deadline_remaining_ms' => $clampedRemaining,
        'traceparent' => $traceparent,
        'outcome' => $result->outcome->value,
        'replayed' => false,
        'revision' => null,
        'data' => null,
        'problem' => $result->problem,
    ];

    // Signed with localCell's own key under the "v1-response" domain separator:
    // cannot forge a request ("v1") or an Applied receipt, and is bound to exact requestSignature.
    $signature = $this->signer->sign(
        $this->headers->localCell,
        $this->responseSigningString($requestSignature, $result->status, $envelope),
    );
    $envelope['signature_hmac_sha256'] = $signature;

    $headers = [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-store',
        $this->headers->signature() => $signature,
        $this->headers->replayed() => 'false',
    ];
    $retryAfter = $result->problem->retry_after ?? null;
    if (is_int($retryAfter)) {
        $headers['Retry-After'] = (string) $retryAfter;
    }

    return new WireResponse($result->status, $headers, json_encode($envelope, JSON_THROW_ON_ERROR));
}
```

#### `packages/wire/src/Server/WireKernel.php` (`handle()`)

```php
// packages/wire/src/Server/WireKernel.php:56-81
public function handle(WireRequest $request, WireOperation $operation, Closure $handler): WireResponse
{
    $this->requireTx0();
    try {
        $call = $this->protocol->verifyRequest($request, $operation);
    } catch (WireError $error) {
        return $this->protocol->rejectRequest($request, $error);
    }

    try {
        $scope = $this->scope($call);
        $result = $this->observeReplay($call, $scope) ?? $this->execute($call, $scope, $handler);
    } catch (TenantBindingMismatchException) {
        $result = $this->protocol->failure(self::invalidBinding(), $call->traceparent);
    } catch (WireError $error) {
        $result = $this->protocol->failure($error, $call->traceparent);
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) !== '57014') {
            throw $error;
        }
        $result = $this->protocol->failure(WireDeadlineBudget::exceeded(), $call->traceparent);
    }

    return $this->protocol->response($call, $result);
}
```

#### `packages/outbox/src/Intent/IntentWorker.php` (`lines 255-270`) и `RemoteCustodyEffectStore.php` (`lines 240-257`)

```php
// Классификация подписанного ответа: retryable=true или Unknown -> Uncertain;
// подписанный NotApplied с retryable=false (400/401/403/404/422) -> немедленно DeadLetter / failureStatus.
$problemRetryable = ($receipt->result->problem->retryable ?? null) === true;

if ($receipt->result->outcome === WireOutcome::Applied) {
    $targetState = $this->successTerminalState;
} elseif (
    $receipt->result->outcome === WireOutcome::Unknown
    || $problemRetryable
    || in_array($receipt->result->status, [408, 409, 429], true)
    || $receipt->result->status >= 500
) {
    $targetState = IntentState::Uncertain;
    $errorCode = is_string($receipt->result->problem->error_code ?? null)
        ? $receipt->result->problem->error_code
        : 'remote_outcome_uncertain';
} else {
    $targetState = IntentState::DeadLetter; // или $this->states->failureStatus в RemoteCustodyEffectStore
    $errorCode = is_string($receipt->result->problem->error_code ?? null)
        ? $receipt->result->problem->error_code
        : 'remote_rejected';
}
```

> **Различение `invalid_signature` (неправильный `kid`/ключ) vs MITM:** сервер возвращает *подписанный своим ключом* `401` `NotApplied` (`error_code: "request_signature_rejected"`, `retryable: false`). Если клиент успешно проверил подпись *сервера* на этом 401 — это подлинный отказ удалённой клетки (misconfiguration/revoked client key), а не MITM → `DeadLetter` с алертом. Если же ответ не подписан ключом сервера (MITM/502 от прокси) — `verifyResponse()` возвращает `WireOutcome::Unknown` (`502`, `error_code: "response_signature_invalid"`, `retryable: true`) → `Uncertain`.

---

### Баг #2 `[P1]`: Nonce не проверяется на replay для read-операций

- **Файлы и методы:**
  - [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L39-L51), [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L123-L133) — `WireProtocol::__construct()`, `verifyRequest()`
  - [WireSignatureVerifier.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireSignatureVerifier.php#L9-L40) — `WireSignatureVerifier::verifyContext()`, `hasValidSyntax()`
  - Новые файлы: `packages/wire/src/Signing/NonceReplayStoreInterface.php`, `packages/wire/src/Signing/RedisNonceReplayStore.php`, `packages/wire/src/Signing/InMemoryRingNonceStore.php`
- **Причина:** `WireContext::$nonce` генерируется в `WireProtocol::request()`, но `WireSignatureVerifier::verifyContext()` проверяет только `audienceCell` и временное окно `±30s`. Для read-операций (`$operation->mutation === false`) `WireCommandStore` не используется — подписанный read-запрос можно бесконечно реплеить в течение 60 секунд.
- **Эталонный патч (PHP 8.6):**

#### `packages/wire/src/Signing/NonceReplayStoreInterface.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

interface NonceReplayStoreInterface
{
    /**
     * Atomically records a Wire nonce for $ttlMs milliseconds.
     *
     * @return bool true if the nonce is fresh and newly claimed; false if already seen (replay).
     */
    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool;
}
```

#### `packages/wire/src/Signing/RedisNonceReplayStore.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use Redis;
use RuntimeException;

final readonly class RedisNonceReplayStore implements NonceReplayStoreInterface
{
    public function __construct(
        private Redis $redis,
        private string $keyPrefix = 'wire:nonce:v1',
    ) {}

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        if ($ttlMs < 1) {
            throw new RuntimeException('Nonce TTL must be positive.');
        }

        $key = $this->keyPrefix.':'.$namespace.':'.$nonce;
        $result = $this->redis->set($key, '1', ['NX', 'PX' => $ttlMs]);

        if ($result === true) {
            return true;
        }
        if ($result === false) {
            $err = $this->redis->getLastError();
            if (is_string($err) && $err !== '') {
                $this->redis->clearLastError();
                throw new RuntimeException('Redis nonce replay store error: '.$err);
            }

            return false;
        }

        throw new RuntimeException('Unexpected Redis response while claiming Wire nonce.');
    }
}
```

#### `packages/wire/src/Signing/InMemoryRingNonceStore.php` (для unit-тестов и локального режима)

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use Closure;

final class InMemoryRingNonceStore implements NonceReplayStoreInterface
{
    /** @var array<string, int> key => expiresAtNs */
    private array $seen = [];
    /** @var Closure(): int */
    private readonly Closure $nowNs;

    /** @param (Closure(): int)|null $nowNs */
    public function __construct(
        private readonly int $maxEntries = 16_384,
        ?Closure $nowNs = null,
    ) {
        $this->nowNs = $nowNs ?? static fn (): int => (int) hrtime(true);
    }

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        $now = ($this->nowNs)();
        $key = $namespace.':'.$nonce;

        if (isset($this->seen[$key]) && $this->seen[$key] > $now) {
            return false;
        }

        // Prune expired prefix (entries are inserted in near-monotonic expiry order).
        foreach ($this->seen as $k => $exp) {
            if ($exp <= $now) {
                unset($this->seen[$k]);
            } else {
                break;
            }
        }

        while (count($this->seen) >= $this->maxEntries) {
            array_shift($this->seen);
        }

        $this->seen[$key] = $now + $ttlMs * 1_000_000;

        return true;
    }
}
```

#### `packages/wire/src/Signing/WireSignatureVerifier.php` и `packages/wire/src/WireProtocol.php`

```php
// packages/wire/src/Signing/WireSignatureVerifier.php
public const int MAX_SKEW_MS = 30_000;
public const int NONCE_TTL_MS = self::MAX_SKEW_MS * 2 + 5_000; // 65s covers full ±30s skew + guard band

public static function hasValidSyntax(string $signature): bool
{
    return preg_match('/\Av1;kid=('.WireKey::ID.');sig=([0-9a-f]{64})\z/', $signature) === 1;
}

public function verifyContext(
    WireContext $context,
    string $localCell,
    int $unixMs,
    ?NonceReplayStoreInterface $nonceStore = null,
    bool $enforceNonceReplay = false,
): void {
    if ($context->audienceCell !== $localCell) {
        throw new WireError('invalid_audience', 403, 'Wire context is addressed to another cell.');
    }
    if (abs($unixMs - $context->issuedAtUnixMs) > self::MAX_SKEW_MS) {
        throw new WireError('stale_context', 401, 'Wire context timestamp is outside the allowed clock skew.', retryable: true);
    }
    if ($enforceNonceReplay) {
        if ($nonceStore === null) {
            throw new WireError('replay_guard_unavailable', 503, 'Wire read replay protection store is not configured.', retryable: true);
        }
        try {
            $namespace = $localCell.':'.$context->issuerCell;
            $fresh = $nonceStore->claimOnce($namespace, $context->nonce, self::NONCE_TTL_MS);
        } catch (\Throwable) {
            // Fail-closed on store outage (S11), retryable so caller backs off.
            throw new WireError('replay_guard_unavailable', 503, 'Wire nonce replay store is unavailable.', retryable: true);
        }
        if (!$fresh) {
            throw new WireError('replay_detected', 409, 'Wire request nonce has already been consumed.', retryable: false);
        }
    }
}
```

```php
// В WireProtocol::__construct() добавить опциональные параметры:
//   private ?NonceReplayStoreInterface $nonceStore = null,
//   private bool $requireReadReplayProtection = true,
// В WireProtocol::verifyRequest() (СТРОГО ПОСЛЕ $this->verifier->verify(...), чтобы неавторизованный клиент не мог флудить Redis!):
$this->verifier->verifyContext(
    $context,
    $this->headers->localCell,
    ($this->unixMs)(),
    $this->nonceStore,
    enforceNonceReplay: !$operation->mutation && $this->requireReadReplayProtection,
);
```

---

### Баг #3 `[P1]`: `CurlWireTransport` — риск ложного таймаута и тело в `GET`

- **Файлы и методы:**
  - [CurlWireTransport.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/CurlWireTransport.php#L30-L90) — `CurlWireTransport::send()`
  - [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L74-L97), [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L129-L132) — согласованная обработка пустого HTTP-тела для `GET`/`HEAD` (иначе `cp.entitlements.get_signed_snapshot` и `files.nodes.get_erasure_status` сломаются при проверке дайджеста!)
- **Причина:**
  1. Отсутствует `CURLOPT_NOSIGNAL => true` при использовании `CURLOPT_TIMEOUT_MS` / `CURLOPT_CONNECTTIMEOUT_MS` — на libcurl без c-ares при дедлайне `< 1000ms` срабатывает немедленный ложный `CURLE_OPERATION_TIMEDOUT`.
  2. Безусловно передаётся `CURLOPT_POSTFIELDS => $request->body` даже на `GET`/`HEAD`, что нарушает RFC 9110 §9.3.1 и вызывает отбрасывание запроса Nginx/прокси.
- **Эталонный патч (PHP 8.6):**

#### `packages/wire/src/Client/CurlWireTransport.php` (`send()`)

```php
// packages/wire/src/Client/CurlWireTransport.php:53-81
$responseHeaders = [];
$method = strtoupper($request->method);
$bodylessMethod = in_array($method, ['GET', 'HEAD'], true);

if ($bodylessMethod && $request->body !== '') {
    throw new LogicException(sprintf('HTTP %s Wire requests cannot carry a request body.', $method));
}

$options = [
    CURLOPT_HTTPHEADER => $requestHeaders,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SHARE => $this->share ??= self::initShare(),
    CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
    CURLOPT_PROXY => '',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PATH_AS_IS => true,
    CURLOPT_NOSIGNAL => true,
    CURLOPT_CONNECTTIMEOUT_MS => max(1, min(WireDeadlineBudget::CONNECT_TIMEOUT_MS, $timeoutMs)),
    CURLOPT_TIMEOUT_MS => max(1, $timeoutMs),
    CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$responseHeaders): int {
        if (str_starts_with($line, 'HTTP/')) {
            $responseHeaders = [];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower($name)][] = trim($value);
        }

        return strlen($line);
    },
];

if ($method === 'GET') {
    $options[CURLOPT_HTTPGET] = true;
} elseif ($method === 'HEAD') {
    $options[CURLOPT_NOBODY] = true;
} else {
    $options[CURLOPT_CUSTOMREQUEST] = $method;
    if ($request->body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        $options[CURLOPT_POSTFIELDS] = $request->body;
    }
}

if (!curl_setopt_array($curl, $options)) {
    throw WireTransportException::unavailable();
}
```

#### Согласование bodyless `GET`/`HEAD` в `packages/wire/src/WireProtocol.php`

```php
// В WireProtocol::request():
$bodyless = in_array($operation->method, ['GET', 'HEAD'], true);
if ($bodyless) {
    if ($json !== '' && $json !== '{}') {
        throw new InvalidArgumentException('GET/HEAD Wire operations require an empty payload.');
    }
    [$canonical, $digest] = ['{}', JcsDigest::ofCanonical('{}')];
    $wireBody = '';
} else {
    [$canonical, $digest] = $this->inspectPayload($json);
    $wireBody = $canonical;
}
// В $headers для bodyless не выставлять 'Content-Type: application/json'; вернуть new WireRequest(..., $wireBody).

// В WireProtocol::verifyRequest():
$bodyless = in_array($operation->method, ['GET', 'HEAD'], true);
if ($bodyless) {
    if ($request->body !== '') {
        throw new WireError('invalid_json', 400, 'GET/HEAD Wire requests cannot contain an HTTP body.');
    }
    [$canonical, $digest] = ['{}', JcsDigest::ofCanonical('{}')];
} else {
    [$canonical, $digest] = $this->inspectPayload($request->body);
}
```

---

### Баг #4 `[P2]`: Глобальная мутация INI в `JcsCanonicalizer`

- **Файл и метод:** [JcsCanonicalizer.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Jcs/JcsCanonicalizer.php#L42-L84) — `JcsCanonicalizer::number()` (переносится в `packages/kernel/src/Json/JcsCanonicalizer.php` при консолидации дублей).
- **Причина:** `ini_set('serialize_precision', '-1')` мутирует процесс-глобальный INI PHP, падает при отключённом `ini_set` и небезопасен при реентерабельных обработчиках ошибок.
- **Эталонный патч (чистый PHP 8.6 + `Brick\Math\BigInteger`, алгоритм Dragon4 с IEEE-754 binary64 round-to-even + точное форматирование ECMA-262 §6.1.6.1.20 / RFC 8785 §3.2.2.3, 0 `ini_set()`):**

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Json;

use Brick\Math\BigInteger;
use JsonException;

final class JcsCanonicalizer
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->serialize(StreamingJsonLexer::scan($json, $zeroFloat));
    }

    /**
     * Canonicalizes an arbitrary PHP value directly (replaces LocalPortTransactionGuard::canonicalJson()).
     */
    public function canonicalizeValue(mixed $value, bool $zeroFloat = false): string
    {
        return $this->canonicalize(
            json_encode($value, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION),
            $zeroFloat,
        );
    }

    private function serialize(mixed $value): string
    {
        if ($value instanceof JsonObject) {
            $sortKeys = [];
            foreach ($value->members as $key => $_) {
                $sortKeys[$key] = mb_convert_encoding((string) $key, 'UTF-16BE', 'UTF-8');
            }
            uasort($sortKeys, strcmp(...));

            $members = [];
            foreach ($sortKeys as $key => $_) {
                $members[] = json_encode((string) $key, self::JSON_FLAGS).':'.$this->serialize($value->members[$key]);
            }

            return '{'.implode(',', $members).'}';
        }
        if (is_array($value)) {
            return '['.implode(',', array_map($this->serialize(...), $value)).']';
        }

        return is_float($value) ? self::formatEcmaNumber($value) : json_encode($value, self::JSON_FLAGS);
    }

    /**
     * Pure RFC 8785 §3.2.2.3 / ECMA-262 Number::toString without mutating PHP INI.
     */
    public static function formatEcmaNumber(float $value): string
    {
        if (!is_finite($value)) {
            throw new JsonException('RFC 8785 forbids NaN and Infinity.');
        }
        if ($value == 0.0) {
            return '0';
        }

        $sign = $value < 0.0 ? '-' : '';
        $abs = abs($value);

        // O(1) fast path for exact safe integers in [1, 2^53)
        if ($abs < 9_007_199_254_740_992.0) {
            $asInt = (int) $abs;
            if ((float) $asInt === $abs) {
                return $sign.(string) $asInt;
            }
        }

        // Unpack IEEE-754 big-endian binary64 bits
        /** @var array{hi: int, lo: int} $bits */
        $bits = unpack('Nhi/Nlo', pack('E', $abs));
        $biasedExp = ($bits['hi'] >> 20) & 0x7FF;
        $frac = (($bits['hi'] & 0xFFFFF) << 32) | $bits['lo'];

        if ($biasedExp === 0) {
            $mantissa = $frac;
            $e2 = -1074;
            $highestBit = (int) floor(log($mantissa, 2));
        } else {
            $mantissa = (1 << 52) | $frac;
            $e2 = $biasedExp - 1075;
            $highestBit = 52;
        }

        $even = ($mantissa & 1) === 0;
        $lowerHalfStep = ($frac === 0 && $biasedExp > 1);

        // Exact Dragon4 scaled rational: value = r / s, margins = mPlus / s, mMinus / s
        if ($e2 >= 0) {
            if ($lowerHalfStep) {
                $r = BigInteger::of($mantissa)->shiftedLeft($e2 + 2);
                $s = BigInteger::of(4);
                $mPlus = BigInteger::one()->shiftedLeft($e2 + 1);
                $mMinus = BigInteger::one()->shiftedLeft($e2);
            } else {
                $r = BigInteger::of($mantissa)->shiftedLeft($e2 + 1);
                $s = BigInteger::of(2);
                $mPlus = BigInteger::one()->shiftedLeft($e2);
                $mMinus = $mPlus;
            }
        } else {
            if ($lowerHalfStep) {
                $r = BigInteger::of($mantissa)->shiftedLeft(2);
                $s = BigInteger::one()->shiftedLeft(-$e2 + 2);
                $mPlus = BigInteger::of(2);
                $mMinus = BigInteger::one();
            } else {
                $r = BigInteger::of($mantissa)->shiftedLeft(1);
                $s = BigInteger::one()->shiftedLeft(-$e2 + 1);
                $mPlus = BigInteger::one();
                $mMinus = BigInteger::one();
            }
        }

        // Estimate decimal exponent k such that value = 0.<digits> * 10^k
        $k = (int) ceil(($e2 + $highestBit) * 0.3010299956639812);
        if ($k > 0) {
            $s = $s->multipliedBy(BigInteger::of(10)->power($k));
        } elseif ($k < 0) {
            $scale = BigInteger::of(10)->power(-$k);
            $r = $r->multipliedBy($scale);
            $mPlus = $mPlus->multipliedBy($scale);
            $mMinus = $mMinus->multipliedBy($scale);
        }

        // Exact boundary adjustment (at most 1-2 iterations)
        while (true) {
            $cmp = $r->plus($mPlus)->compareTo($s);
            if ($even ? $cmp >= 0 : $cmp > 0) {
                ++$k;
                $s = $s->multipliedBy(10);
            } else {
                break;
            }
        }
        while (true) {
            $cmpLow = $r->plus($mPlus)->multipliedBy(10)->compareTo($s);
            if ($even ? $cmpLow < 0 : $cmpLow <= 0) {
                --$k;
                $r = $r->multipliedBy(10);
                $mPlus = $mPlus->multipliedBy(10);
                $mMinus = $mMinus->multipliedBy(10);
            } else {
                break;
            }
        }

        // Emit shortest round-trip significant digits with round-to-even tie breaking
        $digits = '';
        while (true) {
            $r = $r->multipliedBy(10);
            $mPlus = $mPlus->multipliedBy(10);
            $mMinus = $mMinus->multipliedBy(10);

            [$qBig, $r] = $r->quotientAndRemainder($s);
            $q = $qBig->toInt();

            $cmpLow = $r->compareTo($mMinus);
            $low = $even ? $cmpLow <= 0 : $cmpLow < 0;

            $cmpHigh = $r->plus($mPlus)->compareTo($s);
            $high = $even ? $cmpHigh >= 0 : $cmpHigh > 0;

            if (!$low && !$high) {
                $digits .= (string) $q;
                continue;
            }
            if ($low && !$high) {
                $digits .= (string) $q;
            } elseif ($high && !$low) {
                $digits .= (string) ($q + 1);
            } else {
                $tie = $r->shiftedLeft(1)->compareTo($s);
                if ($tie < 0 || ($tie === 0 && ($q & 1) === 0)) {
                    $digits .= (string) $q;
                } else {
                    $digits .= (string) ($q + 1);
                }
            }
            break;
        }

        // ECMA-262 §6.1.6.1.20 formatting: fixed for [1e-6, 1e21), scientific otherwise
        $len = strlen($digits);
        if ($len <= $k && $k <= 21) {
            return $sign.$digits.str_repeat('0', $k - $len);
        }
        if ($k > 0 && $k <= 21) {
            return $sign.substr($digits, 0, $k).'.'.substr($digits, $k);
        }
        if ($k > -6 && $k <= 0) {
            return $sign.'0.'.str_repeat('0', -$k).$digits;
        }

        $exp = $k - 1;
        $expStr = ($exp >= 0 ? 'e+' : 'e').$exp;

        return $len === 1
            ? $sign.$digits.$expStr
            : $sign.$digits[0].'.'.substr($digits, 1).$expStr;
    }
}
```

---

## 3. Закалка `packages/kernel`, `packages/runtime` и `OrgScopeFacility` (Баги #5–#13)

### Flowchart: Single-Pass `SqlGuardChain`

```mermaid
flowchart LR
    SQL["Raw SQL Query"] --> V["PostgresIdentity::verifyOnce(PDO) [WeakMap cache, 0 RTT after 1st query]"]
    V --> PW["TenantSqlGuard::warmUpIfIdle(Connection, PDO) [1 batch query before BEGIN]"]
    PW --> LEX["SqlStatementAnalyzer::analyze(SQL) [SINGLE PASS: Lexer + Clause AST]"]
    LEX --> ANA["SqlStatementAnalysis (cteNames, tableReferences, mutations)"]
    ANA --> TGT["TenantSqlGuard::targets(Connection, Analysis, searchPath) [FROM/JOIN/INTO/UPDATE/DELETE/MERGE only]"]
    TGT -->|"targets != []"| CTX["TenantSqlGuard::context(Connection) + ScopeAncestrySqlGuard::assertAllowed()"]
    TGT -->|"targets == []"| FSM
    CTX --> FSM["StateMachineSqlGuard::assertAnalysisAllowed(Analysis, Connection, mergedProtectedTables)"]
    FSM -->|"Check exact (schema?, table) against active frame"| RLS["TenantSqlGuard::assertAllowed(Connection, Context, Targets) [re-throw 25P02, never mask]"]
    RLS --> EXEC["Execute SQL on PG 19"]
```

### Таблица сокращения RTT на 1 транзакцию (до vs после)

| Этап жизненного цикла транзакции | До (RTT) | После (RTT) | За счёт чего убрано |
|---|---:|---:|---|
| `ConnectionHygiene::resetAll()` (вход/выход) | `2` (`DISCARD ALL` + `pg_advisory_unlock_all()`) | `1` (`DISCARD ALL` [+ `set_config` только если нужен]) | В PG 19 `DISCARD ALL` уже вызывает `UnlockAllSessions()`. |
| `PostgresIdentity::verify()` в `SafeTenantRuntime` | `1` на *каждую* TX | `0` (1 раз на жизнь `PDO` в `WeakMap`) | Кеширование per-`PDO` (`PostgresIdentity::verifyOnce()`). |
| `TenantSqlGuard` metadata lookup (N таблиц) | до `N` внутри TX (риск `25P02`) | `0` внутри TX (`1` batch-запрос на старт `PDO`) | Batch pre-warm `pg_class`/`pg_attribute` до `BEGIN`. |
| `BEGIN` + `SET TRANSACTION ISOLATION` + 1-RTT CTE | `2` (`BEGIN` + CTE; или `3` при `ISOLATION`) | `1–2` (`BEGIN` [+ `SET TRANSACTION`] + CTE с `statement_timeout`) | `WireKernel::pinTimeout()` удалён; `statement_timeout` внутри 1-RTT CTE (`TenantContextStatement`). |
| Проверка `pg_backend_pid()` перед `COMMIT` (+2 во вложенных) | `1` (+2 per savepoint) | `0` (в штатном пути; `PDO` id + `inTransaction` + `depth` = 0 RTT; `backend_pid` сравнивается из CTE следующего TX) | Отказ от избыточного `SELECT pg_backend_pid()` перед `COMMIT`; сохраняется явный `assertSameBackend()` и `strictPidProbeOnCommit`. |
| **Итого на 1 корневую Wire/Tenant TX (warm PDO)** | **6–8 RTT** | **2–3 RTT (`BEGIN` + CTE + `COMMIT`)** | **−60% сетевых RTT на каждую транзакцию** |

---

### Единый Single-Pass SQL-лексер и анализатор (`packages/kernel/src/Database/Sql/`)

Заменяет дубли [SqlMutationColumns.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/SqlMutationColumns.php) (`kernel`) и [SqlTokens.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlTokens.php) (`runtime`).

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database\Sql;

final readonly class SqlTableReference
{
    public function __construct(
        public ?string $schema,
        public string $table,
        public string $clause, // 'from'|'join'|'into'|'update'|'delete'|'merge'|'truncate'|'lock'|'copy'
    ) {}

    public function qualified(): string
    {
        return $this->schema !== null ? $this->schema.'.'.$this->table : $this->table;
    }
}

final readonly class SqlColumnMutation
{
    /** @param list<string> $columns */
    public function __construct(
        public ?string $schema,
        public string $table,
        public array $columns,
    ) {}

    public function qualified(): string
    {
        return $this->schema !== null ? $this->schema.'.'.$this->table : $this->table;
    }
}

final readonly class SqlStatementAnalysis
{
    /**
     * @param list<string> $cteNames
     * @param list<SqlTableReference> $tableReferences
     * @param list<SqlColumnMutation> $mutations
     */
    public function __construct(
        public array $cteNames,
        public array $tableReferences,
        public array $mutations,
    ) {}
}
```

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database\Sql;

use FlexChassis\Kernel\Database\DirectStateMutationException;

final class SqlStatementAnalyzer
{
    private const string TOKEN_PATTERN = <<<'REGEX'
        ~\G(?:\s+|--[^\r\n]*|/\*|[Uu]&"(?:""|[^"]++)*+"|[Uu]&'(?:''|[^\']++)*+'|[Ee]'(?:\\.|''|[^'\\]++)*+'|'(?:''|[^\']++)*+'|"(?:""|[^"]++)*+"|\$(?:[a-zA-Z_][a-zA-Z_0-9]*)?\$|[a-zA-Z_\x80-\xff][a-zA-Z_0-9$\x80-\xff]*|.)~s
        REGEX;

    public static function analyze(string $sql): SqlStatementAnalysis
    {
        $tokens = self::tokenize($sql);
        $count = count($tokens);
        $cteNames = [];
        $tableRefs = [];
        $mutations = [];

        $i = 0;
        while ($i < $count) {
            $tok = $tokens[$i];

            // 1. CTE declarations: WITH [RECURSIVE] cte_name [(cols)] AS [NOT] [MATERIALIZED] (...)
            if ($tok === 'with') {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'recursive') {
                    ++$pos;
                }
                while ($pos < $count && self::isIdentifierToken($tokens[$pos])) {
                    $cteName = strtolower(self::unquoteIdentifier($tokens[$pos]));
                    $look = $pos + 1;
                    // Optional column list
                    if (($tokens[$look] ?? null) === '(') {
                        $look = self::skipBalancedParens($tokens, $look);
                    }
                    if (($tokens[$look] ?? null) === 'as') {
                        $cteNames[$cteName] = true;
                        ++$look;
                        if (($tokens[$look] ?? null) === 'not') {
                            ++$look;
                        }
                        if (($tokens[$look] ?? null) === 'materialized') {
                            ++$look;
                        }
                        if (($tokens[$look] ?? null) === '(') {
                            // Do NOT skip the CTE body — its inner SELECT/UPDATE/DELETE must still be inspected!
                            // Stop CTE header loop only after matching closing ')' + ','
                            $endBody = self::skipBalancedParens($tokens, $look);
                            if (($tokens[$endBody] ?? null) === ',') {
                                // Track comma-chained CTE name at $endBody + 1 via secondary pass below
                                $pos = $endBody + 1;
                                continue;
                            }
                        }
                    }
                    break;
                }
                ++$i;
                continue;
            }

            // 2. FROM / JOIN (ignore EXTRACT(... FROM ...) and TRIM(... FROM ...))
            if ($tok === 'from' || $tok === 'join') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($tok === 'from' && self::isInsideExtractOrTrim($tokens, $i)) {
                    ++$i;
                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                if (($tokens[$pos] ?? null) === 'lateral') {
                    ++$pos;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, $tok);
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    // Handle comma-separated tables in FROM a, b (only for FROM)
                    if ($tok === 'from') {
                        $scan = self::skipTableAlias($tokens, $next);
                        while (($tokens[$scan] ?? null) === ',') {
                            $cPos = $scan + 1;
                            if (($tokens[$cPos] ?? null) === 'only') {
                                ++$cPos;
                            }
                            [$cRef, $cNext] = self::readTableReference($tokens, $cPos, 'from');
                            if ($cRef === null) {
                                break;
                            }
                            $tableRefs[] = $cRef;
                            $scan = self::skipTableAlias($tokens, $cNext);
                        }
                    }
                }
                ++$i;
                continue;
            }

            // 3. DELETE FROM [ONLY] <table>
            if ($tok === 'delete' && ($tokens[$i + 1] ?? null) === 'from') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, 'delete');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                }
                $i = max($i + 1, $next);
                continue;
            }

            // 4. UPDATE [ONLY] <table> [[AS] alias] SET ...
            if ($tok === 'update') {
                $prev = $i > 0 ? $tokens[$i - 1] : null;
                if ($prev === 'do' || $prev === 'then' || $prev === 'for') {
                    ++$i;
                    continue;
                }
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $pos] = self::readTableReference($tokens, $pos, 'update');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    if (($tokens[$pos] ?? null) === '*') {
                        ++$pos;
                    }
                    $pos = self::skipTableAlias($tokens, $pos, stopOn: ['set']);
                    if (($tokens[$pos] ?? null) === 'set') {
                        [$cols, $nextPos] = self::parseSetAssignments($tokens, $pos + 1);
                        if ($cols !== []) {
                            $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                        }
                        $i = $nextPos;
                        continue;
                    }
                }
                ++$i;
                continue;
            }

            // 5. INSERT INTO <table> ... [ON CONFLICT ... DO UPDATE SET ...]
            if ($tok === 'insert' && ($tokens[$i + 1] ?? null) === 'into') {
                [$ref, $pos] = self::readTableReference($tokens, $i + 2, 'into');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $depth = 0;
                    for ($j = $pos; $j < $count; ++$j) {
                        if ($tokens[$j] === '(') {
                            ++$depth;
                        } elseif ($tokens[$j] === ')') {
                            $depth = max(0, $depth - 1);
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif (
                            $depth === 0
                            && $tokens[$j] === 'do'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set'
                        ) {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
                ++$i;
                continue;
            }

            // 6. MERGE INTO [ONLY] <table> ... WHEN ... THEN UPDATE SET ...
            if ($tok === 'merge' && ($tokens[$i + 1] ?? null) === 'into') {
                $pos = $i + 2;
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $pos] = self::readTableReference($tokens, $pos, 'merge');
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                    $depth = 0;
                    for ($j = $pos; $j < $count; ++$j) {
                        if ($tokens[$j] === '(') {
                            ++$depth;
                        } elseif ($tokens[$j] === ')') {
                            $depth = max(0, $depth - 1);
                        } elseif ($depth === 0 && $tokens[$j] === ';') {
                            break;
                        } elseif (
                            $depth === 0
                            && $tokens[$j] === 'then'
                            && ($tokens[$j + 1] ?? null) === 'update'
                            && ($tokens[$j + 2] ?? null) === 'set'
                        ) {
                            [$cols, $nextPos] = self::parseSetAssignments($tokens, $j + 3);
                            if ($cols !== []) {
                                $mutations[] = new SqlColumnMutation($ref->schema, $ref->table, $cols);
                            }
                            $j = $nextPos - 1;
                        }
                    }
                }
                ++$i;
                continue;
            }

            // 7. TRUNCATE [TABLE] [ONLY] <table> / LOCK [TABLE] [ONLY] <table> / COPY <table>
            if ($tok === 'truncate' || $tok === 'lock' || $tok === 'copy') {
                $pos = $i + 1;
                if (($tokens[$pos] ?? null) === 'table') {
                    ++$pos;
                }
                if (($tokens[$pos] ?? null) === 'only') {
                    ++$pos;
                }
                [$ref, $next] = self::readTableReference($tokens, $pos, $tok);
                if ($ref !== null) {
                    $tableRefs[] = $ref;
                }
                ++$i;
                continue;
            }

            ++$i;
        }

        // Filter out unqualified references to CTE names declared in this statement
        $filteredRefs = [];
        foreach ($tableRefs as $ref) {
            if ($ref->schema === null && isset($cteNames[$ref->table])) {
                continue;
            }
            $filteredRefs[] = $ref;
        }

        return new SqlStatementAnalysis(array_keys($cteNames), $filteredRefs, $mutations);
    }

    /** @return list<string> */
    public static function tokenize(string $sql): array
    {
        $tokens = [];
        $offset = 0;
        $length = strlen($sql);

        while ($offset < $length) {
            if (preg_match(self::TOKEN_PATTERN, $sql, $match, offset: $offset) !== 1) {
                throw new DirectStateMutationException('Cannot tokenize SQL statement.');
            }
            $token = $match[0];
            $offset += strlen($token);

            if ($token === '/*') {
                $depth = 1;
                while ($depth > 0 && preg_match('~/\*|\*/~', $sql, $comment, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    [$delimiter, $position] = $comment[0];
                    $offset = $position + 2;
                    $depth += $delimiter === '/*' ? 1 : -1;
                }
                if ($depth > 0) {
                    throw new DirectStateMutationException('Unterminated SQL block comment rejected.');
                }
                continue;
            }
            if (trim($token) === '' || str_starts_with($token, '--')) {
                continue;
            }
            if ($token[0] === '$' && strlen($token) >= 2) {
                $end = strpos($sql, $token, $offset);
                if ($end === false) {
                    throw new DirectStateMutationException('Unterminated dollar-quoted string rejected.');
                }
                $offset = $end + strlen($token);
                $tokens[] = "''";
                continue;
            }
            if (strlen($token) >= 3 && ($token[0] === 'u' || $token[0] === 'U') && $token[1] === '&') {
                if ($token[2] === '"') {
                    throw new DirectStateMutationException('Unicode escaped SQL identifiers (U&"...") are forbidden.');
                }
                $tokens[] = "''";
                continue;
            }
            if ($token[0] === "'" || (strlen($token) > 1 && $token[1] === "'" && ($token[0] === 'e' || $token[0] === 'E'))) {
                $tokens[] = "''";
                continue;
            }

            $tokens[] = $token[0] === '"' ? $token : strtolower($token);
        }

        return $tokens;
    }

    /**
     * @param list<string> $tokens
     * @return array{0: ?SqlTableReference, 1: int}
     */
    private static function readTableReference(array $tokens, int $pos, string $clause): array
    {
        // Subquery or function-only expression e.g. FROM (SELECT ...)
        if (!isset($tokens[$pos]) || $tokens[$pos] === '(' || !self::isIdentifierToken($tokens[$pos])) {
            return [null, $pos];
        }

        $first = strtolower(self::unquoteIdentifier($tokens[$pos]));
        ++$pos;

        if (($tokens[$pos] ?? null) === '.' && isset($tokens[$pos + 1]) && self::isIdentifierToken($tokens[$pos + 1])) {
            $second = strtolower(self::unquoteIdentifier($tokens[$pos + 1]));
            $pos += 2;
            // Function call in FROM schema.func(...) is not a table relation
            if (($tokens[$pos] ?? null) === '(') {
                return [null, $pos];
            }

            return [new SqlTableReference($first, $second, $clause), $pos];
        }

        // Set-returning function e.g. FROM unnest(...)
        if (($tokens[$pos] ?? null) === '(') {
            return [null, $pos];
        }

        return [new SqlTableReference(null, $first, $clause), $pos];
    }

    /**
     * @param list<string> $tokens
     * @param list<string> $stopOn
     */
    private static function skipTableAlias(array $tokens, int $pos, array $stopOn = []): int
    {
        $clauseStops = [
            'where', 'join', 'inner', 'left', 'right', 'full', 'cross', 'natural',
            'on', 'using', 'group', 'order', 'having', 'limit', 'offset', 'union',
            'intersect', 'except', 'returning', 'set', 'values', 'for', 'window', ';', ')', ',',
            ...$stopOn,
        ];
        if (($tokens[$pos] ?? null) === 'as' && isset($tokens[$pos + 1])) {
            return $pos + 2;
        }
        if (isset($tokens[$pos]) && !in_array($tokens[$pos], $clauseStops, true) && self::isIdentifierToken($tokens[$pos])) {
            return $pos + 1;
        }

        return $pos;
    }

    /** @param list<string> $tokens */
    private static function isInsideExtractOrTrim(array $tokens, int $fromIndex): bool
    {
        $depth = 0;
        for ($k = $fromIndex - 1; $k >= max(0, $fromIndex - 16); --$k) {
            if ($tokens[$k] === ')') {
                ++$depth;
            } elseif ($tokens[$k] === '(') {
                if ($depth === 0) {
                    $fn = $tokens[$k - 1] ?? null;

                    return in_array($fn, ['extract', 'trim', 'substring', 'overlay', 'position'], true);
                }
                --$depth;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private static function skipBalancedParens(array $tokens, int $openIndex): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($k = $openIndex; $k < $count; ++$k) {
            if ($tokens[$k] === '(') {
                ++$depth;
            } elseif ($tokens[$k] === ')') {
                --$depth;
                if ($depth === 0) {
                    return $k + 1;
                }
            }
        }

        return $count;
    }

    /**
     * @param list<string> $tokens
     * @return array{0: list<string>, 1: int}
     */
    private static function parseSetAssignments(array $tokens, int $start): array
    {
        // Идентично проверенной логике SqlMutationColumns::parseSetAssignments() с поддержкой SET (a, b) = (...) и col[idx] = ...
        $columns = [];
        $count = count($tokens);
        $i = $start;
        $expectTarget = true;
        $depth = 0;

        while ($i < $count) {
            $tok = $tokens[$i];
            if ($depth === 0 && in_array($tok, ['from', 'where', 'returning', 'when', ';', ')'], true)) {
                break;
            }
            if ($expectTarget && $depth === 0) {
                if ($tok === '(') {
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] !== ')') {
                        if (self::isIdentifierToken($tokens[$j])) {
                            $columns[] = strtolower(self::unquoteIdentifier($tokens[$j]));
                        }
                        ++$j;
                    }
                    $i = $j + 1;
                    if (($tokens[$i] ?? null) === '=') {
                        ++$i;
                    }
                    $expectTarget = false;
                    continue;
                }
                if (self::isIdentifierToken($tok)) {
                    $col = strtolower(self::unquoteIdentifier($tok));
                    $j = $i + 1;
                    while ($j < $count && $tokens[$j] === '[') {
                        $bDepth = 1;
                        ++$j;
                        while ($j < $count && $bDepth > 0) {
                            $bDepth += $tokens[$j] === '[' ? 1 : ($tokens[$j] === ']' ? -1 : 0);
                            ++$j;
                        }
                    }
                    if (($tokens[$j] ?? null) === '=') {
                        $columns[] = $col;
                        $i = $j + 1;
                        $expectTarget = false;
                        continue;
                    }
                }
            }
            if ($tok === '(') {
                ++$depth;
            } elseif ($tok === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($tok === ',' && $depth === 0) {
                $expectTarget = true;
            }
            ++$i;
        }

        return [$columns, $i];
    }

    public static function isIdentifierToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }
        if ($token[0] === '"') {
            return true;
        }

        return preg_match('/\A[a-z_][a-z0-9_$]*\z/', $token) === 1;
    }

    public static function unquoteIdentifier(string $identifier): string
    {
        return $identifier[0] === '"'
            ? str_replace('""', '"', substr($identifier, 1, -1))
            : $identifier;
    }
}
```

---

### Баг #5 `[P0]`: `StateMachineSqlGuard` не привязывает активный гард к `$entityType` / таблице (обход FSM), игнорирует `$gucName` и мутирует `private static`

- **Файл и методы:** [StateMachineSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/StateMachineSqlGuard.php#L16-L238) — `runGuarded()`, `enter()`, `leave()`, `assertQueryAllowed()`
- **Причина:**
  1. `$entityType` сохраняется в стеке (строка 83), но **никогда не проверяется** — строка 172 пропускает *любую* SQL-мутацию на `$db`, если открыт хотя бы один `StateMachine::fire()`. Переход сделки в `crm.crm_deals` открывает raw `UPDATE tasks.tsk_tasks SET status = ...`.
  2. `leave()` (строка 96) полностью игнорирует `$gucName`.
  3. Экземплярные методы мутируют `private static $connectionStacks` и `private static $localStack` (строки 20–24), ломая изоляцию между инстансами.
- **Эталонный патч (PHP 8.6):**

#### `packages/kernel/src/Database/StateMachineSqlGuard.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use FlexChassis\Kernel\Database\Sql\SqlStatementAnalysis;
use FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;
use WeakMap;

final class StateMachineSqlGuard
{
    public const string DEFAULT_GUC_NAME = 'app.fsm_guard_token';

    /** @var array<string, list<string>> */
    public const array DEFAULT_PROTECTED_TABLES = [
        '*' => ['status', 'stage_id', 'state'],
    ];

    /**
     * Instance-scoped per-connection frame stack (ZERO static global state).
     *
     * @var WeakMap<ConnectionInterface, list<array{
     *     entityType: string,
     *     allowedTables: non-empty-list<string>,
     *     token: string,
     *     gucName: string,
     *     previousToken: string,
     * }>>
     */
    private WeakMap $connectionStacks;

    /** @var list<array{entityType: string, allowedTables: non-empty-list<string>, token: string, gucName: string}> */
    private array $localStack = [];

    public function __construct()
    {
        $this->connectionStacks = new WeakMap();
    }

    /**
     * @template TReturn
     * @param non-empty-list<string> $allowedTables Exact table(s) authorized for this transition (e.g. ['crm.crm_deals']); '*' is forbidden.
     * @param callable(string): TReturn $callback
     * @return TReturn
     */
    public function runGuarded(
        string $entityType,
        array $allowedTables,
        callable $callback,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): mixed {
        $token = bin2hex(random_bytes(16));
        $this->enter($entityType, $allowedTables, $token, $db, $gucName);

        $failed = false;
        try {
            return $callback($token);
        } catch (Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            $this->leave($db, $gucName, $token, $failed);
        }
    }

    /** @param non-empty-list<string> $allowedTables */
    public function enter(
        string $entityType,
        array $allowedTables,
        string $token,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): void {
        if ($entityType === '' || $token === '' || $gucName === '') {
            throw new DirectStateMutationException('StateMachineSqlGuard requires non-empty entityType, token, and gucName.');
        }

        $normalizedTables = self::normalizeAllowedTables($allowedTables);

        if ($db !== null) {
            if (!TransactionState::isOpen($db)) {
                throw new DirectStateMutationException('Database-backed state transition must execute inside an active transaction.');
            }

            $row = $db->selectOne(
                <<<'SQL'
                    WITH previous AS MATERIALIZED (
                        SELECT pg_catalog.current_setting(CAST(? AS text), true) AS token
                    )
                    SELECT previous.token AS previous_token,
                           pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token
                      FROM previous
                    SQL,
                [$gucName, $gucName, $token],
                false,
            );

            $stack = $this->connectionStacks[$db] ?? [];
            $stack[] = [
                'entityType' => $entityType,
                'allowedTables' => $normalizedTables,
                'token' => $token,
                'gucName' => $gucName,
                'previousToken' => (string) (((array) $row)['previous_token'] ?? ''),
            ];
            $this->connectionStacks[$db] = $stack;

            return;
        }

        $this->localStack[] = [
            'entityType' => $entityType,
            'allowedTables' => $normalizedTables,
            'token' => $token,
            'gucName' => $gucName,
        ];
    }

    public function leave(
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
        ?string $expectedToken = null,
        bool $unwinding = false,
    ): void {
        if ($db !== null) {
            $stack = $this->connectionStacks[$db] ?? [];
            $frame = array_pop($stack);
            if ($frame === null) {
                return;
            }
            if ($stack === []) {
                unset($this->connectionStacks[$db]);
            } else {
                $this->connectionStacks[$db] = $stack;
            }

            if ($frame['gucName'] !== $gucName || ($expectedToken !== null && !hash_equals($frame['token'], $expectedToken))) {
                if (!$unwinding) {
                    throw new DirectStateMutationException(sprintf(
                        'StateMachineSqlGuard mismatched leave(): expected GUC "%s", got "%s".',
                        $frame['gucName'],
                        $gucName,
                    ));
                }
            }

            if (TransactionState::isOpen($db)) {
                try {
                    $db->selectOne(
                        'SELECT pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token',
                        [$frame['gucName'], $frame['previousToken']],
                        false,
                    );
                } catch (Throwable $e) {
                    if (!$unwinding && !self::isAbortedTransactionError($e)) {
                        throw $e;
                    }
                }
            }

            return;
        }

        $frame = array_pop($this->localStack);
        if ($frame !== null && !$unwinding && (
            $frame['gucName'] !== $gucName || ($expectedToken !== null && !hash_equals($frame['token'], $expectedToken))
        )) {
            throw new DirectStateMutationException('StateMachineSqlGuard local stack mismatch on leave().');
        }
    }

    public function isActive(?ConnectionInterface $db = null): bool
    {
        return $this->currentToken($db) !== null;
    }

    public function currentToken(?ConnectionInterface $db = null): ?string
    {
        $stack = $db !== null ? ($this->connectionStacks[$db] ?? []) : $this->localStack;

        return $stack === [] ? null : $stack[array_key_last($stack)]['token'];
    }

    /** @param array<string, list<string>> $protectedTables */
    public function protectConnection(Connection $db, array $protectedTables = self::DEFAULT_PROTECTED_TABLES): void
    {
        $db->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use ($protectedTables): void {
            $this->assertQueryAllowed($sql, $connection, $protectedTables);
        });
    }

    /** @param array<string, list<string>> $protectedTables */
    public function assertQueryAllowed(
        string $sql,
        ?ConnectionInterface $db = null,
        array $protectedTables = self::DEFAULT_PROTECTED_TABLES,
    ): void {
        $this->assertAnalysisAllowed(SqlStatementAnalyzer::analyze($sql), $db, $protectedTables);
    }

    /**
     * Single-pass entrypoint used by SqlGuardChain (zero re-tokenization).
     *
     * @param array<string, list<string>> $protectedTables
     */
    public function assertAnalysisAllowed(
        SqlStatementAnalysis $analysis,
        ?ConnectionInterface $db = null,
        array $protectedTables = self::DEFAULT_PROTECTED_TABLES,
    ): void {
        if ($analysis->mutations === []) {
            return;
        }

        $activeFrame = $this->activeFrame($db);

        foreach ($analysis->mutations as $mutation) {
            $qualified = $mutation->qualified();
            $protectedCols = $this->resolveProtectedColumns($mutation->schema, $mutation->table, $protectedTables);
            if ($protectedCols === []) {
                continue;
            }

            $mutatedProtected = array_values(array_intersect($mutation->columns, $protectedCols));
            if ($mutatedProtected === []) {
                continue;
            }

            // Strictly authorize ONLY the exact table bound to the active top frame!
            if ($activeFrame !== null && self::frameAuthorizesTable($activeFrame['allowedTables'], $mutation->schema, $mutation->table)) {
                continue;
            }

            throw new DirectStateMutationException(sprintf(
                'Direct SQL mutation of protected state column "%s.%s" outside authorized StateMachine::fire() for this table is forbidden.',
                $qualified,
                $mutatedProtected[0],
            ));
        }
    }

    /** @return ?array{entityType: string, allowedTables: non-empty-list<string>, token: string, gucName: string} */
    private function activeFrame(?ConnectionInterface $db): ?array
    {
        if ($db !== null) {
            if (!TransactionState::isOpen($db)) {
                return null;
            }
            $stack = $this->connectionStacks[$db] ?? [];

            return $stack === [] ? null : $stack[array_key_last($stack)];
        }

        return $this->localStack === [] ? null : $this->localStack[array_key_last($this->localStack)];
    }

    /** @param non-empty-list<string> $allowedTables */
    private static function frameAuthorizesTable(array $allowedTables, ?string $schema, string $table): bool
    {
        $qualified = $schema !== null ? $schema.'.'.$table : null;

        foreach ($allowedTables as $allowed) {
            if ($qualified !== null && $allowed === $qualified) {
                return true;
            }
            if ($schema === null) {
                // Unqualified SQL table matches either exact unqualified registration or the table suffix of schema.table
                if ($allowed === $table || str_ends_with($allowed, '.'.$table)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $allowedTables
     * @return non-empty-list<string>
     */
    private static function normalizeAllowedTables(array $allowedTables): array
    {
        if ($allowedTables === []) {
            throw new DirectStateMutationException('StateMachineSqlGuard requires at least one explicit allowed table.');
        }
        $out = [];
        foreach ($allowedTables as $table) {
            $normalized = strtolower(trim($table));
            if ($normalized === '' || $normalized === '*' || preg_match('/\A[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?\z/', $normalized) !== 1) {
                throw new DirectStateMutationException(sprintf('Invalid allowed table "%s" for StateMachineSqlGuard.', $table));
            }
            $out[] = $normalized;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param array<string, list<string>> $protectedTables
     * @return list<string>
     */
    private function resolveProtectedColumns(?string $schema, string $table, array $protectedTables): array
    {
        $qualified = $schema !== null ? $schema.'.'.$table : $table;
        $columns = array_merge(
            $protectedTables['*'] ?? [],
            $protectedTables[$qualified] ?? [],
            $protectedTables[$table] ?? [],
        );

        return array_values(array_unique(array_map('strtolower', $columns)));
    }

    private static function isAbortedTransactionError(Throwable $e): bool
    {
        return (string) $e->getCode() === '25P02' || str_contains($e->getMessage(), '25P02');
    }
}
```

> В `RuntimeServiceProvider::register()` зарегистрировать `$this->app->singleton(StateMachineSqlGuard::class)` (чтобы `SqlGuardChain` и все `StateMachine` получали один инстанс из DI). В `StateMachine::__construct()` добавить параметр `private array $allowedTables` (например, в `GuardedSalesStateMachine` передаётся `[$entity->table()]`, т.е. `['crm.crm_deals']`).

---

### Баг #6 `[P0]`: `StateMachine::extractState()` падает на Eloquent-моделях (`__call`)

- **Файл и метод:** [StateMachine.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/StateMachine/StateMachine.php#L78-L118) — `StateMachine::extractState()`
- **Причина:** `is_callable([$entity, $method])` на строке 90 возвращает `true` для любого имени метода у классов с `__call()` (включая все `Illuminate\Database\Eloquent\Model`), из-за чего вызывается `$entity->currentState()` вместо чтения свойства `$entity->status`. Кроме того, `get_object_vars($entity)` не видит динамические атрибуты через `__isset()`/`__get()`.
- **Эталонный патч (PHP 8.6, 0 импортов `Illuminate\Database\Eloquent\*` → S17 чист):**

```php
// packages/kernel/src/StateMachine/StateMachine.php
private function extractState(object $entity): string
{
    if ($this->stateReader !== null) {
        $state = ($this->stateReader)($entity);
        if (!is_string($state) || $state === '') {
            throw new InvalidArgumentException('Configured stateReader must return a non-empty state string.');
        }

        return $state;
    }

    foreach (['currentState', 'status', 'state', 'getStatus', 'getState'] as $method) {
        if (!method_exists($entity, $method)) {
            continue;
        }
        $ref = new \ReflectionMethod($entity, $method);
        if (!$ref->isPublic() || $ref->isStatic() || $ref->getNumberOfRequiredParameters() > 0) {
            continue;
        }
        $value = $entity->{$method}();
        if (($resolved = self::normalizeStateValue($value)) !== null) {
            return $resolved;
        }
    }

    // 1) Declared / dynamic public properties
    $publicProps = get_object_vars($entity);
    foreach (['status', 'state'] as $property) {
        if (array_key_exists($property, $publicProps) && ($resolved = self::normalizeStateValue($publicProps[$property])) !== null) {
            return $resolved;
        }
    }

    // 2) Magic-accessible properties (e.g. ORM models using __isset/__get without importing Eloquent in kernel)
    foreach (['status', 'state'] as $property) {
        if (isset($entity->{$property}) && ($resolved = self::normalizeStateValue($entity->{$property})) !== null) {
            return $resolved;
        }
    }

    throw new InvalidArgumentException(sprintf(
        'Unable to determine current state for entity %s; provide a stateReader or expose status/state.',
        $entity::class,
    ));
}

private static function normalizeStateValue(mixed $value): ?string
{
    if ($value instanceof \BackedEnum) {
        $raw = (string) $value->value;

        return $raw !== '' ? $raw : null;
    }

    return is_string($value) && $value !== '' ? $value : null;
}
```

---

### Баг #7 `[P0]`: `SqlGuardChain` по умолчанию защищает НОЛЬ state-таблиц

- **Файл и метод:** [SqlGuardChain.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlGuardChain.php#L21-L61) — `SqlGuardChain::attach()`, `protectState()`
- **Причина:** Строка 56 передаёт `$this->stateTables[$db->getName() ?? ''] ?? []` — пустой массив `[]` затирает дефолтную защиту `StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES = ['*' => ['status', 'stage_id', 'state']]`. Дополнительно `implode(' ', $tokens)` вызывает повторную токенизацию каждого SQL-запроса.
- **Эталонный патч (PHP 8.6):**

```php
// packages/runtime/src/SqlGuardChain.php
final class SqlGuardChain
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $attached;

    /** @var array<string, array<string, list<string>>> */
    private array $stateTables = [];

    /** @var array<string, bool> */
    private array $wildcardDisabled = [];

    public function __construct(
        private readonly ScopeAncestrySqlGuard $ancestry,
        private readonly StateMachineSqlGuard $stateMachine,
        private readonly TenantSqlGuard $tenant,
    ) {
        $this->attached = new WeakMap();
    }

    /** @param list<string> $columns */
    public function protectState(string $connection, string $table, array $columns): void
    {
        $normalized = strtolower(trim($table));
        $existing = $this->stateTables[$connection][$normalized] ?? [];
        $this->stateTables[$connection][$normalized] = array_values(array_unique([
            ...$existing,
            ...array_map('strtolower', $columns),
        ]));
    }

    public function attach(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql' || isset($this->attached[$connection])) {
            return;
        }
        $this->attached[$connection] = true;

        $connection->beforeExecuting(function (string $sql, array $bindings, Connection $db): void {
            if ($db->pretending()) {
                return;
            }
            $this->verify($db);

            // SINGLE PASS SQL ANALYSIS (replaces SqlTokens + SqlMutationColumns)
            $analysis = \FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer::analyze($sql);

            $context = $this->tenant->activeContextOrNull($db);
            $targets = $this->tenant->targets($db, $analysis, $context?->searchPath->schemas);
            if ($targets !== []) {
                $context ??= $this->tenant->context($db); // Fail-closed if scoped table touched outside TX
                $this->ancestry->assertAllowed($context);
            }

            $connName = $db->getName() ?? '';
            $protected = $this->effectiveProtectedTables($connName);
            $this->stateMachine->assertAnalysisAllowed($analysis, $db, $protected);

            if ($targets !== [] && $context !== null) {
                $this->tenant->assertAllowed($db, $context, $targets);
            }
        });
    }

    /** @return array<string, list<string>> */
    private function effectiveProtectedTables(string $connectionName): array
    {
        $configured = $this->stateTables[$connectionName] ?? [];
        if ($this->wildcardDisabled[$connectionName] ?? false) {
            return $configured;
        }

        $merged = StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES;
        foreach ($configured as $table => $cols) {
            $merged[$table] = array_values(array_unique([...($merged[$table] ?? []), ...$cols]));
        }

        return $merged;
    }

    private function verify(Connection $db): void
    {
        $database = $db->getDatabaseName();
        $username = $db->getConfig('username');
        if ($database === '' || !is_string($username) || $username === '') {
            throw new RuntimeException('A named PostgreSQL database and explicit login role are required.');
        }

        $pdos = [$db->getPdo()];
        if ($db->getRawReadPdo() !== null) {
            $pdos[] = $db->getReadPdo();
        }

        $restricted = str_ends_with($username, '_runtime') || str_ends_with($username, '_worker');
        foreach ($pdos as $pdo) {
            PostgresIdentity::verifyOnce($pdo, $database, $username, $restricted);
            $this->tenant->warmUpIfIdle($db, $pdo);
        }
    }
}
```

---

### Баг #8 `[P0]`: `ContextRequestBoundaryMiddleware` ломает Laravel middleware pipeline и RFC 9457

- **Файлы и методы:**
  - [ContextRequestBoundaryMiddleware.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php#L23-L104) — `handle()`, `send()`
  - [RecoveryGenerationFence.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/RecoveryGenerationFence.php#L34-L37) — `render()`
- **Причина:**
  1. `handle()` возвращает пустой dummy `Response` (HTTP 200) и откладывает выполнение `$next($request)` до `Response::send()`. Внешние middleware (CORS, OTel, заголовки безопасности) и Laravel HTTP-тесты (`TestResponse`) видят пустой 200 вместо реального ответа.
  2. Ошибки (`ContextDenied`, `ScopeRequired`, `BindingMismatch`, `StaleIncarnation`, `StaleRoute`, `ContextUnavailable`, `RecoveryGenerationFence`) отдаются как `{"code":"TENANT_CONTEXT_DENIED"}` (`application/json`) вместо RFC 9457 `application/problem+json`.

#### Диаграмма: Обычный JSON-запрос vs Streaming Download (S04)

```mermaid
sequenceDiagram
    participant Client
    participant OuterMW as "Outer Middleware (CORS / OTel / Headers)"
    participant CBM as "ContextRequestBoundaryMiddleware"
    participant B as "Tenant\Laravel\Http\ContextRequestBoundary"
    participant Ctrl as "Controller / DocumentVault"
    participant PG as "PostgreSQL 19 (acc_*)"
    participant Edge as "Nginx X-Accel-Redirect / S3 Presigned"

    Note over Client,Ctrl: "Path A: Standard JSON / API Request"
    Client->>OuterMW: "HTTP GET /api/v1/deals"
    OuterMW->>CBM: "handle($request, $next)"
    CBM->>B: "boundary->handle($request, $pipeline)"
    B->>Ctrl: "runtime->run(selection, tenant:http, fn() => $next($request))"
    Ctrl->>PG: "TenantSqlTransaction (1-RTT CTE -> query -> COMMIT)"
    Ctrl-->>B: "Real JsonResponse (200/201/422)"
    B-->>CBM: "Real Response (tenant frame restored & verified)"
    CBM-->>OuterMW: "Real Response (with status & headers)"
    OuterMW-->>Client: "CORS + OTel + Real Response"

    Note over Client,Edge: "Path B: Streaming Download (S04-compliant, 0 DB TX during stream)"
    Client->>OuterMW: "HTTP GET /api/v1/files/{id}/download"
    OuterMW->>CBM: "handle($request, $next)"
    CBM->>B: "boundary->handle($request, $pipeline)"
    B->>Ctrl: "Inside tenant frame"
    Ctrl->>PG: "Verify ACL + Legal Hold + fetch object key (COMMIT TX)"
    Ctrl->>Ctrl: "Sign short-lived S3 presigned URL or internal X-Accel-Redirect"
    Ctrl-->>B: "Regular Response (200 + X-Accel-Redirect OR 307 Location)"
    B-->>CBM: "Tenant frame closed & connections idle BEFORE streaming bytes"
    CBM-->>OuterMW: "Response"
    OuterMW-->>Edge: "Nginx streams bytes directly from SeaweedFS/S3"
    Edge-->>Client: "Binary file stream (0 PHP-FPM / PG hold time)"
```

- **Эталонный патч (PHP 8.6):**

#### `packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Http;

use Closure;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Http\ContextRequestBoundary;

final readonly class ContextRequestBoundaryMiddleware
{
    public function __construct(
        private ContextRequestBoundary $boundary,
        private string $problemTypePrefix = 'urn:app:error:',
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (
            in_array($request->getPathInfo(), ['/up', '/ready'], true)
            && in_array($request->method(), ['GET', 'HEAD'], true)
        ) {
            return $next($request);
        }

        $pipeline = new class($next) implements Kernel {
            public function __construct(private readonly Closure $next) {}

            public function handle($request): Response
            {
                return ($this->next)($request);
            }

            public function bootstrap(): void {}

            public function terminate($request, $response): void {}

            public function getApplication(): never
            {
                throw new \LogicException('The HTTP pipeline already has an application.');
            }
        };

        try {
            // Synchronous execution inside TenantRuntime::run(): returns the REAL Response
            // to outer middleware (CORS, OTel, security headers, HTTP tests).
            return $this->boundary->handle($request, $pipeline);
        } catch (RecoveryGenerationFence) {
            return self::problem(
                $request,
                $this->problemTypePrefix,
                'fenced_recovery_generation',
                'Fenced recovery generation',
                503,
                'Tenant database recovery generation is fenced; retry after route refresh.',
                retryable: true,
            );
        } catch (ContextDenied|ScopeRequired) {
            return self::problem(
                $request,
                $this->problemTypePrefix,
                'tenant_context_denied',
                'Tenant context denied',
                403,
                'A valid tenant isolation context is required for this request.',
                retryable: false,
            );
        } catch (BindingMismatch|StaleIncarnation|StaleRoute|ContextUnavailable) {
            return self::problem(
                $request,
                $this->problemTypePrefix,
                'tenant_binding_unavailable',
                'Tenant binding unavailable',
                503,
                'Tenant routing or database binding could not be verified.',
                retryable: true,
            );
        } catch (TenantFailure $failure) {
            // Raised by ContextRequestBoundary::handle() if a controller attempts to return
            // an unmanaged StreamedResponse/BinaryFileResponse that would escape the tenant frame.
            return self::problem(
                $request,
                $this->problemTypePrefix,
                'streaming_response_requires_detached_transfer',
                'Streaming response not permitted inside tenant frame',
                500,
                'Streaming downloads must release the tenant frame via presigned redirect or X-Accel-Redirect.',
                retryable: false,
            );
        }
    }

    public static function problem(
        ?Request $request,
        string $typePrefix,
        string $errorCode,
        string $title,
        int $status,
        string $detail,
        bool $retryable,
    ): JsonResponse {
        $traceparent = $request?->header('Traceparent');
        $traceId = is_string($traceparent) && preg_match('/\A00-(?!0{32}-)([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $traceparent, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return new JsonResponse(
            data: [
                'type' => $typePrefix.$errorCode,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
                'error_code' => $errorCode,
                'retryable' => $retryable,
                'trace_id' => $traceId,
            ],
            status: $status,
            headers: [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ],
        );
    }
}
```

#### `packages/runtime/src/Tenancy/RecoveryGenerationFence.php` (`render()`)

```php
public function render(string $typePrefix = 'urn:app:error:', ?\Illuminate\Http\Request $request = null): JsonResponse
{
    return \FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware::problem(
        $request,
        $typePrefix,
        'fenced_recovery_generation',
        'Fenced recovery generation',
        503,
        'Tenant database recovery generation is fenced.',
        retryable: true,
    );
}
```

---

### Баг #9 `[P1]`: `TenantSqlTransaction` стирает `poisoned` и делает лишние RTT (+ `WireKernel`, `SafeTenantRuntime`, `ConnectionHygiene`, `TenantTransactionRunner`)

- **Файлы и методы:**
  - [TenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantSqlTransaction.php#L84-L255) — `run()`, `assertConnectionIntact()`
  - [TenantTransactionRunner.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantTransactionRunner.php#L15-L118) — дубль, сливается с `TenantSqlTransaction`
  - [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L92-L189) — `observeReplay()`, `runCommand()`, удалить `pinTimeout()`
  - [SafeTenantRuntime.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SafeTenantRuntime.php#L23-L39) — `run()`
  - [PostgresIdentity.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/PostgresIdentity.php#L12-L38) — добавить `verifyOnce()`
  - [ConnectionHygiene.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ConnectionHygiene.php#L49-L72) — `resetAll()`
- **Причина:**
  1. `TenantSqlTransaction.php:162` ставит `poisoned => true`, но `finally` (строка 167) тут же вызывает `unset($frames[$db])`, позволяя следующей транзакции переиспользовать отравленный `PDO`. Аналогично `TenantTransactionRunner.php:75` обнуляет `$this->poisoned = false` в `finally`.
  2. `SELECT pg_catalog.pg_backend_pid()` выполняется на каждый `COMMIT` и дважды на каждый вложенный savepoint.
  3. `WireKernel::pinTimeout()` шлёт лишний `SET LOCAL statement_timeout`, хотя `TenantContextStatement` уже задаёт его в 1-RTT CTE.
  4. `SafeTenantRuntime::run()` вызывает `PostgresIdentity::verify()` без кэша на каждой TX.
  5. `ConnectionHygiene::resetAll()` шлёт `pg_advisory_unlock_all()` сразу после `DISCARD ALL`.
- **Эталонный патч (PHP 8.6):**

#### `packages/kernel/src/Database/TenantSqlTransaction.php` (ключевая архитектура с `WeakMap<PDO, TransportHealth>` и слиянием `TenantTransactionRunner`)

```php
// packages/kernel/src/Database/TenantSqlTransaction.php
final class TenantSqlTransaction
{
    /**
     * Transport health persists across transactions on the SAME PDO handle until explicit
     * ConnectionHygiene::resetAll() / clearTransportHealth($pdo) succeeds!
     *
     * @var WeakMap<PDO, array{knownBackendPid: ?int, poisoned: bool}>|null
     */
    private static ?WeakMap $transportHealth = null;

    /**
     * Active transaction stack frames keyed by ConnectionInterface.
     *
     * @var WeakMap<ConnectionInterface, array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdo: ?PDO,
     *     pdoId: ?int,
     *     backendPid: int,
     *     depth: int,
     * }>|null
     */
    private static ?WeakMap $frames = null;

    public static function isPoisoned(PDO $pdo): bool
    {
        return (self::transportHealth()[$pdo]['poisoned'] ?? false) === true;
    }

    public static function markPoisoned(PDO $pdo): void
    {
        $health = self::transportHealth();
        $entry = $health[$pdo] ?? ['knownBackendPid' => null, 'poisoned' => false];
        $entry['poisoned'] = true;
        $health[$pdo] = $entry;
    }

    /** Called strictly by ConnectionHygiene::resetAll() after DISCARD ALL succeeds. */
    public static function clearPoison(PDO $pdo): void
    {
        $health = self::transportHealth();
        if (isset($health[$pdo])) {
            $entry = $health[$pdo];
            $entry['poisoned'] = false;
            $health[$pdo] = $entry;
        }
    }

    /**
     * Unified transaction entrypoint supporting both standard 1-RTT ScopeContext CTE
     * and custom host initializers (replacing TenantTransactionRunner).
     *
     * @template TReturn
     * @param callable(ConnectionInterface, ScopeContext): TReturn $fn
     * @param (callable(PDO): array{context: ScopeContext, backendPid: int})|null $customInitializer
     * @param (callable(ConnectionInterface): ?int)|null $backendPidProbe
     * @return TReturn
     */
    public static function run(
        ConnectionInterface $db,
        ?ScopeContext $ctx,
        callable $fn,
        ?IsolationLevel $isolation = null,
        bool $readOnly = false,
        ?callable $backendPidProbe = null,
        bool $strictPidProbeOnCommit = false,
        ?callable $customInitializer = null,
    ): mixed {
        $frames = self::frames();
        $initialPdo = self::extractPdo($db);
        if ($initialPdo !== null && self::isPoisoned($initialPdo)) {
            throw new TenantConnectionLostException(
                'Cannot reuse a poisoned PDO handle; reset via ConnectionHygiene or disconnect first.'
            );
        }

        // --- Nested savepoint branch ---
        if (TransactionState::isOpen($db) || isset($frames[$db])) {
            $activeFrame = $frames[$db] ?? null;
            if ($activeFrame === null) {
                throw new TenantContextSwitchException('Cannot enter TenantSqlTransaction inside an unmanaged open transaction.');
            }
            if ($ctx !== null && !$activeFrame['context']->matchesTransactionIdentity($ctx)) {
                throw new TenantContextSwitchException('Cannot switch tenant, scope, or active role inside an open TenantSqlTransaction.');
            }
            if ($isolation !== null && $isolation !== $activeFrame['isolation']) {
                throw new TenantContextSwitchException('Cannot change isolation level inside a nested TenantSqlTransaction.');
            }
            if ($readOnly !== $activeFrame['readOnly']) {
                throw new TenantContextSwitchException('Cannot change read-only mode inside a nested TenantSqlTransaction.');
            }

            // 0-RTT fast integrity check (PDO identity + inTransaction + depth)
            self::assertConnectionIntact($db, $backendPidProbe, queryBackendPid: $strictPidProbeOnCommit || $backendPidProbe !== null);

            $db->beginTransaction();
            $activeFrame['depth']++;
            $frames[$db] = $activeFrame;

            try {
                $result = $fn($db, $activeFrame['context']);
                self::assertConnectionIntact($db, $backendPidProbe, queryBackendPid: $strictPidProbeOnCommit || $backendPidProbe !== null);
                $db->commit();

                return $result;
            } catch (Throwable $e) {
                if ($e instanceof TenantConnectionLostException && $activeFrame['pdo'] !== null) {
                    self::markPoisoned($activeFrame['pdo']);
                }
                self::safeRollBack($db, $activeFrame['depth'] - 1, $activeFrame['pdo']);
                throw $e;
            } finally {
                if (isset($frames[$db])) {
                    $current = $frames[$db];
                    $current['depth'] = max(1, $current['depth'] - 1);
                    $frames[$db] = $current;
                }
            }
        }

        // --- Root transaction branch ---
        $db->beginTransaction();
        $boundPdo = self::extractPdo($db);
        $initialPdoId = $boundPdo !== null ? spl_object_id($boundPdo) : null;

        try {
            $effectiveIsolation = $isolation ?? ($readOnly ? IsolationLevel::RepeatableRead : null);
            // FM-09 ORDER: SET TRANSACTION strictly first after BEGIN
            if ($effectiveIsolation !== null) {
                $db->statement($effectiveIsolation->statement($readOnly));
            }

            if ($customInitializer !== null) {
                if ($boundPdo === null) {
                    throw new TenantConnectionLostException('Custom initializer requires an active PDO instance.');
                }
                ['context' => $resolvedCtx, 'backendPid' => $backendPid] = $customInitializer($boundPdo);
            } else {
                if ($ctx === null) {
                    throw new \InvalidArgumentException('ScopeContext is required when no customInitializer is supplied.');
                }
                ['sql' => $cteSql, 'bindings' => $bindings] = TenantContextStatement::build($ctx);
                $row = $db->selectOne($cteSql, $bindings, false);
                if (!self::isBindingOk($row)) {
                    throw new TenantBindingMismatchException(sprintf(
                        'Tenant binding verification failed for account "%s" and incarnation "%s".',
                        $ctx->accountId,
                        $ctx->incarnation,
                    ));
                }
                $backendPid = self::extractBackendPid($row) ?? 0;
                $resolvedCtx = $ctx;
            }

            $currentPdo = self::extractPdo($db);
            $currentPdoId = $currentPdo !== null ? spl_object_id($currentPdo) : null;
            if ($initialPdoId !== null && $currentPdoId !== $initialPdoId) {
                if ($boundPdo !== null) {
                    self::markPoisoned($boundPdo);
                }
                if ($currentPdo !== null) {
                    self::markPoisoned($currentPdo);
                }
                throw new TenantConnectionLostException('PDO drifted during TenantSqlTransaction initialization.');
            }
            if ($backendPid < 1) {
                if ($currentPdo !== null) {
                    self::markPoisoned($currentPdo);
                }
                throw new TenantConnectionLostException('Could not identify PG backend PID during initialization.');
            }

            // Cross-TX silent reconnect detection at 0 extra RTT via WeakMap<PDO, TransportHealth>
            if ($currentPdo !== null) {
                $health = self::transportHealth();
                $prevPid = $health[$currentPdo]['knownBackendPid'] ?? null;
                if ($prevPid !== null && $prevPid !== $backendPid) {
                    self::markPoisoned($currentPdo);
                    throw new TenantConnectionLostException(sprintf(
                        'Silent PG backend PID change on reused PDO (previous %d, current %d).',
                        $prevPid,
                        $backendPid,
                    ));
                }
                $health[$currentPdo] = ['knownBackendPid' => $backendPid, 'poisoned' => false];
            }

            $frames[$db] = [
                'context' => $resolvedCtx,
                'isolation' => $effectiveIsolation,
                'readOnly' => $readOnly,
                'pdo' => $currentPdo,
                'pdoId' => $currentPdoId,
                'backendPid' => $backendPid,
                'depth' => 1,
            ];

            $result = $fn($db, $resolvedCtx);

            // 0-RTT integrity check on happy path (1-RTT only if probe/strict mode requested)
            self::assertConnectionIntact($db, $backendPidProbe, queryBackendPid: $strictPidProbeOnCommit || $backendPidProbe !== null);
            $db->commit();

            return $result;
        } catch (Throwable $e) {
            if ($e instanceof TenantConnectionLostException) {
                $pdoToPoison = $frames[$db]['pdo'] ?? $boundPdo ?? self::extractPdo($db);
                if ($pdoToPoison !== null) {
                    self::markPoisoned($pdoToPoison); // SURVIVES finally unset($frames[$db])!
                }
            }
            self::safeRollBack($db, 0, $frames[$db]['pdo'] ?? $boundPdo);
            throw $e;
        } finally {
            unset($frames[$db]);
        }
    }

    private static function assertConnectionIntact(
        ConnectionInterface $db,
        ?callable $backendPidProbe = null,
        bool $queryBackendPid = false,
    ): void {
        $frame = self::frames()[$db] ?? null;
        if ($frame === null || ($frame['pdo'] !== null && self::isPoisoned($frame['pdo']))) {
            throw new TenantConnectionLostException('No intact TenantSqlTransaction frame found.');
        }

        try {
            $pdo = self::extractPdo($db);
            if ($frame['pdoId'] !== null && ($pdo === null || spl_object_id($pdo) !== $frame['pdoId'])) {
                throw new TenantConnectionLostException('Mid-transaction PDO object drift detected.');
            }
            if ($db->transactionLevel() !== $frame['depth'] || ($pdo !== null && !$pdo->inTransaction())) {
                throw new TenantConnectionLostException('Underlying connection lost its expected transaction level.');
            }

            if ($queryBackendPid) {
                $currentPid = $backendPidProbe !== null
                    ? $backendPidProbe($db)
                    : self::extractBackendPid($db->selectOne('SELECT pg_catalog.pg_backend_pid() AS backend_pid', [], false));
                if ($currentPid === null || $currentPid !== $frame['backendPid']) {
                    throw new TenantConnectionLostException('PostgreSQL backend PID drifted mid-transaction.');
                }
                if (self::extractPdo($db) !== $pdo || $db->transactionLevel() !== $frame['depth']
                    || ($pdo !== null && !$pdo->inTransaction())) {
                    throw new TenantConnectionLostException('Connection drifted during backend PID probe.');
                }
            }
        } catch (Throwable $e) {
            if ($frame['pdo'] !== null) {
                self::markPoisoned($frame['pdo']);
            }
            if ($e instanceof TenantConnectionLostException) {
                throw $e;
            }
            throw new TenantConnectionLostException('Failed to verify active tenant transaction connection.', 0, $e);
        }
    }
}
```

#### Устранение лишних RTT в `WireKernel`, `ScopeContext`, `PostgresIdentity`, `SafeTenantRuntime`, `ConnectionHygiene`

```php
// 1) packages/kernel/src/Scope/ScopeContext.php — добавить wither для 1-RTT statement_timeout:
public function withStatementTimeoutMs(?int $statementTimeoutMs): self
{
    if ($this->statementTimeoutMs === $statementTimeoutMs) {
        return $this;
    }

    return new self(
        gucPrefix: $this->gucPrefix,
        accountId: $this->accountId,
        incarnation: $this->incarnation,
        scopeId: $this->scopeId,
        scopeMode: $this->scopeMode,
        visibleScopeIds: $this->visibleScopeIds,
        actorId: $this->actorId,
        activeRoleId: $this->activeRoleId,
        searchPath: $this->searchPath,
        extensionGucs: $this->extensionGucs,
        activeRoleSlug: $this->activeRoleSlug,
        scopeGucNoun: $this->scopeGucNoun,
        scopeDescriptor: $this->scopeDescriptor,
        binding: $this->binding,
        verifyBinding: $this->verifyBinding,
        statementTimeoutMs: $statementTimeoutMs,
    );
}

// 2) packages/wire/src/Server/WireKernel.php — удалить pinTimeout(), передавать таймаут в ScopeContext (0 лишних RTT):
private function observeReplay(WireCall $call, ScopeContext $scope): ?WireResult
{
    if (!$call->operation->mutation) {
        return null;
    }
    $scoped = $scope->withStatementTimeoutMs($call->deadline->statementTimeoutMs());

    return TenantSqlTransaction::readOnly($this->db, $scoped, fn (ConnectionInterface $db): ?WireResult => $this->store->observeReplay($db, $call));
}
// В runCommand(): $scoped = $scope->withStatementTimeoutMs($timeoutMs); и удалить $this->pinTimeout(...).

// 3) packages/runtime/src/PostgresIdentity.php — кэш per-PDO в WeakMap:
final class PostgresIdentity
{
    /** @var WeakMap<PDO, string>|null */
    private static ?WeakMap $verified = null;

    public static function verifyOnce(PDO $pdo, string $database, string $login, bool $restricted = false): void
    {
        self::$verified ??= new WeakMap();
        $key = $database."\0".$login."\0".($restricted ? '1' : '0');
        if ((self::$verified[$pdo] ?? null) === $key) {
            return;
        }
        self::verify($pdo, $database, $login, $restricted);
        self::$verified[$pdo] = $key;
    }
}

// 4) packages/runtime/src/SafeTenantRuntime.php:35:
// Заменить PostgresIdentity::verify(...) на:
PostgresIdentity::verifyOnce($connection->getPdo(), $connection->getDatabaseName(), $username, restricted: true);

// 5) packages/runtime/src/ConnectionHygiene.php:56-67 — убрать дубль pg_advisory_unlock_all() и сбрасывать poison:
if ($pdo->exec('DISCARD ALL') === false) {
    throw new RuntimePoisonedException('PostgreSQL session reset failed.', self::POISON_EXIT);
}
\FlexChassis\Kernel\Database\TenantSqlTransaction::clearPoison($pdo);
```

---

### Баг #10 `[P1]`: `TenantSqlGuard` — ложные срабатывания, коллизии схем и маскировка `25P02`

- **Файл и методы:** [TenantSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/TenantSqlGuard.php#L44-L114) — `targets()`, `warmUpIfIdle()`, `assertAllowed()`
- **Причина:**
  1. `targets()` ищет имя таблицы через `in_array($target['table'], $tokens, true)` по всем токенам запроса — срабатывает на алиасы, колонки, CTE и игнорирует схему (`schema_a.items` конфликтует с `schema_b.items`).
  2. При cache miss в `assertAllowed()` (строка 94) выполняется запрос в `pg_catalog.pg_class` на живом `$pdo` внутри транзакции — если TX уже в состоянии `25P02` (aborted), исходная ошибка затирается `LogicException('Scoped table lacks verified RLS metadata.')`.
- **Эталонный патч (PHP 8.6):**

```php
// packages/runtime/src/TenantSqlGuard.php
public function activeContextOrNull(Connection $connection): ?ScopeContext
{
    if (!\FlexChassis\Kernel\Database\TransactionState::isOpen($connection)) {
        return null;
    }

    return $this->contexts[$connection] ?? null;
}

/**
 * Batch pre-warms RLS metadata for all registered tables on $connection BEFORE entering a transaction (0 RTT inside TX).
 */
public function warmUpIfIdle(Connection $connection, PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        return;
    }
    $name = $connection->getName() ?? '';
    $registered = $this->tables[$name] ?? [];
    if ($registered === []) {
        return;
    }

    $cached = $this->metadata[$pdo] ?? [];
    $missing = [];
    foreach ($registered as $target) {
        $key = implode("\0", [$name, $target['schema'], $target['table'], $target['column']]);
        if (!array_key_exists($key, $cached)) {
            $missing[$key] = $target;
        }
    }
    if ($missing === []) {
        return;
    }

    $schemas = '{'.implode(',', array_column($missing, 'schema')).'}';
    $tables = '{'.implode(',', array_column($missing, 'table')).'}';
    $columns = '{'.implode(',', array_column($missing, 'column')).'}';

    $stmt = $pdo->prepare(<<<'SQL'
        SELECT n.nspname AS schema_name, t.relname AS table_name, a.attname AS column_name, a.attnotnull AS required
          FROM pg_catalog.unnest(CAST(? AS text[]), CAST(? AS text[]), CAST(? AS text[])) AS req(s, tbl, col)
          JOIN pg_catalog.pg_namespace n ON n.nspname = req.s
          JOIN pg_catalog.pg_class t ON t.relnamespace = n.oid AND t.relname = req.tbl
          JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid AND a.attname = req.col
         WHERE a.attnum > 0 AND NOT a.attisdropped
           AND t.relrowsecurity AND t.relforcerowsecurity
        SQL);
    if ($stmt !== false && $stmt->execute([$schemas, $tables, $columns])) {
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_bool($row['required'] ?? null)) {
                $k = implode("\0", [$name, (string) $row['schema_name'], (string) $row['table_name'], (string) $row['column_name']]);
                $cached[$k] = $row['required'];
            }
        }
        $this->metadata[$pdo] = $cached;
    }
}

/**
 * Matches ONLY actual table references from FROM/JOIN/INTO/UPDATE/DELETE/MERGE/TRUNCATE/LOCK/COPY,
 * respecting schema qualification and active search_path (no false positives on columns/aliases/CTEs).
 *
 * @param list<string>|null $searchPath
 * @return list<array{schema: string, table: string, column: string}>
 */
public function targets(Connection $connection, \FlexChassis\Kernel\Database\Sql\SqlStatementAnalysis $analysis, ?array $searchPath = null): array
{
    $name = $connection->getName() ?? '';
    $registered = $this->tables[$name] ?? [];
    if ($registered === [] || $analysis->tableReferences === []) {
        return [];
    }

    $matched = [];
    foreach ($analysis->tableReferences as $ref) {
        if ($ref->schema !== null) {
            $fq = $ref->schema.'.'.$ref->table;
            if (isset($registered[$fq])) {
                $matched[$fq] = $registered[$fq];
            }
            continue;
        }

        // Unqualified table name: resolve by search_path order if known, otherwise fail-closed across matching schemas.
        if ($searchPath !== null) {
            foreach ($searchPath as $schema) {
                $fq = $schema.'.'.$ref->table;
                if (isset($registered[$fq])) {
                    $matched[$fq] = $registered[$fq];
                    break;
                }
            }
        } else {
            foreach ($registered as $fq => $target) {
                if ($target['table'] === $ref->table) {
                    $matched[$fq] = $target;
                }
            }
        }
    }

    return array_values($matched);
}

/** @param list<array{schema: string, table: string, column: string}> $targets */
public function assertAllowed(Connection $connection, ScopeContext $context, array $targets): void
{
    $pdo = $connection->getPdo();
    $cached = $this->metadata[$pdo] ?? [];
    foreach ($targets as ['schema' => $schema, 'table' => $table, 'column' => $column]) {
        if ($context->scopeDescriptor->columnName() !== $column) {
            throw new LogicException('Scope descriptor does not match the registered table.');
        }
        $key = implode("\0", [$connection->getName() ?? '', $schema, $table, $column]);
        if (!array_key_exists($key, $cached)) {
            try {
                $probe = $pdo->prepare(<<<'SQL'
                    SELECT a.attnotnull AS required
                      FROM pg_catalog.pg_class t
                      JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                      JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid
                     WHERE n.nspname = ? AND t.relname = ? AND a.attname = ?
                       AND a.attnum > 0 AND NOT a.attisdropped
                       AND t.relrowsecurity AND t.relforcerowsecurity
                    SQL);
                $executed = $probe !== false && $probe->execute([$schema, $table, $column]);
            } catch (\PDOException $e) {
                // NEVER mask 25P02 (current transaction is aborted) as missing RLS metadata!
                if (($e->errorInfo[0] ?? $e->getCode()) === '25P02') {
                    throw $e;
                }
                throw new LogicException('Scoped table lacks verified RLS metadata.', 0, $e);
            }

            if (!$executed) {
                $sqlState = $probe !== false ? ($probe->errorCode() ?? $pdo->errorCode()) : $pdo->errorCode();
                if ($sqlState === '25P02') {
                    throw new \PDOException('Current transaction is aborted (25P02).', 0);
                }
                throw new LogicException('Scoped table lacks verified RLS metadata.');
            }

            $metadata = $probe->fetch(PDO::FETCH_ASSOC);
            if (!is_array($metadata) || !is_bool($required = $metadata['required'] ?? null)) {
                throw new LogicException('Scoped table lacks verified RLS metadata.');
            }
            $cached[$key] = $required;
            $this->metadata[$pdo] = $cached;
        }
        if ($context->scopeId === null && ($cached[$key] || !$context->scopeDescriptor->allowsNullableScope())) {
            throw new LogicException('Registered table requires a non-null scope.');
        }
    }
}
```

---

### Баг #11 `[P1]`: `ScopeContext` отвергает вложенные TX из-за порядка `visibleScopeIds`

- **Файл и метод:** [ScopeContext.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Scope/ScopeContext.php#L116-L124), [ScopeContext.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Scope/ScopeContext.php#L181-L184) — `ScopeContext::__construct()`, `matchesTransactionIdentity()`
- **Причина:** `$this->visibleScopeIds` дедуплицируется через `array_unique()`, но **не сортируется** (в отличие от `extensionGucs`, где вызывается `ksort()` на строке 139). `['a', 'b']` и `['b', 'a']` дают неравные массивы в `transactionIdentity()`, бросая `TenantContextSwitchException`.
- **Эталонный патч (PHP 8.6):**

```php
// packages/kernel/src/Scope/ScopeContext.php:116-124
$normalizedVisible = [];
foreach ($visibleScopeIds as $visibleId) {
    if (!is_string($visibleId) || preg_match(self::ARRAY_ELEMENT_PATTERN, $visibleId) !== 1) {
        throw new InvalidArgumentException('visibleScopeIds entries must be safe scalar identifiers.');
    }
    $normalizedVisible[] = $visibleId;
}
$normalizedVisible = array_values(array_unique($normalizedVisible, SORT_STRING));
sort($normalizedVisible, SORT_STRING);
$this->visibleScopeIds = $normalizedVisible;
```

---

### Баг #12 `[P1]`: `OrgScopeFacility` мутирует `readonly`-свойства в `prepare()`

- **Файл и метод:** [OrgScopeFacility.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/OrgScopeFacility.php#L40-L124) — `OrgScopeFacility::prepare()`, `activate()`, `restore()`, `verify()`
- **Причина:** `final readonly class OrgScopeFacility` объявляет неинициализированные `readonly`-свойства `$isolation`, `$resource`, `$recoveryGeneration` и присваивает их в `prepare()` (строки 89–91). При повторном входе / переиспользовании инстанса PHP 8.6 бросает фатальный `Error: Cannot modify readonly property`.
- **Эталонный патч (PHP 8.6 — перенос универсального `ScopeFacility` + `ActiveScopeFrame` в `packages/runtime/src/Tenancy/`):**

#### `packages/runtime/src/Tenancy/ActiveScopeFrame.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Tenant\Data\Context\IsolationContext;
use Tenant\Laravel\Data\ResourceDescriptor;

final readonly class ActiveScopeFrame
{
    public function __construct(
        public IsolationContext $isolation,
        public ResourceDescriptor $resource,
        public string $recoveryGeneration,
    ) {}
}
```

#### `packages/runtime/src/Tenancy/ScopeFacility.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use Illuminate\Container\Container;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\IsolationContext;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Data\ResourceDescriptor;

/**
 * Stateless, frame-reentrant Tenant Facility.
 * Stores all per-frame data strictly inside FrameState (ZERO property mutation on $this).
 */
final readonly class ScopeFacility implements Facility
{
    private const string STATE_PREVIOUS = 'previous';
    private const string STATE_CURRENT = 'current';

    /** @param Closure(IsolationContext): void $validateIsolation */
    public function __construct(
        private Container $app,
        private ConnectionHygiene $hygiene,
        private string $activeBindingKey,
        private Closure $validateIsolation,
        private string $databaseCapability = 'tenant:database',
    ) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $previous = $this->app->bound($this->activeBindingKey) ? $this->app->make($this->activeBindingKey) : null;
        $state->put(self::STATE_PREVIOUS, $previous);
        $state->put(self::STATE_CURRENT, null);

        if ($context->candidate()->kind !== 'active') {
            return;
        }

        $isolation = $context->candidate()->context;
        if (!$isolation instanceof IsolationContext) {
            throw new ContextDenied();
        }
        ($this->validateIsolation)($isolation);

        $access = $context->require(new CapabilityId($this->databaseCapability));
        if (!$access instanceof ResourceDescriptor) {
            throw new ContextDenied();
        }

        $generation = $access->options['recovery_generation'] ?? null;
        RecoveryGenerationFence::assertMatches(
            $generation,
            $access->options['signed_route']['recovery_generation'] ?? null,
        );

        /** @var string $generation */
        $state->put(self::STATE_CURRENT, new ActiveScopeFrame($isolation, $access, $generation));
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->app->forgetInstance($this->activeBindingKey);
        $current = $state->get(self::STATE_CURRENT);
        if ($current instanceof ActiveScopeFrame) {
            $this->app->instance($this->activeBindingKey, $current);
        }
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        $this->app->forgetInstance($this->activeBindingKey);
        $previous = $state->get(self::STATE_PREVIOUS);
        if ($previous instanceof ActiveScopeFrame) {
            $this->app->instance($this->activeBindingKey, $previous);
        }

        try {
            $this->hygiene->assertIdle();
        } catch (RuntimePoisonedException $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        $active = $this->app->bound($this->activeBindingKey) ? $this->app->make($this->activeBindingKey) : null;
        if ($active !== $state->get(self::STATE_PREVIOUS)) {
            throw new RuntimePoisoned();
        }
    }
}
```

> В [OrgScopeFacility.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/OrgScopeFacility.php) остаётся тонкий фабричный обвязочный класс, создающий `ScopeFacility` с `activeBindingKey: self::ACTIVE` и `validateIsolation: static fn (IsolationContext $i) => OrgScopeExtensionDecoder::requiredScope($i)`. В [FlexCrmTenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/FlexCrmTenantSqlTransaction.php#L41) проверка `$scope instanceof OrgScopeFacility` меняется на `$scope instanceof ActiveScopeFrame` (с теми же public readonly полями `isolation`, `resource`, `recoveryGeneration`).

---

### Баг #13 `[P2]`: Wall-clock дрейф (`time()`), жёсткий `array_diff_key` PDO-чек и `!==` вместо `hash_equals()`

- **Файлы и методы:**
  1. [ProgressHeartbeat.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ProgressHeartbeat.php#L14-L33) — `mark()`, `isFresh()`
  2. [TenantBindingAdapter.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantBindingAdapter.php#L84-L122), [TenantBindingAdapter.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantBindingAdapter.php#L152-L181) — `validatedAccess()`, `verifyMarker()`
  3. [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L209) — `runPass()`
  4. [MigrationDownGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php#L137) — `assertConfiguredTarget()`
  5. [TestResourceGuard.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/TestResourceGuard.php#L36-L41) — `assertConfirmed()`
- **Причина:**
  1. `ProgressHeartbeat` использует `filemtime()` vs `time()` (скачок NTP ложно роняет readiness/liveness воркера).
  2. `TenantBindingAdapter` проверяет `$expiry <= time()` без PG `clock_timestamp()` и отвергает безобидные PDO-опции (`PDO::ATTR_TIMEOUT`, `PDO::ATTR_ERRMODE`) из-за `array_diff_key($pdoOptions, $requiredOptions) !== []`.
  3. `IntentWorker::runPass()` проверяет TTL по PHP wall-clock `new DateTimeImmutable('now')` вместо PG `clock_timestamp()`.
  4. `MigrationDownGuard.php:137` и `TestResourceGuard.php:38` сравнивают секретные/подтверждающие строки через `===`/`!==` вместо `hash_equals()`.
- **Эталонный патч (PHP 8.6 + PL/pgSQL):**

```php
// 1) packages/runtime/src/ProgressHeartbeat.php — монотонический clock (hrtime + Linux boot_id, atomic rename):
final readonly class ProgressHeartbeat
{
    /** @var Closure(): int */
    private Closure $monotonicNs;
    /** @var Closure(): string */
    private Closure $bootId;

    public function __construct(
        private string $directory,
        ?Closure $monotonicNs = null,
        ?Closure $bootId = null,
    ) {
        $this->monotonicNs = $monotonicNs ?? static fn (): int => (int) hrtime(true);
        $this->bootId = $bootId ?? static fn (): string => trim((string) (@file_get_contents('/proc/sys/kernel/random/boot_id') ?: 'unknown'));
    }

    public function mark(string $role): void
    {
        $file = $this->file($role);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create progress heartbeat directory.');
        }
        $payload = json_encode([
            'boot_id' => ($this->bootId)(),
            'monotonic_ns' => ($this->monotonicNs)(),
        ], JSON_THROW_ON_ERROR);
        $tmp = $file.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (file_put_contents($tmp, $payload, LOCK_EX) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write progress heartbeat.');
        }
    }

    public function isFresh(string $role, int $maxAgeSeconds = 120): bool
    {
        $raw = @file_get_contents($this->file($role));
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_int($data['monotonic_ns'] ?? null) || ($data['boot_id'] ?? null) !== ($this->bootId)()) {
            return false;
        }
        $deltaNs = ($this->monotonicNs)() - $data['monotonic_ns'];

        return $deltaNs >= 0 && $deltaNs <= $maxAgeSeconds * 1_000_000_000;
    }
}
```

```php
// 2) packages/runtime/src/Tenancy/TenantBindingAdapter.php
// (a) В конструкторе: private ?Closure $unixSeconds = null;
// (b) В validatedAccess():
$nowSec = $this->unixSeconds !== null ? ($this->unixSeconds)() : time();
$expiry = $signed['expires_at'] ?? null;
if (!is_int($signed['port']) || $signed['port'] < 1 || $signed['port'] > 65535
    || (array_key_exists('expires_at', $signed) && (!is_int($expiry) || $expiry <= $nowSec))) {
    throw new BindingMismatch();
}

// (c) Allowlist безопасных опциональных PDO-атрибутов вместо жёсткого array_diff_key($pdoOptions, $requiredOptions):
$requiredOptions = [
    Pgsql::ATTR_DISABLE_PREPARES => true,
    PDO::ATTR_PERSISTENT => false,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$allowedOptionalOptions = [
    PDO::ATTR_TIMEOUT => static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 60,
    PDO::ATTR_ERRMODE => static fn (mixed $v): bool => $v === PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => static fn (mixed $v): bool => in_array($v, [PDO::FETCH_ASSOC, PDO::FETCH_OBJ], true),
    PDO::ATTR_STRINGIFY_FETCHES => static fn (mixed $v): bool => $v === false,
];
if (!is_array($pdoOptions)) {
    throw new BindingMismatch();
}
foreach ($requiredOptions as $key => $expectedVal) {
    if (($pdoOptions[$key] ?? null) !== $expectedVal) {
        throw new BindingMismatch();
    }
}
foreach ($pdoOptions as $key => $val) {
    if (array_key_exists($key, $requiredOptions)) {
        continue;
    }
    $validator = $allowedOptionalOptions[$key] ?? null;
    if ($validator === null || !$validator($val)) {
        throw new BindingMismatch();
    }
}

// (d) В verifyMarker() — сверять expires_at также с авторитетным PG clock_timestamp() (защита от отставания часов PHP):
// Добавить в SELECT: FLOOR(EXTRACT(EPOCH FROM pg_catalog.clock_timestamp()))::bigint AS pg_now_sec
// И проверить: if (is_int($expiry) && $expiry <= (int) $row['pg_now_sec']) { throw new StaleRoute(); }
```

```php
// 3) packages/outbox/src/Intent/IntentWorker.php:209 + claim_intents_v1()
// В claim_intents_v1() вернуть колонку `is_expired boolean` = (ci.expires_at IS NOT NULL AND ci.expires_at <= v_now)
// (вычисленную строго по PG pg_catalog.clock_timestamp()!), и в IntentWorker::runPass():
if ($claimFromState === IntentState::Pending && $intent->expiredAtClaim) {
    $this->repository->transition($db, $intent, IntentState::ExpiredStale, null, null, 'intent_expired', 'Intent TTL elapsed before dispatch.');
    $expiredStale++;
    continue;
}

// 4) packages/kernel/src/Database/MigrationDownGuard.php:137:
$confirmVal = is_string($confirmVariable) && $confirmVariable !== '' ? $env($confirmVariable) : null;
// заменить `$env($confirmVariable) === $database` на:
// is_string($confirmVal) && $confirmVal !== '' && hash_equals($database, $confirmVal)

// 5) packages/testing/src/TestResourceGuard.php:36-41:
public static function assertConfirmed(string $database, ?string $confirmation): void
{
    if ($database === '' || !is_string($confirmation) || !hash_equals($database, $confirmation)) {
        throw new UnsafeDatabaseTargetException('Confirm the exact database name before interactive teardown.');
    }
}
```

---

## 4. Закалка `packages/outbox` (Баги #14–#19)

### Модульное разбиение `integration_schema_installer.php` (2 086 LOC → PSR-4 `packages/outbox/src/Schema/`)

Монолитный не-PSR-4 скрипт [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php) разбивается на 6 чистых PSR-4 классов под `FlexChassis\Outbox\Schema\`:
1. `OutboxSchemaConfig` — `schema`, `scopeColumn` (default `'scope_id'`), `allowedOriginScopeTypes`, `CustodyStateMap`, `maxAttempts = 12`.
2. `OutboxRoleMap` — обязательный маппинг `roleToCellMap`, `publisherRoles`, `workerRoles`, `operatorRoles`, `readinessRoles`, `utilityReadRoles`, `ownerRole`, `migratorRole`, `maintenanceRole` (0 хардкода ролей FlexCRM).
3. `SchemaDdlBuilder` — таблицы, партиции, индексы, `CHECK`-ограничения.
4. `RoutineDdlBuilder` — все `SECURITY DEFINER`-функции с унифицированным неймингом `snake_case_v1` (`append_event_v1`, `ack_delivery_v1`, `release_delivery_v1`, `fail_delivery_v1`, `consumer_diagnostics_v1`, `transition_intent_v1`, `claim_intents_v1` и др.; тонкие deprecated-алиасы старых имён на 1 релизный цикл).
5. `GrantDdlBuilder` — `ALTER ... OWNER TO`, `REVOKE ALL ... FROM PUBLIC`, узкие `GRANT EXECUTE` (включая `consumer_diagnostics_v1()` для `readinessRoles` = `*_runtime`), `ALTER DEFAULT PRIVILEGES`.
6. `PartitionMaintainer` — `ensureDailyPartitions()`, `detachPartitionConcurrently()` (с `try/finally` сбросом сессионных таймаутов), `detachExpiredPartitionsConcurrently()`.

---

### Баг #14 `[P0]`: Out-of-order DLQ навсегда оставляет `events.published_at = NULL` (+ бонусный фикс в `claim_deliveries_v1`)

- **Файл и функции:** [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1251-L1317) (`releasedelivery()` → `release_delivery_v1()`) и [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1073-L1086) (`claim_deliveries_v1()`).
- **Причина:** При переводе доставки в `state = 'dead_letter'` по `out_of_order_timeout` функция `releasedelivery()` **не обновляет** `events.published_at` (в отличие от `faildelivery()`, строки 1376–1388). Та же проблема в `claim_deliveries_v1()` при переводе просроченных `leased`-доставок с `attempts >= 12` в `dead_letter`. В результате `ReconciliationSweeper` каждые 300 с навечно возвращает аккаунт в Redis Dirty-Set.
- **Эталонный патч (PL/pgSQL PG 19 — `RoutineDdlBuilder`):**

```sql
CREATE OR REPLACE FUNCTION "integration".release_delivery_v1(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_defer_seconds integer DEFAULT 1,
    p_max_deferrals integer DEFAULT 120,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    released boolean,
    new_state text,
    out_of_order_deferrals integer,
    attempts integer
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, "integration", pg_temp
AS $$
DECLARE
    v_now timestamptz(6);
    v_max_def integer;
    v_new_state text;
    v_deferrals integer;
    v_attempts integer;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_max_def := GREATEST(1, COALESCE(p_max_deferrals, 120));

    WITH settlement_lease AS MATERIALIZED (
        SELECT d.created_at, d.id, d.lease_expires_at, wl.expires_at AS worker_expires_at
          FROM "integration".deliveries d
          JOIN "integration".worker_leases wl
            ON wl.lease_key = d.worker_lease_key
           AND wl.fencing_token = d.worker_fencing_token
           AND wl.holder_id = d.lease_holder
         WHERE d.created_at = p_created_at
           AND d.id = p_delivery_id
           AND d.state = 'leased'
           AND d.lease_token = p_lease_token
           AND d.worker_lease_key = p_lease_key
           AND d.worker_fencing_token = p_fencing_token
           FOR UPDATE OF d FOR SHARE OF wl
    )
    UPDATE "integration".deliveries d
       SET attempts = GREATEST(0, d.attempts - 1),
           out_of_order_deferrals = d.out_of_order_deferrals + 1,
           state = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'dead_letter'
               ELSE 'pending'
           END,
           dead_lettered_at = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN v_now
               ELSE NULL
           END,
           dlq_reason = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'out_of_order_timeout'
               ELSE d.dlq_reason
           END,
           available_at = v_now + pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_defer_seconds, 1))),
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.state, d.out_of_order_deferrals, d.attempts, d.event_id, d.event_created_at
         INTO v_new_state, v_deferrals, v_attempts, v_event_id, v_event_created_at;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, NULL::text, 0, 0;
        RETURN;
    END IF;

    -- FIX Bug #14: close parent event if no pending/leased deliveries remain after DLQ transition.
    IF v_new_state = 'dead_letter' THEN
        UPDATE "integration".events e
           SET published_at = COALESCE(e.published_at, v_now)
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           AND NOT EXISTS (
               SELECT 1
                 FROM "integration".deliveries rem
                WHERE rem.event_created_at = v_event_created_at
                  AND rem.event_id = v_event_id
                  AND rem.state IN ('pending', 'leased')
           );
    END IF;

    RETURN QUERY SELECT true, v_new_state, v_deferrals, v_attempts;
END;
$$;
```

```sql
-- Дополнение в claim_deliveries_v1() (строки 1073-1086) — закрытие published_at при sweep expired leased -> dead_letter:
WITH dlq_expired AS (
    UPDATE "integration".deliveries d
       SET state = 'dead_letter',
           dead_lettered_at = v_now,
           dlq_reason = 'max_attempts_exceeded',
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
     WHERE d.consumer_name = p_consumer_name
       AND d.state = 'leased'
       AND d.lease_expires_at <= v_now
       AND d.attempts >= 12
    RETURNING d.event_created_at, d.event_id
)
UPDATE "integration".events e
   SET published_at = COALESCE(e.published_at, v_now)
  FROM (SELECT DISTINCT event_created_at, event_id FROM dlq_expired) x
 WHERE e.created_at = x.event_created_at
   AND e.event_id = x.event_id
   AND NOT EXISTS (
       SELECT 1
         FROM "integration".deliveries rem
        WHERE rem.event_created_at = x.event_created_at
          AND rem.event_id = x.event_id
          AND rem.state IN ('pending', 'leased')
   );
```

---

### Баг #15 `[P0]`: `/ready` падает с 503 под HTTP-ролью `*_runtime`

- **Файлы и методы:**
  - [Service.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Service.php#L44-L53) — маршрут `/ready`
  - [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1394-L1451), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1943-L2012) — `consumer_diagnostics_v1()` и `buildOwnershipAndGrantsSql()` → `GrantDdlBuilder`
- **Причина:** `/ready` вызывает `integration.consumer_diagnostics_v1()` под HTTP-ролью `*_runtime` (из `$executeRoles`), но `GRANT EXECUTE` выдавался только `$workerRoles` и `$operatorRoles`. PostgreSQL отвечает `42501 permission denied`, `ConsumerDiagnosticsReader` возвращает `databaseReachable: false`, и `/ready` всегда отдаёт `503`.
- **Эталонный патч (PL/pgSQL + PHP 8.6):**

```sql
-- В RoutineDdlBuilder: consumer_diagnostics_v1() с read-only барьером и ограниченным statement_timeout
CREATE OR REPLACE FUNCTION "integration".consumer_diagnostics_v1()
RETURNS TABLE (
    unpublished_events_count bigint,
    pending_deliveries_count bigint,
    leased_deliveries_count bigint,
    dead_letter_deliveries_count bigint,
    pending_intents_count bigint,
    uncertain_intents_count bigint,
    oldest_pending_age_ms bigint,
    total_out_of_order_deferrals bigint
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, "integration", pg_temp
SET statement_timeout = '2s'
AS $$
    -- Без изменений логики агрегатов (strictly zero-PII counts + oldest_pending_age_ms)
    ...
$$;
```

```php
// packages/outbox/src/Schema/GrantDdlBuilder.php (ранее integration_schema_installer.php:1943-2012)
$readinessRoutines = [
    'consumer_diagnostics_v1()',
];

// Выдать EXECUTE всем runtime (publisher), worker и operator ролям (и явно указанным readinessRoles):
$readinessRoles = array_values(array_unique(array_merge(
    $roleMap->readinessRoles,
    $roleMap->publisherRoles,
    $roleMap->workerRoles,
    $roleMap->operatorRoles,
)));

foreach ([
    [$roleMap->publisherRoles, $publisherRoutines],
    [$roleMap->workerRoles, $workerRoutines],
    [$roleMap->operatorRoles, $operatorRoutines],
    [$readinessRoles, $readinessRoutines],
] as [$roles, $routines]) {
    if ($roles === []) {
        continue;
    }
    $execList = implode(', ', array_map(self::quoteIdent(...), array_values(array_unique($roles))));
    foreach ($routines as $sig) {
        $lines[] = "GRANT EXECUTE ON FUNCTION {$qSchema}.{$sig} TO {$execList};";
    }
}
```

---

### Баг #16 `[P0]`: `transition_intent_v1()` не проверяет истечение лизы

- **Файл и функция:** [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1730-L1773) — `transition_intent_v1()`
- **Причина:** `UPDATE` проверяет `id`, `state`, `lease_token`, `fencing_token`, но не проверяет `lease_expires_at > pg_catalog.clock_timestamp()`. Зависший воркер с истёкшей лизой может закоммитить устаревший переход до запуска `expire_submitting_intents_v1()`. Кроме того, `COALESCE(p_error_redacted, '')` превращает `NULL` в пустую строку `''`.
- **Эталонный патч (PL/pgSQL PG 19 — lock-then-check-clock CTE):**

```sql
CREATE OR REPLACE FUNCTION "integration".transition_intent_v1(
    p_id uuid,
    p_expected_state text,
    p_lease_token uuid,
    p_fencing_token bigint,
    p_target_state text,
    p_remote_replayed boolean DEFAULT NULL,
    p_remote_receipt_json jsonb DEFAULT NULL,
    p_error_code text DEFAULT NULL,
    p_error_redacted text DEFAULT NULL
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, "integration", pg_temp
AS $$
DECLARE
    v_now timestamptz(6);
BEGIN
    IF p_expected_state IN ('submitting', 'uncertain') AND p_target_state = 'pending' THEN
        RAISE EXCEPTION 'Forbidden intent transition % -> pending.', p_expected_state USING ERRCODE = '22023';
    END IF;
    IF p_target_state NOT IN ('submitting', 'completed', 'published', 'uncertain', 'superseded', 'expired_stale', 'dead_letter', 'failed') THEN
        RAISE EXCEPTION 'Invalid target intent state "%".', p_target_state USING ERRCODE = '22023';
    END IF;

    -- Lock row FIRST, THEN test lease_expires_at against live clock_timestamp() so lock wait cannot extend an expired lease.
    WITH locked_intent AS MATERIALIZED (
        SELECT ci.id, ci.lease_expires_at
          FROM "integration".carrier_intents ci
         WHERE ci.id = p_id
           AND ci.state = p_expected_state
           AND ci.lease_token = p_lease_token
           AND ci.fencing_token = p_fencing_token
           FOR UPDATE
    )
    UPDATE "integration".carrier_intents ci
       SET state = p_target_state,
           lease_token = NULL,
           lease_expires_at = NULL,
           remote_replayed = COALESCE(p_remote_replayed, ci.remote_replayed),
           remote_receipt_json = COALESCE(p_remote_receipt_json, ci.remote_receipt_json),
           last_error_code = p_error_code,
           last_error_redacted = CASE
               WHEN p_error_redacted IS NULL THEN NULL
               ELSE pg_catalog.left(p_error_redacted, 512)
           END,
           updated_at = pg_catalog.clock_timestamp()
      FROM locked_intent li
     WHERE ci.id = li.id
       AND li.lease_expires_at IS NOT NULL
       AND li.lease_expires_at > pg_catalog.clock_timestamp();

    RETURN FOUND;
END;
$$;
```

---

### Баг #17 `[P1]`: Утечка лиз и ошибка уровня TX в `FencedConsumer`

- **Файл и методы:** [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L84-L195), [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L242-L298) — `consumeBatch()`, `claimBatch()`
- **Причина:**
  1. Строки 113, 142, 151, 160 передают `$workerLease` (`null` при авто-захвате на строке 85) вместо `$lease`.
  2. `claimBatch()` (строки 250–256) при `$workerLease === null` захватывает лизу в `worker_leases` и никогда её не освобождает (все реальные вызывающие стороны, включая тесты, уже передают `WorkerLease`).
  3. Строки 133/137 и 185 используют `$db->transactionLevel()`, пропуская сырые `PDO::beginTransaction()`.
- **Эталонный патч (PHP 8.6):**

```php
// packages/outbox/src/Consumer/FencedConsumer.php

// 1) В consumeBatch() — передавать $lease (НЕ $workerLease!) во все settlement-вызовы:
if ($this->enforceOrdering && ($hasEarlierPending || $envelope->orderingSeq > $expectedNext)) {
    $res = $this->releaseDelivery($db, $delivery, $lease);
    $deferred++;
    if ($res['newState'] === 'dead_letter') {
        $deadLettered++;
    }
    continue;
}

if (TransactionState::isOpen($db)) {
    throw new OutboxIoInTransactionException('Consumer handler cannot execute inside an open transaction.');
}

$error = null;
try {
    $handler->handle($delivery);
} catch (Throwable $e) {
    $error = $e;
}

if ($error instanceof RuntimePoisonedException) {
    throw $error;
}
// FIX: TransactionState::isOpen($db) вместо $db->transactionLevel() !== 0 (ловит и raw PDO TX!)
if (TransactionState::isOpen($db)) {
    throw new RuntimePoisonedException('Consumer handler left an open database transaction.', 0, $error);
}

if ($error instanceof OutOfOrderDeliveryException) {
    $res = $this->releaseDelivery($db, $delivery, $lease);
    // ...
}
if ($error !== null) {
    $res = $this->failDelivery($db, $delivery, $error, $lease);
    // ...
}
$ackedOk = $this->ackDelivery($db, $delivery, $lease);

// 2) В finally consumeBatch():
} finally {
    if ($workerLease === null && !TransactionState::isOpen($db)) {
        try {
            $leaseManager->release($db, $lease);
        } catch (Throwable $releaseError) {
            if (!$failedBatch) {
                throw $releaseError;
            }
        }
    }
}

// 3) В claimBatch() — сделать WorkerLease обязательным (0 утечек автозахваченных лиз):
public function claimBatch(
    ConnectionInterface $db,
    string $consumerName,
    string $workerId,
    int $limit,
    WorkerLease $workerLease,
    int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
): array {
    if (TransactionState::isOpen($db)) {
        throw new OutboxIoInTransactionException('FencedConsumer::claimBatch() must run outside any open transaction.');
    }
    // ... далее без скрытого acquireDeliveryWorkerLease()
}
```

---

### Баг #18 `[P1]`: Необработанный сбой Redis в `FaultIsolatedWorkerLoop` + утечка сессионных таймаутов

- **Файлы и методы:**
  1. [FaultIsolatedWorkerLoop.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php#L85-L94) — `runOnce()`
  2. [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L435-L476) — `detachPartitionConcurrently()` → `PartitionMaintainer::detachPartitionConcurrently()`
- **Причина:**
  1. `requeueTail()` (строка 86) и `complete()` (строка 91) выполняются вне `try/catch` — транзиентный обрыв Redis после *успешной* обработки тенанта роняет цикл воркера необработанным исключением.
  2. `detachPartitionConcurrently()` (строка 458) задаёт сессионные `SET lock_timeout = '2s'; SET statement_timeout = '60s';` и не сбрасывает их в `finally` — все последующие запросы на этом соединении получают урезанный `lock_timeout = 2s`.
- **Эталонный патч (PHP 8.6):**

#### `packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php` (`runOnce()`)

```php
// В __construct() добавить: private readonly ?Closure $onSettlementError = null
// В runOnce() (строки 85-94):
$needsRequeue = $slice->hasMoreWork || $slice->processedCount >= $this->maxBatch || hrtime(true) >= $deadlineNs;

try {
    if ($needsRequeue) {
        $requeued = $this->coordinator->requeueTail($claim, $this->tailDelayMs, $nowMs) !== null;

        return WorkerStepResult::processed($claim->accountId, $slice->processedCount, $requeued);
    }

    $this->coordinator->complete($claim, $nowMs);

    return WorkerStepResult::processed($claim->accountId, $slice->processedCount, false);
} catch (Throwable $redisError) {
    // Tenant DB work succeeded — DO NOT quarantine the healthy tenant!
    // Inflight lease expires naturally after inflightTtlMs (30s) and sweeper guarantees recovery.
    if ($this->onSettlementError !== null) {
        ($this->onSettlementError)($claim, $redisError);
    }
    ($this->exitHandler)(self::EX_TEMPFAIL);

    return WorkerStepResult::processed($claim->accountId, $slice->processedCount, $needsRequeue);
}
```

#### `packages/outbox/src/Schema/PartitionMaintainer.php` (`detachPartitionConcurrently()`)

```php
public function detachPartitionConcurrently(
    ConnectionInterface $db,
    string $parentTable,
    string $partitionName,
    string $schema = 'integration',
    bool $dropAfterDetach = false,
): void {
    if (\FlexChassis\Kernel\Database\TransactionState::isOpen($db)) {
        throw new LogicException('DETACH PARTITION CONCURRENTLY must execute outside any database transaction.');
    }

    self::assertIdentifier($schema, 'schema');
    self::assertIdentifier($parentTable, 'parentTable');
    self::assertIdentifier($partitionName, 'partitionName');

    $qSchema = '"'.$schema.'"';
    $qParent = '"'.$parentTable.'"';
    $qPart = '"'.$partitionName.'"';

    $previous = $db->selectOne(
        "SELECT pg_catalog.current_setting('lock_timeout') AS lock_to, pg_catalog.current_setting('statement_timeout') AS stmt_to",
        [],
        false,
    );
    $prevData = is_array($previous) ? $previous : ($previous instanceof \stdClass ? get_object_vars($previous) : []);
    $prevLock = is_string($prevData['lock_to'] ?? null) ? $prevData['lock_to'] : null;
    $prevStmt = is_string($prevData['stmt_to'] ?? null) ? $prevData['stmt_to'] : null;

    $failed = false;
    try {
        $db->unprepared("SET lock_timeout = '2s'; SET statement_timeout = '60s';");
        $db->unprepared("ALTER TABLE {$qSchema}.{$qParent} DETACH PARTITION {$qSchema}.{$qPart} CONCURRENTLY;");

        if ($dropAfterDetach) {
            $stillAttached = $db->selectOne(
                'SELECT 1 AS attached FROM pg_catalog.pg_inherits i
                   JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                   JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                  WHERE n.nspname = ? AND c.relname = ?',
                [$schema, $partitionName],
                false,
            );
            if ($stillAttached !== null) {
                throw new LogicException(sprintf('Refusing to drop partition %s.%s because it is still attached.', $schema, $partitionName));
            }
            $db->unprepared("DROP TABLE IF EXISTS {$qSchema}.{$qPart};");
        }
    } catch (\Throwable $e) {
        $failed = true;
        throw $e;
    } finally {
        try {
            if ($prevLock !== null && $prevStmt !== null) {
                $db->selectOne(
                    "SELECT pg_catalog.set_config('lock_timeout', CAST(? AS text), false), pg_catalog.set_config('statement_timeout', CAST(? AS text), false)",
                    [$prevLock, $prevStmt],
                    false,
                );
            } else {
                $db->unprepared('RESET lock_timeout; RESET statement_timeout;');
            }
        } catch (\Throwable $resetError) {
            if (!$failed) {
                throw $resetError;
            }
        }
    }
}
```

---

### Баг #19 `[P1]`: Утечка сырых exception-сообщений в БД и Lua-скалирование (`EVALSHA` + fair cursor без 512-starvation)

- **Файлы и методы:**
  1. [DeliverySettlement.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/DeliverySettlement.php#L179) — `failDelivery()`
  2. [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L274) — `runPass()`
  3. [ReconciliationSweeper.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/ReconciliationSweeper.php#L138) — `executeSweep()`
  4. [PhpRedisDirtySetClient.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php#L130-L144) — `evalLua()`
  5. [RedisDirtySetCoordinator.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L26-L81) & [TenantQuarantinePolicy.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/TenantQuarantinePolicy.php#L59-L85)
- **Причина:**
  1. Сырой `$error->getMessage()` (часто содержащий SQL с bind-параметрами, email, телефоны, DSN/пароли, Bearer-токены) пишется напрямую в `deliveries.last_error_detail` и `carrier_intents.last_error_redacted`.
  2. `PhpRedisDirtySetClient::evalLua()` использует `EVAL` вместо `EVALSHA` (посылая полный Lua-текст в каждом запросе).
  3. `CLAIM_LUA_SCRIPT` всегда стартует с `offset = 0` и обрывает сканирование на `maxScan = 512` — при `> 512` заблокированных/карантинных аккаунтах в одном шарде аккаунт №513+ голодает бесконечно.
- **Эталонный патч (PHP 8.6 + Redis 7 Lua):**

#### `packages/outbox/src/Support/ErrorRedactor.php`

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Support;

use FlexChassis\Wire\WireError;
use PDOException;
use Throwable;

final class ErrorRedactor
{
    public const int MAX_BYTES = 512;

    /**
     * Produces a deterministic, PII/secret-free diagnostic string safe for persistence in
     * `deliveries.last_error_detail` and `carrier_intents.last_error_redacted`.
     */
    public static function redact(Throwable $error, int $maxBytes = self::MAX_BYTES): string
    {
        $shortClass = ($pos = strrpos($error::class, '\\')) !== false
            ? substr($error::class, $pos + 1)
            : $error::class;

        $meta = [$shortClass];
        if ($error instanceof WireError) {
            $meta[] = 'wire='.$error->errorCode;
            $meta[] = 'http='.$error->status;
        }
        if ($error instanceof PDOException) {
            $sqlState = is_string($error->errorInfo[0] ?? null) ? $error->errorInfo[0] : (string) $error->getCode();
            if (preg_match('/\A[0-9A-Z]{5}\z/', $sqlState) === 1) {
                $meta[] = 'sqlstate='.$sqlState;
            }
        } elseif ($error->getCode() !== 0 && $error->getCode() !== '') {
            $meta[] = 'code='.(string) $error->getCode();
        }

        // Strip Laravel QueryException SQL + bindings block entirely before regex scrubbing.
        $msg = $error->getMessage();
        $sqlMarker = stripos($msg, '(Connection:');
        if ($sqlMarker !== false) {
            $msg = substr($msg, 0, $sqlMarker);
        }
        $sqlMarker2 = stripos($msg, '(SQL:');
        if ($sqlMarker2 !== false) {
            $msg = substr($msg, 0, $sqlMarker2);
        }

        // Scrub credentials, tokens, URLs with auth/query, emails, phones, quoted literals, long hex/base64.
        $patterns = [
            '~(?:Bearer|Basic|Token)\s+[A-Za-z0-9._~+/=-]{8,}~i' => '[REDACTED_TOKEN]',
            '~(?:password|passwd|pwd|secret|token|api[_-]?key|signature|sig)\s*[:=]\s*[^\s,;]+~i' => '$0=[REDACTED]',
            '~([a-z][a-z0-9+.-]*://)[^\s/]+@~i' => '$1[REDACTED_CREDS]@',
            '~(\?[A-Za-z0-9._~%&+=-]+)~' => '?[REDACTED_QUERY]',
            '~[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}~' => '[REDACTED_EMAIL]',
            '~\+?[0-9][0-9\s().-]{8,16}[0-9]~' => '[REDACTED_NUM]',
            '~\'(?:[^\']|\'\'){1,512}\'~' => "'[REDACTED]'",
            '~\b[0-9a-f]{32,}\b~i' => '[REDACTED_HEX]',
            '~[\r\n\t]+~' => ' ',
        ];
        $scrubbed = preg_replace(array_keys($patterns), array_values($patterns), $msg) ?? '';
        $scrubbed = trim(preg_replace('/\s{2,}/', ' ', $scrubbed) ?? '');

        $prefix = '['.implode(' ', $meta).']';
        $full = $scrubbed !== '' ? $prefix.' '.$scrubbed : $prefix;

        return mb_strcut($full, 0, max(32, $maxBytes), 'UTF-8');
    }
}
```

> В [DeliverySettlement.php:179](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/DeliverySettlement.php#L179), [IntentWorker.php:274](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L274) и [ReconciliationSweeper.php:138](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/ReconciliationSweeper.php#L138) заменить `$error->getMessage()` / `$e->getMessage()` на `ErrorRedactor::redact($error)`.

#### `packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php` (`EVALSHA` с `NOSCRIPT` → `SCRIPT LOAD`)

```php
// packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php
/** @var array<string, string> scriptHash => sha1 */
private array $loadedShas = [];

/**
 * @param list<string> $keys
 * @param list<string|int> $args
 */
public function evalLua(string $script, array $keys, array $args): mixed
{
    $allArgs = array_merge($keys, array_map(static fn (string|int $v): string => (string) $v, $args));
    $numKeys = count($keys);
    $client = $this->connection();
    $sha = $this->loadedShas[$script] ??= sha1($script);

    $client->clearLastError();
    $res = $client->evalSha($sha, $allArgs, $numKeys);
    $err = $client->getLastError();

    if (is_string($err) && str_contains($err, 'NOSCRIPT')) {
        $client->clearLastError();
        $loaded = $client->script('load', $script);
        if (!is_string($loaded) || $loaded === '') {
            $loadErr = $client->getLastError() ?: 'unknown SCRIPT LOAD error';
            $client->clearLastError();
            throw new RuntimeException('Redis SCRIPT LOAD failed: '.$loadErr);
        }
        $this->loadedShas[$script] = $loaded;
        $client->clearLastError();
        $res = $client->evalSha($loaded, $allArgs, $numKeys);
        $err = $client->getLastError();
    }

    if (is_string($err) && $err !== '') {
        $client->clearLastError();
        throw new RuntimeException(sprintf('Redis Lua evalSha error: %s', $err));
    }

    return $res;
}
```

#### `packages/outbox/src/DirtySet/DirtySetKeySchema.php` + справедливый `CLAIM_LUA_SCRIPT` без `>512` starvation

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\DirtySet;

use InvalidArgumentException;

final readonly class DirtySetKeySchema
{
    public function __construct(
        public int $shardCount = 16,
        public string $keyPrefix = 'outbox',
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '') {
            throw new InvalidArgumentException('Invalid DirtySetKeySchema configuration.');
        }
    }

    public function shardFor(string $accountId): int
    {
        return ((int) sprintf('%u', crc32($accountId))) % $this->shardCount;
    }

    public function dirtyKey(int $shard): string { return sprintf('%s:dirty:{%d}', $this->keyPrefix, $shard); }
    public function inflightKey(int $shard): string { return sprintf('%s:inflight:{%d}', $this->keyPrefix, $shard); }
    public function inflightOwnersKey(int $shard): string { return sprintf('%s:inflight:owners:{%d}', $this->keyPrefix, $shard); }
    public function quarantineKey(int $shard): string { return sprintf('%s:quarantine:{%d}', $this->keyPrefix, $shard); }
    public function quarantineFailuresKey(int $shard): string { return sprintf('%s:quarantine:failures:{%d}', $this->keyPrefix, $shard); }
    public function claimCursorKey(int $shard): string { return sprintf('%s:claim:cursor:{%d}', $this->keyPrefix, $shard); }
}
```

```lua
-- CLAIM_LUA_SCRIPT (KEYS: 1=dirty, 2=inflight, 3=quarantine, 4=owners, 5=claim_cursor; ARGV: 1=nowMs, 2=inflightTtlMs, 3=maxPromote, 4=token)
local nowMs = tonumber(ARGV[1])
local inflightTtlMs = tonumber(ARGV[2])
local maxPromote = tonumber(ARGV[3])

-- 1. Promote expired inflight leases
local expiredInflight = redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(expiredInflight) do
    redis.call('ZREM', KEYS[2], member)
    redis.call('HDEL', KEYS[4], member)
    local qScore = redis.call('ZSCORE', KEYS[3], member)
    if not qScore or tonumber(qScore) <= nowMs then
        if qScore then
            redis.call('ZREM', KEYS[3], member)
        end
        redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
    end
end

-- 2. Promote expired quarantines
local releasedQuarantine = redis.call('ZRANGEBYSCORE', KEYS[3], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(releasedQuarantine) do
    redis.call('ZREM', KEYS[3], member)
    redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
end

-- 3. Fair rotating-cursor scan + lazy quarantine pruning (eliminates >512 head-of-line starvation)
local total = redis.call('ZCARD', KEYS[1])
if total == 0 then
    redis.call('DEL', KEYS[5])
    return false
end

local startOffset = tonumber(redis.call('GET', KEYS[5]) or '0')
if not startOffset or startOffset < 0 or startOffset >= total then
    startOffset = 0
end

local claim = false
local pageSize = 64
local maxScan = 512
local scanned = 0
local offset = startOffset

while scanned < maxScan and not claim do
    local page = redis.call('ZRANGE', KEYS[1], offset, offset + pageSize - 1, 'WITHSCORES')
    if #page == 0 then
        if offset > 0 then
            offset = 0
        else
            break
        end
    else
        local removedFromDirty = 0
        for i = 1, #page, 2 do
            local member = page[i]
            local dirtyScore = page[i + 1]
            scanned = scanned + 1

            local quarantine = redis.call('ZSCORE', KEYS[3], member)
            if quarantine and tonumber(quarantine) > nowMs then
                -- Already tracked in KEYS[3] and guaranteed to be re-promoted on expiry; prune from dirty!
                redis.call('ZREM', KEYS[1], member)
                removedFromDirty = removedFromDirty + 1
            else
                local lease = redis.call('ZSCORE', KEYS[2], member)
                if not (lease and tonumber(lease) > nowMs) then
                    local expiresAt = nowMs + inflightTtlMs
                    redis.call('ZREM', KEYS[1], member)
                    redis.call('ZREM', KEYS[3], member)
                    redis.call('ZADD', KEYS[2], expiresAt, member)
                    redis.call('HSET', KEYS[4], member, ARGV[4])
                    claim = {member, tostring(dirtyScore), tostring(expiresAt)}
                    break
                end
            end
        end

        local entriesInPage = math.floor(#page / 2)
        offset = offset + entriesInPage - removedFromDirty
        if entriesInPage < pageSize then
            if startOffset > 0 then
                offset = 0
                startOffset = 0 -- wrap once to cover [0..oldStartOffset)
            else
                break
            end
        end
    end
end

local remaining = redis.call('ZCARD', KEYS[1])
if remaining == 0 or offset >= remaining then
    redis.call('DEL', KEYS[5])
else
    redis.call('SET', KEYS[5], tostring(offset), 'PX', 60000)
end

return claim
```

---

## 5. Полная S17-очистка шасси (все 7 утечек), `in-tx-allowlist` и `packages/testing` (S09/S18)

### 5.1 Карта устранения всех 7 S17-утечек (0 продуктовых литералов в `packages/{kernel,runtime,wire,outbox,testing}`)

| # | Утечка и точный путь | Затронутые литералы | Целевой нейтральный контракт / конфиг |
|---|---|---|---|
| **S17-1** | [WireContext.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireContext.php#L17-L89), [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L204), [WireCommandStore.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireCommandStore.php#L163) | `companyId`, `companyMode`, `'company_id'`, `'company_mode'` | Переименовать свойства `WireContext` в `public ?string $scopeId` и `public ScopeMode $scopeMode`. Параметризовать имена JSON-клеймов в `WireHeaderConfig`: `public string $scopeIdClaim = 'scope_id'`, `public string $scopeModeClaim = 'scope_mode'`. Хост FlexCRM задаёт их в `config/wire.php`. |
| **S17-2** | [WireHeaderConfig.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireHeaderConfig.php#L15-L16) | `['central', 'crm', 'files', 'comms', 'ai']`, `'central'` | Удалить дефолтные значения у `$cells` и `$controlPlaneCell` — сделать оба параметра **обязательными** (валидация `non-empty-list<string>`). FlexCRM передаёт `['central', 'crm', 'files', 'messenger', 'feed', 'ai']` из конфига клетки. |
| **S17-3** | [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L315), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L179-L1028) | `company_id`, `p_company_id`, `'company', 'department', 'vertical'` | Ввести `OutboxSchemaConfig(schema: 'integration', scopeColumn: 'scope_id', allowedOriginScopeTypes: ['control_plane', 'account', 'scope', 'entity'])`. В `FencedConsumer` принимать `private string $scopeColumn = 'scope_id'`; в SQL-DDL и PL/pgSQL подставлять квотированный `$config->scopeColumn` и список `$config->allowedOriginScopeTypes`. |
| **S17-4** | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L35-L46) | 10 ролей `cp_runtime`, `crm_core_runtime`, `office_files_*`, `comms_social_*`, `ai_gateway_*` | Удалить `DEFAULT_ROLE_TO_CELL_MAP` полностью. Ввести обязательный `OutboxRoleMap` в `FlexChassis\Outbox\Schema\OutboxRoleMap`; FlexCRM передаёт актуальную карту (включая раздельные роли `messenger_*` и `feed_*`) из миграций хоста. |
| **S17-5** | [TenantRefBridge.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantRefBridge.php#L11-L35) | `$vaulterHostUuid`, `toVaulterHostUuid()`, комментарий `file custody` | Переименовать в `private string $hostUuid` и `public function toHostUuid(): string`; делегировать валидацию в `FlexChassis\Kernel\Identifiers\UuidV7::isValid()`. |
| **S17-6** | [RemoteCustodyEffectStore.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L189-L190), [CustodyEffectRepository.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/CustodyEffectRepository.php#L203), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L380) & `:1890` | `'mark_recorded'`, `'archive_pending'`, `'archive_completed'`, `'archive_failed'` | Ввести `CustodyStateMap` (нейтральные дефолты: `pending`, `submitting`, `uncertain`, `completed`, `failed`). Передавать `CustodyStateMap` в `RemoteCustodyEffectStore`, `CustodyEffectRepository`, `SchemaDdlBuilder` и `RoutineDdlBuilder` (в `finalize_effect_cas_v1` — список терминальных статусов генерируется из `CustodyStateMap::$terminalSuccessStatuses` или передаётся `p_is_terminal_success boolean`). |
| **S17-7** | [RuntimeServiceProvider.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/RuntimeServiceProvider.php#L21-L23), [EpochFenceReaderInterface.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/EpochFenceReaderInterface.php#L13-L14) | `'packman.schema.auto_load_migrations'`, `access.verify_epoch_fence_v1`, `access.acc_epoch_fence` | **7a:** В `RuntimeServiceProvider` заменить хардкод на конфиг-управляемый `runtime.pinned_config_false` (список ключей, принудительно выставляемых в `false` в `register()` и `booting()`, плюс `cache.serializable_classes => false`); FlexCRM задаёт `runtime.pinned_config_false = ['packman.schema.auto_load_migrations']` в конфиге приложения/манифесте клетки.<br>**7b:** В `EpochFenceReaderInterface` очистить PHPDoc до нейтрального описания (`SECURITY DEFINER epoch fence verification routine`). |

#### Точные PHP 8.6 контракты для S17-очистки

```php
// 1) packages/wire/src/Signing/WireHeaderConfig.php (S17-1 + S17-2)
final readonly class WireHeaderConfig
{
    /** @param non-empty-list<string> $cells */
    public function __construct(
        public string $prefix,
        public string $localCell,
        public array $cells,
        public string $controlPlaneCell,
        public string $signatureSuffix = 'Signature',
        public string $scopeIdClaim = 'scope_id',
        public string $scopeModeClaim = 'scope_mode',
    ) {
        if (
            $cells === [] || !array_is_list($cells)
            || preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,63}\z/', $prefix) !== 1
            || !in_array($localCell, $cells, true)
            || !in_array($controlPlaneCell, $cells, true)
            || !in_array($signatureSuffix, ['Signature', 'Context-Sig'], true)
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeIdClaim) !== 1
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeModeClaim) !== 1
            || $scopeIdClaim === $scopeModeClaim
        ) {
            throw new InvalidArgumentException('Invalid Wire header configuration.');
        }
        foreach ($cells as $cell) {
            if (preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $cell) !== 1) {
                throw new InvalidArgumentException('Invalid Wire cell name.');
            }
        }
    }
}

// 2) packages/outbox/src/Intent/CustodyStateMap.php (S17-6)
final readonly class CustodyStateMap
{
    /** @var non-empty-list<string> */
    public array $allowedStatuses;

    /**
     * @param list<string> $extraAllowedStatuses
     * @param non-empty-list<string> $terminalSuccessStatuses
     */
    public function __construct(
        public string $initialStatus = 'pending',
        public string $inProgressStatus = 'submitting',
        public string $uncertainStatus = 'uncertain',
        public string $successStatus = 'completed',
        public string $failureStatus = 'failed',
        public array $extraAllowedStatuses = [],
        public array $terminalSuccessStatuses = ['completed'],
    ) {
        $all = array_values(array_unique([
            $this->initialStatus,
            $this->inProgressStatus,
            $this->uncertainStatus,
            $this->successStatus,
            $this->failureStatus,
            ...$this->extraAllowedStatuses,
            ...$this->terminalSuccessStatuses,
        ]));
        foreach ($all as $status) {
            if (preg_match('/\A[a-z][a-z0-9_]{1,62}\z/', $status) !== 1) {
                throw new \InvalidArgumentException(sprintf('Invalid custody effect status "%s".', $status));
            }
        }
        $this->allowedStatuses = $all;
    }

    public function isTerminalSuccess(string $status): bool
    {
        return in_array($status, $this->terminalSuccessStatuses, true);
    }
}

// 3) packages/outbox/src/Schema/OutboxSchemaConfig.php + OutboxRoleMap.php (S17-3 + S17-4)
final readonly class OutboxSchemaConfig
{
    /** @param non-empty-list<string> $allowedOriginScopeTypes */
    public function __construct(
        public string $schema = 'integration',
        public string $scopeColumn = 'scope_id',
        public array $allowedOriginScopeTypes = ['control_plane', 'account', 'scope', 'entity'],
        public CustodyStateMap $custodyStates = new CustodyStateMap(),
        public int $maxAttempts = 12,
    ) {}
}

final readonly class OutboxRoleMap
{
    /**
     * @param non-empty-array<string, string> $roleToCellMap PG login role => cell id
     * @param list<string> $publisherRoles
     * @param list<string> $workerRoles
     * @param list<string> $operatorRoles
     * @param list<string> $readinessRoles
     * @param list<string> $utilityReadRoles
     */
    public function __construct(
        public array $roleToCellMap,
        public array $publisherRoles = [],
        public array $workerRoles = [],
        public array $operatorRoles = [],
        public array $readinessRoles = [],
        public array $utilityReadRoles = [],
        public ?string $ownerRole = null,
        public ?string $migratorRole = null,
        public ?string $maintenanceRole = null,
    ) {
        if ($this->roleToCellMap === []) {
            throw new \InvalidArgumentException('OutboxRoleMap::$roleToCellMap cannot be empty.');
        }
    }
}

// 4) packages/runtime/src/Tenancy/TenantRefBridge.php (S17-5)
final readonly class TenantRefBridge
{
    public function __construct(private string $domainTenantRef, private string $hostUuid)
    {
        if ($domainTenantRef === '' || strlen($domainTenantRef) > 128
            || preg_match('/[\x00-\x20\x7f]/', $domainTenantRef) === 1) {
            throw new \InvalidArgumentException('Invalid domain tenant reference.');
        }
        if (!\FlexChassis\Kernel\Identifiers\UuidV7::isValid($hostUuid)) {
            throw new \InvalidArgumentException('Host reference requires a canonical UUIDv7.');
        }
    }

    public function toDomainTenantRef(): string { return $this->domainTenantRef; }
    public function toHostUuid(): string { return $this->hostUuid; }
}

// 5) packages/runtime/src/RuntimeServiceProvider.php:19-26 (S17-7a)
public function register(): void
{
    $enforcePinnedFlags = static function (): void {
        config()->set('cache.serializable_classes', false);
        $pinnedFalse = config('runtime.pinned_config_false', []);
        if (is_array($pinnedFalse)) {
            foreach ($pinnedFalse as $key) {
                if (is_string($key) && $key !== '') {
                    config()->set($key, false);
                }
            }
        }
    };
    $enforcePinnedFlags();
    $this->app->booting($enforcePinnedFlags);
    // ...
}
```

#### Усиление `ChassisProductLiteralTest`

Схлопнуть 4 дубля (`packages/{kernel,runtime,wire,testing}/tests/**/ChassisProductLiteralTest.php`) в один строгий тест в [ChassisProductLiteralTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/ChassisProductLiteralTest.php), сканирующий **оба** каталога `packages/*/{src,database}/**/*.{php,sql}` с расширенным паттерном (без `\b` вокруг camelCase-вендоров!):

```php
private const string FORBIDDEN_PATTERN =
    '/(?:flexcrm|edufy|vaulter|packman|tariffler|billium|commerz|azguard|chatom|sockit|knowkit|proxyma|402-fz)'
    .'|\b(?:school_id|company_id|company_mode|construction|smeta|ks2'
    .'|cp_runtime|cp_worker|crm_core_runtime|crm_core_worker|office_files_runtime|office_files_worker'
    .'|comms_social_runtime|comms_social_worker|ai_gateway_runtime|ai_gateway_worker'
    .'|mark_recorded|archive_pending|archive_completed|archive_failed'
    .'|verify_epoch_fence_v1|acc_epoch_fence)\b'
    .'|Illuminate\\\\Database\\\\Eloquent|PDO::PGSQL_|curl_(?:init|exec)|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i';
```

---

### 5.2 Исправление `architecture/schemas/in-tx-allowlist.schema.json` и `LocalPortTransactionGuard`

- **Проблема:** [in-tx-allowlist.schema.json](file:///home/vostrikov/projects/flexcrm/architecture/schemas/in-tx-allowlist.schema.json#L6) и `:21` запрещают `signature`, `method`, `methods` (`additionalProperties: false`), тогда как [LocalPortTransactionGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/LocalPortTransactionGuard.php#L172) и `:292-302` требуют `signature` и `method`/`methods` (а [in-tx-allowlist.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/in-tx-allowlist.json) не содержит `method`/`methods`, из-за чего манифест никогда не авторизует ни один метод!). Кроме того, `LocalPortTransactionGuard::canonicalJson()` не соответствует RFC 8785 (сортировка UTF-8 вместо UTF-16BE и `json_encode` для чисел).
- **Эталонный патч:**

```json
// architecture/schemas/in-tx-allowlist.schema.json (добавления)
{
  "properties": {
    "$schema": { "type": "string" },
    "schema_version": { "type": "integer", "const": 1 },
    "signature": { "type": "string", "pattern": "^[0-9a-f]{64}$" },
    "forbidden_prefixes": { "...": "..." },
    "entries": {
      "items": {
        "additionalProperties": false,
        "required": ["id", "caller", "callee", "port", "path", "attribute", "rationale", "extraction_plan"],
        "oneOf": [
          { "required": ["method"] },
          { "required": ["methods"] }
        ],
        "properties": {
          "method": { "type": "string", "pattern": "^[A-Za-z_][A-Za-z0-9_]*$" },
          "methods": {
            "type": "array",
            "minItems": 1,
            "uniqueItems": true,
            "items": { "type": "string", "pattern": "^[A-Za-z_][A-Za-z0-9_]*$" }
          }
        }
      }
    }
  }
}
```

```php
// packages/kernel/src/Database/LocalPortTransactionGuard.php:155-201
public static function signAllowlist(array $allowlist, string $hmacSecret): string
{
    if ($hmacSecret === '') {
        throw new CrossModuleTransactionException('HMAC secret for allowlist signing cannot be empty.');
    }

    $copy = $allowlist;
    unset($copy['signature']);

    $canonical = (new \FlexChassis\Kernel\Json\JcsCanonicalizer())->canonicalizeValue($copy, zeroFloat: true);

    return hash_hmac('sha256', $canonical, $hmacSecret);
}
// Удалить private static function canonicalJson() полностью!
```

---

### 5.3 Закалка `packages/testing` (S09 и S18)

#### S09: Удаление сессионного `pg_advisory_lock(..., 0)` из [GuardedPostgresProvisioner.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/GuardedPostgresProvisioner.php#L158-L190)

- **Причина:** `CREATE DATABASE` / `DROP DATABASE` нельзя выполнять в транзакции, поэтому в коде был применён запрещённый S09 сессионный `pg_advisory_lock(hashtextextended(?, 0))` (нарушение сразу двух правил S09: сессионная advisory-блокировка + запрещённый `seed = 0`).
- **Эталонный патч (PHP 8.6 — `flock(LOCK_EX)` в приватном каталоге `0700` с проверкой владельца UID, автоматическое освобождение ядром ОС при SIGKILL):**

```php
// packages/testing/src/GuardedPostgresProvisioner.php:158-190
/** @param callable(PDO): void $work */
private function locked(string $database, callable $work): void
{
    $pdo = $this->catalog->pdo();
    if ($pdo->inTransaction()) {
        throw new UnsafeDatabaseTargetException('Test database provisioning requires an idle PostgreSQL connection.');
    }

    $lockDir = $this->journal->locksDirectory(); // '/tmp/<prefix>-test-runs/locks' с проверкой mode 0700 + posix_geteuid()
    $lockFile = $lockDir.'/'.hash('sha256', $this->catalog->host()."\0".$this->config->prefix."\0".$database).'.lock';
    $handle = fopen($lockFile, 'c+b');
    if ($handle === false) {
        throw new RuntimeException('Cannot open provisioning lock file.');
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Could not acquire provisioning file lock.');
        }
        $work($pdo);
    } finally {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}
```

> *Примечание для распределённого многонодового CI:* при запуске тестов на разных хостах против одного PG-сервера дополнительно использовать строковую таблицу лиз `public.test_provisioner_leases (lock_key text PRIMARY KEY, holder_id text, expires_at timestamptz(6))` в отдельной короткой TX до/после `CREATE DATABASE` (0 `pg_advisory_lock`, 0 `seed = 0`).

#### S18: Устранение `markTestSkipped` и прогон через `TestResourceGuard` в [TenantTxIsolationOrderLivePgTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php#L33-L52)

```php
// packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php:33-53
// Запускать строго в integration-сьюте; ZERO markTestSkipped() (S18)!
public function test_live_postgres_isolation_order_cte_gucs_and_savepoint_behavior(): void
{
    $host = getenv('PG_TEST_HOST') ?: '';
    $port = getenv('PG_TEST_PORT') ?: '5432';
    $adminDb = getenv('PG_TEST_ADMIN_DB') ?: 'postgres';
    $user = getenv('PG_TEST_ADMIN_USER') ?: '';
    $password = getenv('PG_TEST_ADMIN_PASSWORD') ?: '';
    if ($host === '' || $user === '') {
        self::fail('Live PG integration test requires PG_TEST_HOST, PG_TEST_ADMIN_USER, PG_TEST_ADMIN_PASSWORD and TEST_RUN_ID (S18 forbids skipping).');
    }

    $config = \FlexChassis\Testing\TestGuardConfig::forPrefix(getenv('TEST_GUARD_PREFIX') ?: 'chassis');
    $runId = $config->runId();
    $admin = new \FlexChassis\Testing\PostgresAdmin($host, $port, $adminDb, $user, $password);
    $journal = new \FlexChassis\Testing\TestRunJournal($config);
    $provisioner = new \FlexChassis\Testing\GuardedPostgresProvisioner($config, $admin->catalog(), $journal);

    $dbName = sprintf('acc_%s_sim_%s', bin2hex(random_bytes(8)), $runId);
    $provisioner->create($dbName);

    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $dbName),
            $user,
            $password,
            [
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ],
        );
        // ... выполнение проверок внутри одноразовой, проверенной TestResourceGuard БД
    } finally {
        $pdo = null;
        $provisioner->drop($dbName, confirmation: $dbName);
    }
}
```

---

## 6. Консолидация дублей шасси и Composer Path Repositories

### 6.1 Карта консолидации всех дублей шасси

| Дублировавшиеся сущности | Единый канонический владелец | Удаляемые / заменяемые дубли |
|---|---|---|
| **SQL-лексер и разбор запросов** | `FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer` (`packages/kernel/src/Database/Sql/`) | Удалить [SqlTokens.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlTokens.php) и [SqlMutationColumns.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/SqlMutationColumns.php). |
| **RFC 8785 JCS + `StreamingJsonLexer` + `JcsDigest`** | `FlexChassis\Kernel\Json\{JcsCanonicalizer,StreamingJsonLexer,JcsDigest,JsonObject,DuplicateJsonKeyException}` (`packages/kernel/src/Json/`) | Удалить `LocalPortTransactionGuard::canonicalJson()` ([LocalPortTransactionGuard.php:183-201](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/LocalPortTransactionGuard.php#L183-L201)); в `packages/wire/src/Jcs/` оставить `class_alias` или перевести импорты на `FlexChassis\Kernel\Json\*` (0 циклических зависимостей: `wire`, `outbox`, `runtime` уже зависят от `kernel`). |
| **UUIDv7 (генератор + валидатор + regex)** | `FlexChassis\Kernel\Identifiers\UuidV7` (`packages/kernel/src/Identifiers/UuidV7.php`) | Удалить дубли из [WireContext.php:12](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireContext.php#L12), [TenantRefBridge.php:22-25](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantRefBridge.php#L22-L25) и [UuidV7.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/UuidV7.php). |
| **Транзакционный раннер** | `FlexChassis\Kernel\Database\TenantSqlTransaction` (`run()` + `customInitializer`) | Удалить [TenantTransactionRunner.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantTransactionRunner.php) после перевода [FlexCrmTenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/FlexCrmTenantSqlTransaction.php#L64-L71) на `TenantSqlTransaction::run(..., customInitializer: ...)`. |
| **Ключи шардов Redis Dirty-Set** | `FlexChassis\Outbox\DirtySet\DirtySetKeySchema` | Убрать копипасту `shardFor()`/`dirtyKey()`/`inflightKey()`/`quarantineKey()` из [RedisDirtySetCoordinator.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L124-L149) и [TenantQuarantinePolicy.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/TenantQuarantinePolicy.php#L59-L84). |
| **Проверка продуктовой нейтральности** | Единый `ChassisProductLiteralTest` в `packages/kernel/tests/` | Удалить 3 ослабленные копии в `packages/{runtime,wire,testing}/tests/`. |
| **Двойная конфигурация `MigrationDownGuard`** | Единый `MigrationDownGuardConfig` | Объединить `assertConfiguredTarget()` и дефолтную ветку в [MigrationDownGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php) с единой проверкой через `hash_equals()`. |

#### Единый `packages/kernel/src/Identifiers/UuidV7.php` (RFC 9562 с монотоническим `rand_a` счётчиком)

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Identifiers;

use InvalidArgumentException;

final class UuidV7
{
    public const string PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';

    private static int $lastMs = 0;
    private static int $lastRandA = 0;

    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function assertValid(string $value, string $label = 'UUIDv7'): string
    {
        if (!self::isValid($value)) {
            throw new InvalidArgumentException(sprintf('Invalid %s "%s".', $label, $value));
        }

        return $value;
    }

    /**
     * Generates a strictly monotonic RFC 9562 UUIDv7 (Method 1: 12-bit rand_a sub-ms counter).
     */
    public static function generate(): string
    {
        [$subSec, $sec] = explode(' ', microtime(false));
        $ms = ((int) $sec) * 1000 + (int) floor(((float) $subSec) * 1000);

        if ($ms > self::$lastMs) {
            self::$lastMs = $ms;
            self::$lastRandA = random_int(0, 0x0FFF);
        } else {
            // Clock same or stepped backward: increment 12-bit counter (overflow advances ms by 1)
            self::$lastRandA++;
            if (self::$lastRandA > 0x0FFF) {
                self::$lastMs++;
                self::$lastRandA = 0;
            }
            $ms = self::$lastMs;
        }

        $timeHex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT);
        $verRandA = str_pad(dechex(0x7000 | (self::$lastRandA & 0x0FFF)), 4, '0', STR_PAD_LEFT);

        $randB = random_bytes(8);
        $randB[0] = chr((ord($randB[0]) & 0x3F) | 0x80);
        $randBHex = bin2hex($randB);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($timeHex, 0, 8),
            substr($timeHex, 8, 4),
            $verRandA,
            substr($randBHex, 0, 4),
            substr($randBHex, 4, 12),
        );
    }
}
```

### 6.2 Подключение `packages/*` через Composer Path Repositories и ликвидация `packages/kernel/vendor/`

1. **Единая версия PHP (`^8.6`) и полные зависимости во всех 5 `packages/*/composer.json`:**
   - [packages/kernel/composer.json](file:///home/vostrikov/projects/flexcrm/packages/kernel/composer.json): `"php": "^8.6"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-mbstring": "*"`, `"ext-pdo": "*"`, `"brick/math": "^1.0"`, `"illuminate/database": "^13.0"`.
   - [packages/wire/composer.json](file:///home/vostrikov/projects/flexcrm/packages/wire/composer.json): `"php": "^8.6"`, `"ext-curl": "*"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-mbstring": "*"`, `"ext-pdo": "*"`, `"axiomasoft/flex-kernel": "^1.0"`, `"illuminate/database": "^13.0"` + `"require-dev": {"phpunit/phpunit": "^12.0 || ^13.0"}`.
   - [packages/outbox/composer.json](file:///home/vostrikov/projects/flexcrm/packages/outbox/composer.json): `"php": "^8.6"`, **удалить неиспользуемый `"psr/clock": "^1.0"`**, оставить `"axiomasoft/flex-kernel": "^1.0"`, `"axiomasoft/flex-wire": "^1.0"`, `"illuminate/database": "^13.0"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-pdo": "*"`, `"ext-redis": "*"`.
   - [packages/runtime/composer.json](file:///home/vostrikov/projects/flexcrm/packages/runtime/composer.json): `"php": "^8.6"`, **добавить недостающие** `"axiomasoft/tenant": "^1.0"`, `"axiomasoft/tenant-laravel": "^1.0"` к `flex-{kernel,wire,outbox}` и `laravel/framework: "^13.44"`.
   - [packages/testing/composer.json](file:///home/vostrikov/projects/flexcrm/packages/testing/composer.json): `"php": "^8.6"`, `flex-{kernel,runtime}: "^1.0"`, `laravel/framework: "^13.44"`, `phpunit/phpunit: "^12.0 || ^13.0"`.

2. **Подключение во всех 6 `apps/{central,crm,files,messenger,feed,ai}/composer.json`:**

```json
{
    "require": {
        "php": "^8.6",
        "axiomasoft/flex-kernel": "1.0.0",
        "axiomasoft/flex-outbox": "1.0.0",
        "axiomasoft/flex-runtime": "1.0.0",
        "axiomasoft/flex-wire": "1.0.0"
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
                    "axiomasoft/flex-outbox": "1.0.0",
                    "axiomasoft/flex-runtime": "1.0.0",
                    "axiomasoft/flex-testing": "1.0.0",
                    "axiomasoft/flex-wire": "1.0.0"
                }
            }
        }
    ]
}
```

3. **Корневой [composer.json](file:///home/vostrikov/projects/flexcrm/composer.json) (единый PHPUnit и dev-инструменты без `packages/kernel/vendor/` и без `laravel/framework` в корне):**

```json
{
  "name": "flexcrm/workspace",
  "description": "FlexCRM monorepo tooling & chassis unit test runner (NO Laravel framework in root)",
  "type": "project",
  "license": "proprietary",
  "require": {
    "php": "^8.6",
    "opis/json-schema": "^2.6"
  },
  "require-dev": {
    "axiomasoft/flex-kernel": "1.0.0",
    "axiomasoft/flex-outbox": "1.0.0",
    "axiomasoft/flex-wire": "1.0.0",
    "phpunit/phpunit": "^12.0 || ^13.0"
  },
  "conflict": {
    "laravel/framework": "*",
    "axiomasoft/corex": "*"
  },
  "repositories": [
    {
      "type": "path",
      "url": "packages/*",
      "options": {
        "symlink": true,
        "reference": "config",
        "versions": {
          "axiomasoft/flex-kernel": "1.0.0",
          "axiomasoft/flex-outbox": "1.0.0",
          "axiomasoft/flex-wire": "1.0.0"
        }
      }
    }
  ]
}
```

4. **Ликвидация всех 4 ссылок на `packages/kernel/vendor/` и ручного автолоадера [packages/runtime/src/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/bootstrap.php):**
   - [Makefile](file:///home/vostrikov/projects/flexcrm/Makefile#L6-L7): `PHP_BIN ?= $(shell command -v php8.6 || command -v php)` и `PHPUNIT ?= vendor/bin/phpunit`.
   - [compose.scenarios.yaml](file:///home/vostrikov/projects/flexcrm/compose.scenarios.yaml#L33): заменить `packages/kernel/vendor/bin/phpunit` → `vendor/bin/phpunit`.
   - [tools/bin/suite](file:///home/vostrikov/projects/flexcrm/tools/bin/suite#L89): `[ROOT."/apps/$cell/vendor/bin/phpunit", ROOT.'/vendor/bin/phpunit']` (удалить `packages/kernel/vendor/bin/phpunit`).
   - [packages/wire/tests/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/wire/tests/bootstrap.php) и [packages/outbox/tests/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/tests/bootstrap.php): заменить на однострочный `require_once dirname(__DIR__, 3).'/vendor/autoload.php';` (удалить `packages/kernel/vendor/autoload.php`, ручной `spl_autoload_register` и `require_once integration_schema_installer.php`).
   - Удалить `packages/runtime/src/bootstrap.php` и все 25 `require_once '.../packages/runtime/src/bootstrap.php'` из `apps/*/bootstrap/app.php`, тестов и `tools/bin/*` после перегенерации `composer.lock`. Добавить `packages/*/vendor/` в `.gitignore` и CI-проверку `test ! -d packages/kernel/vendor`.

---

## 7. Матрица 19 багов → Исправление → Обязательный негативный регрессионный тест

| # | Sev | Файл и класс::метод | Суть исправления | Обязательный негативный регрессионный тест |
|---|---|---|---|---|
| **1** | P0 | [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L62) `handle()` + [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L180-L273) `rejectRequest()` / `verifyResponse()` | Подписывать детерминированные 4xx-отказы ключом `localCell` с привязкой к `request_signature`; различать signed `NotApplied` (`retryable=false` → `DeadLetter`) и unsigned MITM/502 (`Unknown` → `Uncertain`). | `SignedFourXxAndMitmRejectionTest`: (a) `duplicate_json_key` / `invalid_route` / `invalid_signature` → клиент получает `NotApplied(retryable: false)`, `IntentWorker` ставит `dead_letter` за 1 попытку; (b) неподписанный 400 от прокси/MITM → `WireOutcome::Unknown (502)` → `IntentWorker` удерживает `uncertain`. |
| **2** | P1 | [WireSignatureVerifier.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireSignatureVerifier.php#L26-L34) + `NonceReplayStoreInterface` | Проверять `WireContext::$nonce` через атомарный `SET NX PX 65000` для read-операций после проверки HMAC; fail-closed `503` при отказе стора. | `ReadNonceReplayRejectionTest`: повторная отправка того же подписанного read-запроса в пределах 30с → signed `409 replay_detected (NotApplied)`; при падении стора → `503 replay_guard_unavailable`. |
| **3** | P1 | [CurlWireTransport.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/CurlWireTransport.php#L54-L68) `send()` + [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L74-L132) | Добавить `CURLOPT_NOSIGNAL => true`; для `GET`/`HEAD` использовать `CURLOPT_HTTPGET`/`CURLOPT_NOBODY` без `CURLOPT_POSTFIELDS` и запрещать непустое HTTP-тело. | `CurlWireTransportVerbAndSignalTest`: проверка `CURLOPT_NOSIGNAL`, отклонение `GET` с непустым телом, успешный `GET` без `CURLOPT_POSTFIELDS` с дайджестом `'{}'`. |
| **4** | P2 | [JcsCanonicalizer.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Jcs/JcsCanonicalizer.php#L42-L84) → `packages/kernel/src/Json/JcsCanonicalizer.php` | Pure-PHP RFC 8785 Dragon4 через `Brick\Math\BigInteger`, 0 вызовов `ini_set()`. | `JcsRfc8785PureFormatterTest`: выставить `serialize_precision = 14`, прогнать все вектора RFC 8785 Appendix B (`1e-6`, `1e-7`, `1e20`, `1e21`, `5e-324`, `0.3`, `-0.0`, `333333333.33333329`) и доказать, что `ini_get('serialize_precision')` не менялся. |
| **5** | P0 | [StateMachineSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/StateMachineSqlGuard.php#L16-L194) | Привязка фрейма к точным `non-empty-list<string> $allowedTables` (запрет `'*'`); проверка `$gucName` + `$token` в `leave()`; перенос состояния из `private static` в instance `WeakMap`. | `StateMachineCrossTableIsolationTest`: внутри `fire()` на `crm.crm_deals` выполнить `UPDATE tasks.tsk_tasks SET status = 'done'` → `DirectStateMutationException`; проверка mismatch `$gucName` в `leave()` и изоляции двух инстансов гарда. |
| **6** | P0 | [StateMachine.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/StateMachine/StateMachine.php#L78-L118) `extractState()` | Замена `is_callable()` на `method_exists()` + проверка `ReflectionMethod::isPublic()`; чтение magic `__isset`/`__get` без импорта Eloquent. | `StateMachineMagicCallModelTest`: объект с `__call()` (кидающим `BadMethodCallException`) и `__get()`/`__isset()` для `status` (имитация Eloquent `Model`) успешно проходит `fire()`. |
| **7** | P0 | [SqlGuardChain.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlGuardChain.php#L56) `attach()` | Слияние `StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES` (`'*' => ['status','stage_id','state']`) с per-table `protectState()`, 0 обнуления `[]`. | `SqlGuardChainDefaultProtectionTest`: на свежеподключённом `Connection` без вызовов `protectState()` выполнить raw `UPDATE any_table SET status = 'x'` → `DirectStateMutationException`. |
| **8** | P0 | [ContextRequestBoundaryMiddleware.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php#L23-L104) + [RecoveryGenerationFence.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/RecoveryGenerationFence.php#L34-L37) | Синхронный `$this->boundary->handle($request, $pipeline)` с возвратом реального `Response`; RFC 9457 `application/problem+json` для всех ошибок; запрет/detaching streaming responses. | `ContextRequestBoundaryMiddlewarePipelineTest`: (a) внешний middleware видит реальный статус `201` и тело (не пустой 200); (b) `ContextDenied` / `RecoveryGenerationFence` возвращают `application/problem+json` с `type/title/status/detail/error_code/trace_id`; (c) голый `StreamedResponse` внутри фрейма отклоняется. |
| **9** | P1 | [TenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantSqlTransaction.php#L156-L255), [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L92-L189), [SafeTenantRuntime.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SafeTenantRuntime.php#L35), [ConnectionHygiene.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ConnectionHygiene.php#L56-L57) | `WeakMap<PDO, TransportHealth>` (сохраняет `poisoned` после `finally` до `DISCARD ALL`), 0 лишних RTT (`pg_backend_pid`, `pinTimeout`, `PostgresIdentity::verifyOnce`, `pg_advisory_unlock_all`), слияние `TenantTransactionRunner`. | `TenantTransactionPoisonPersistenceAndRttTest`: (a) после `TenantConnectionLostException` повторный `TenantSqlTransaction::run()` на том же `PDO` падает до `ConnectionHygiene::resetAll()`; (b) подсчёт SQL-запросов корневой Wire TX подтверждает 0 вызовов `SET LOCAL statement_timeout`, 0 лишних `pg_backend_pid()`, 1 вызов `PostgresIdentity` на 10 TX. |
| **10** | P1 | [TenantSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/TenantSqlGuard.php#L44-L114) `targets()`, `warmUpIfIdle()`, `assertAllowed()` | Использование `SqlStatementAnalysis::tableReferences` (с учётом схемы, `search_path` и CTE), batch pre-warm RLS до `BEGIN`, проброс `PDOException('25P02')` без маскировки. | `TenantSqlGuardPrecisionAnd25P02Test`: (a) `SELECT id AS crm_deals FROM other.t` и `WITH crm_deals AS (...) SELECT * FROM crm_deals` НЕ срабатывают; (b) `schema_a.items` не задевает `schema_b.items`; (c) в aborted TX (`25P02`) cache miss пробрасывает `PDOException('25P02')`, а не `LogicException`. |
| **11** | P1 | [ScopeContext.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Scope/ScopeContext.php#L123) `__construct()` | Детерминированная сортировка `sort($normalizedVisible, SORT_STRING)`. | `ScopeContextVisibleOrderNestedTxTest`: вложенный `TenantSqlTransaction::run()` с `visibleScopeIds: ['b', 'a']` внутри `['a', 'b']` успешно открывает savepoint без `TenantContextSwitchException`. |
| **12** | P1 | [OrgScopeFacility.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/OrgScopeFacility.php#L40-L124) → `packages/runtime/src/Tenancy/ScopeFacility.php` | Удалить `readonly`-свойства фрейма с `Facility`; хранить immutable `ActiveScopeFrame` строго в `FrameState`. | `ScopeFacilityReentrancyTest`: многократный и вложенный вызов `prepare()/activate()/restore()/verify()` на одном `ScopeFacility` инстансе без `Error: Cannot modify readonly property` и с корректным восстановлением предыдущего фрейма. |
| **13** | P2 | [ProgressHeartbeat.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ProgressHeartbeat.php#L25-L33), [TenantBindingAdapter.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantBindingAdapter.php#L86-L121), [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L209), [MigrationDownGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php#L137), [TestResourceGuard.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/TestResourceGuard.php#L38) | Монотонический `hrtime(true)+boot_id` в `ProgressHeartbeat`; allowlist безопасных PDO-опций + сверка `expires_at` с PG `clock_timestamp()`; `is_expired` из PG в `claim_intents_v1()`; `hash_equals()` в guard'ах. | `MonotonicClockAndPdoOptionsTest`: (a) `ProgressHeartbeat` не реагирует на сдвиг wall-clock; (b) `TenantBindingAdapter` принимает `PDO::ATTR_TIMEOUT => 5` и отвергает `PDO::ATTR_STATEMENT_CLASS`; (c) `IntentWorker` следует `clock_timestamp()` PG; (d) `TestResourceGuard` и `MigrationDownGuard` используют `hash_equals()`. |
| **14** | P0 | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1251-L1317) (`releasedelivery` → `release_delivery_v1`, `claim_deliveries_v1`) | Обновлять `events.published_at = COALESCE(e.published_at, v_now)` при переходе доставки в `dead_letter` (при отсутствии оставшихся `pending`/`leased` доставок). | `OutOfOrderDlqMarksEventPublishedTest`: после `max_deferrals` отложений доставка уходит в `dead_letter` (`out_of_order_timeout`), `events.published_at IS NOT NULL`, и `sweep_unpublished_events_v1()` возвращает `0` строк. |
| **15** | P0 | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1943-L2012) → `GrantDdlBuilder` + [Service.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Service.php#L44-L53) | Выдать `GRANT EXECUTE ON FUNCTION <schema>.consumer_diagnostics_v1()` всем `*_runtime` (`$readinessRoles` / `$publisherRoles`) + `SET statement_timeout = '2s'`. | `ReadinessUnderRuntimeRolePgTest`: подключение под непривилегированной `*_runtime` ролью успешно вызывает `consumer_diagnostics_v1()` и `/ready` возвращает HTTP `200`, при этом `SELECT * FROM integration.events` напрямую по-прежнему даёт `42501`. |
| **16** | P0 | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1730-L1773) `transition_intent_v1()` | Lock-then-clock CTE: `FOR UPDATE`, затем `WHERE li.lease_expires_at > pg_catalog.clock_timestamp()`. | `ExpiredIntentLeaseTransitionRejectedTest`: сдвиг `lease_expires_at` в прошлое (до вызова `expire_submitting_intents_v1`) → `transition_intent_v1()` возвращает `false`, `IntentRepository::transition()` кидает `CustodyCasConflictException`. |
| **17** | P1 | [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L113-L256) `consumeBatch()`, `claimBatch()` | Передавать `$lease` во все settlement-вызовы; сделать `WorkerLease $workerLease` обязательным в `claimBatch()`; использовать `TransactionState::isOpen($db)`. | `FencedConsumerLeaseAndRawPdoTxTest`: (a) при авто-захвате лизы `consumeBatch()` освобождает её в `worker_leases` после батча; (b) хендлер, открывший сырую `$pdo->beginTransaction()`, вызывает `RuntimePoisonedException`. |
| **18** | P1 | [FaultIsolatedWorkerLoop.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php#L85-L94) + `PartitionMaintainer::detachPartitionConcurrently()` | `try/catch` вокруг `requeueTail()`/`complete()` без карантина здорового тенанта + `EX_TEMPFAIL`; `try/finally` восстановление `lock_timeout`/`statement_timeout` после `DETACH PARTITION CONCURRENTLY`. | `WorkerLoopRedisSettlementAndDetachTimeoutTest`: (a) сбой Redis в `complete()` НЕ карантинит аккаунт и вызывает `exitHandler(75)`; (b) после падения `detachPartitionConcurrently()` `SHOW lock_timeout` и `SHOW statement_timeout` возвращены к исходным значениям. |
| **19** | P1 | [DeliverySettlement.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/DeliverySettlement.php#L179), [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L274), [PhpRedisDirtySetClient.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php#L135), [RedisDirtySetCoordinator.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L50-L80) | `ErrorRedactor::redact()` для всех записей ошибок в БД; `EVALSHA` с `NOSCRIPT → SCRIPT LOAD`; lazy-прунинг карантина + rotating cursor `KEYS[5]` без `>512` starvation. | `ErrorRedactorEvalShaAndNoStarvationTest`: (a) `PDOException` с email/паролем/SQL не оставляет PII в `last_error_detail`/`last_error_redacted`; (b) после `SCRIPT FLUSH` `PhpRedisDirtySetClient` восстанавливает скрипт через `NOSCRIPT → SCRIPT LOAD`; (c) при 700 заблокированных аккаунтах в одном шарде аккаунт №701 захватывается за `<= 2` вызова `claimNext()`. |
| **S09 / S17 / S18** | P0/P1 | [GuardedPostgresProvisioner.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/GuardedPostgresProvisioner.php#L164), [TenantTxIsolationOrderLivePgTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php#L37), [ChassisProductLiteralTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/ChassisProductLiteralTest.php) | `flock()` вместо `pg_advisory_lock(..., 0)`; удаление `markTestSkipped`; единый `ChassisProductLiteralTest` по `packages/*/{src,database}`. | `ChassisHygieneGateTest`: (a) `0` совпадений `pg_(try_)?advisory_lock\(` и всех продуктовых литералов по `packages/*/{src,database}`; (b) `--fail-on-skipped` проходит с 0 skipped; (c) валидация `in-tx-allowlist.json` по `in-tx-allowlist.schema.json` + проверка HMAC через `JcsCanonicalizer`. |
