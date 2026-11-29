# Аудит инженерного ядра Edufy (`core-ench` + `packs-int` v6.0): переносимый эталон для FlexCRM

> **Источники фактов (строго верифицированы):**
> - `/home/vostrikov/projects/edufy` (ревизия `6503d7ba6`) + `plan/core-ench/` (`README.md`, `decisions.md` `D01..D11`, `acceptance-matrix.md`, `audit-map.md`, `inventory/baseline.json`, `specs/S00..S18`).
> - `/home/vostrikov/projects/edufy/plan/packs-int/` v6.0 (`00-MASTER-PLAN.md`, `EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md`, `AUDIT-CLOSURE-LEDGER.md` — 5 раундов adversarial-аудита, 268+ пунктов, `specs/01..11`, `examples/`, `phases/`).
> - `/home/vostrikov/projects/flexcrm/plan/artifacts/from-edufy-agent.md` и `/home/vostrikov/projects/flexcrm/plan/00-BRIEF-SYNTHESIS.md`.
>
> **Назначение:** Канонический инженерный blueprint для greenfield-проектирования FlexCRM. Вся школьная доменная специфика Edufy удалена; зафиксированы только продуктово-нейтральные архитектурные инварианты, критичные ловушки интеграции пакетов Axioma и воспроизводимый протокол исполнения плана ИИ-агентами.

---

## 1. Целевой Runtime-стек и Docker-гибрид

В `core-ench` аудировался базовый стек (`PHP ~8.5.0`, `Laravel v13.35.0`, `PostgreSQL 16 + pgvector`, `Redis 7`), который в `packs-int` v6.0 поднят до целевого baseline под `billium`, `vaulter*` и `controllm`. Greenfield-проект FlexCRM стартует **сразу на целевом baseline `packs-int` v6.0**, минуя миграцию PG 16 → PG 19 и legacy-совместимость.

### 1.1 Целевой стек и жёсткие ограничения совместимости

| Компонент | Целевой baseline | Жёсткое инженерное обоснование |
|---|---|---|
| **PHP** | **`^8.6`** в host-приложениях, `billium`, `controllm`; **`>=8.4 <8.7`** в разделяемых пакетах Axioma | `billium` и `agelto` требуют PHP 8.6; удаляется эмуляция `config.platform.php: "8.4.0"`; доступны `#[\NoDiscard]` и `curl_share_init_persistent()` (PHP 8.5+). |
| **Расширения PHP** | `pdo_pgsql`, `pgsql`, `bcmath`, **`sodium`**, `zip`, `xmlreader`, `libxml`, `mbstring`, `zlib`, `intl`, `gd`, `exif`, `sockets`, `pcntl` | `ext-sodium` обязателен для XChaCha20-Poly1305 DEK (`vaulter`) и Ed25519 (`controllm`); `zip`/`xmlreader` — для `vaulter-editor-pro` и `vaulter-sheets`; `bcmath` — для детерминированной денежной/кредитной математики без `float`. |
| **Laravel & Math & WS** | **Laravel `^13.8`** (проверен до `v13.35.0`), **`extra.laravel.dont-discover: ["*"]`**, `withEvents(discover: false)`, **`brick/math ^1.0`**, **`laravel/reverb`** | Нулевое автообнаружение провайдеров/событий (детерминированный порядок бута); `brick/math ^1.0` унифицирует `billium` и `commerz`; `laravel/reverb` — единственный WS-движок realtime. |
| **PostgreSQL** | **`19`** (`postgres:19-alpine` / `pgvector/pgvector:pg19`) | `billium` и `vaulter` `WaitForLsn` требуют PG 19; `vaulter-{ai,editor-pro,sheets}` используют нативный `DEFAULT uuidv7()` (PG 18+). |
| **PG 19 Mount vs `data_directory`** | Монтирование тома: **`/var/lib/postgresql`** (НЕ `/var/lib/postgresql/data`); `data_directory`: **`/var/lib/postgresql/19/docker`** | Изменение layout официального образа PG 18+/19. **Запрещено** задавать `PGDATA=/var/lib/postgresql`. Проверять точку монтирования и `SHOW data_directory` (`^/var/lib/postgresql/19/`) раздельно. |
| **Дисциплина апгрейда PG** *(для будущих major-апгрейдов)* | Разделение **pre-write rollback** (возврат на замороженный том предыдущей версии, 0 потерь) и **post-write forward-recovery** (`pg_basebackup` + WAL-архив; откат назад после записей запрещён) | Ловушки из аудита: `REINDEX DATABASE` и `ANALYZE` нельзя объединять в одном `psql -c`; diff ACL снимать **до** повторного `db grants`; не передавать `--no-acl` в `pg_dump`; ждать архивации WAL (`pg_switch_wal` + `CHECKPOINT` + poll `test -s`) до уничтожения primary. |
| **Redis** | **`7`** (`--appendonly yes --appendfsync everysec --maxmemory <N> --maxmemory-policy noeviction`) | `noeviction` обязателен, если Redis одновременно хранит HTTP-сессии и мьютексы `Schedule::alwaysOnOneServer()` (иначе eviction ломает распределённую блокировку расписаний). |
| **Node.js** | **`>= 26.13.1`** (`node:26.13.1-bookworm-slim`) + системный пакет **`libatomic1`** | Строгий `engines.node` во всех 5 репозиториях `vaulter*`; требуется в 3 Node-сайдкарах **и внутри PHP worker-образа** (для встроенного CLI `@vaulter/editor-pro-docx`). |
| **Антивирус** | **ClamAV `>= 1.5.5`** (`ClamAvContentScanner::MIN_VERSION`) | Fail-closed сканирование до коммита blob/вложения; проверка `zVERSION\0` перед `zINSTREAM\0`. |
| **Packman Spine** | **`axiomasoft/packman` `0.1.2`** (`packages/{core,plugins,schema,panels,devtools}`) — **без `axiomasoft/corex`** | Каталог ядра — **`packages/core`** (НЕ `packages/packman`); `packman-panels` транзитивно требует `packman-schema` (добавлять в allowlist любого admin/BFF-приложения с панелями). |
| **QA & Build стек** | PHPStan `2.3.1`, Larastan `3.13.0`, Deptrac `3.0.0`, ShipMonk `1.8.4`, Opis JSON Schema `2.6.0`, Docker Compose `>= 2.24.4`, pinned `oasdiff` | Изолирован в `tools/composer.json` и `docker/compose.tools.yaml`; никогда не попадает в production-образы сервисов. |

### 1.2 Docker-гибрид и role-per-container hardening (`S10 / D09`)

Один неизменяемый (immutable digest) production-образ на сервис (`docker/app.Dockerfile`: staged build context, `--classmap-authoritative`, `package:discover` probe, build-time OPcache compilation) запускается в нескольких ролевых контейнерах (`compose.prod.yaml`, генерируется `tools/bin/compose-prod` из `apps/*/service.json` + `architecture/manifests/resource-budgets.json`):

- **Роли контейнеров (`<PRODUCT>_PROCESS_ROLE`):** `<id>-http`, `<id>-worker`, `<id>-scheduler`, опциональный `<id>-realtime`, on-demand `console`.
- **Hardened runtime defaults:** `pull_policy: never`, `read_only: true`, `cap_drop: [ALL]`, `security_opt: ['no-new-privileges:true']`, non-root `www-data`, `tmpfs` под `/tmp`, `/run`, `/var/cache/nginx`, `/var/www/html/storage/framework`.
- **OPcache на read-only rootfs:** прогрев на этапе сборки (`warm-opcache.php`) + обязательный **`opcache.file_cache_read_only = 1`**.
- **Устранение гонки copy-up (без `COMPOSE_PARALLEL_LIMIT=1`):** Compose `volume.nocopy: true` + идемпотентный `flock`-защищённый `init-storage.php` (запускается из допущенного digest с `--network=none`, без секретов, без рекурсивного `chown -R` по пользовательским данным); build-метаданные вынесены из `storage` в immutable `/var/www/html/var/...`.
- **Сигналы завершения:** **`SIGQUIT`** для всех `*-http` (`fpm-nginx` / S6 graceful drain); **`SIGTERM`** для `*-worker` и `*-scheduler`.
- **Секреты (только dir-mount):** монтирование каталога **`/run/secrets/<service>:ro`** (`create_host_path: false`) вместо single-file bind mount (который на Linux блокирует inode и ломает атомарную ротацию через `mv`), верификация совпадения inode host vs container в `prod-doctor`.
- **Арифметика памяти:** `container_mem = ceil64(pm_max_children * php_memory_mb + 256M)` для **всех** HTTP-клеток включая BFF (запрет `memory_limit=1G`).
- **Сетевая и runtime-гигиена:** `cache.serializable_classes = false`, `TRUSTED_PROXY=local` (только явные RFC1918/loopback CIDR, никогда `*`), `Schedule::alwaysOnOneServer()`, liveness воркеров/планировщика через `php artisan runtime:progress-check <role>` (`ProgressHeartbeat`), HTTP-пробы `/up` и `/ready`.

---

## 2. Топология монорепозитория и Clean Architecture модулей

### 2.1 Структура apps-per-service монорепозитория

В корне репозитория **нет** Laravel-приложения, корневого `artisan` и корневого `composer test`. Каждая клетка — тонкий composition root со своим `vendor/`.

```text
repo/
├── apps/<cell>/                  # Тонкие Laravel composition roots (owner-клетки и stateless BFF)
│   ├── service.json              # Канонический манифест клетки (валидируется JSON Schema)
│   ├── composer.json / .lock     # Свой vendor; path-репо ТОЛЬКО на ../../packages/* и ../../modules/<cell>/*
│   ├── bootstrap/
│   │   ├── app.php               # 1 строка: return Service::configure(dirname(__DIR__), '<id>')->create();
│   │   ├── providers.php         # Явный упорядоченный список (dont-discover: ["*"])
│   │   └── catalog/*.json        # Генерируемые immutable-каталоги (modules, capabilities, data-ownership)
│   ├── public/index.php
│   ├── artisan
│   └── tests/{Boot,Component}/   # BootTest (без БД), ComponentTest (реальная схема + <schema>_runtime LOGIN)
├── modules/<cell>/<Module>/      # Доменные модули (Composer type: library, владение 1:1 за <cell>)
├── packages/{kernel,wire,outbox,runtime,testing}/   # Продуктово-нейтральное шасси (0 доменной логики)
├── contracts/
│   ├── _shared/                  # JSON Schema 2020-12 конверты (command/success/error/event/scope/money) + errors.json
│   └── <owner>/
│       ├── http/v1/{operations.json, *.schema.json, openapi.generated.json}
│       └── events/{<event>/v<N>.schema.json, asyncapi.generated.json}
├── architecture/
│   ├── manifests/                # modules.json, profiles.json, data-ownership.json, capabilities.json,
│   │                             # resource-budgets.json, unavailable-capabilities.json, version-exceptions.json,
│   │                             # private-packages.json
│   ├── schemas/                  # JSON Schemas валидации service.json, module, catalogs
│   └── generated/                # dependencies.json, modules/<Module>.json, ast-facts/<cell>.json
├── docker/                       # app.Dockerfile, compose.tools.yaml, compose.scenarios.yaml, nginx/, php/
├── compose.yaml                  # Только локальная инфра (PG 19 + Redis 7)
├── compose.prod.yaml             # Генерируется tools/bin/compose-prod (dir-mount /run/secrets/<cell>:ro)
└── tools/                        # Изолированный QA/CLI Composer-проект (не попадает в prod-образы)
    ├── composer.json / .lock     # deptrac, phpstan, larastan, shipmonk, opis/json-schema, pint, rector, testbench
    ├── deptrac/                  # layers.yaml + per-cell modules-<cell>.yaml (0 baseline debt)
    ├── phpstan/                  # 5 Collectors + ExportAstFactsRule + ast-facts.neon
    ├── bin/                      # gate, workspace, contracts, isolation, db, suite, test, context-pack, ctx,
    │                             # impact, image, compose-prod, release-admit, new-service, new-module,
    │                             # docs-check, doctor, dev-contour, core-benchmark, plan-check
    └── tests/static-arch/        # Быстрый zero-Laravel runner (run.php)
```

### 2.2 Типы клеток, физическая изоляция Composer и 5 пакетов шасси

- **Два типа клеток (`service.json`):**
  - `kind: "owner"` — владеет схемой PG (`db.schema`), 1+ модулями, декларациями `provides/consumes.{http,events}`, процессами (`http`, `worker{queues}`, `scheduler`, `console`, опционально `realtime`).
  - `kind: "bff"` — `modules: []`, `db.schema: null`, `connection_cap: 0`, `app_providers`, только `http` + `console`, Redis-сессии/кэш.
- **Физическая изоляция через Composer:**
  - `apps/<cell>/composer.json` подключает path-репозитории **только** к `../../packages/*`, `../../modules/<cell>/*` и транзитивному BFS-замыканию разрешённых приватных пакетов (глобальный запрет на чужие клетки). Классы чужих клеток физически отсутствуют в `vendor/` на сборке, в тестах и в runtime.
  - `options.reference = "config"` и **явный SemVer** в `options.versions` (никогда `'dev-main'`): `packman* = 0.1.2`, `tenant*`/`vaulter*`/`chatom* = 1.0.0` (обязательно `1.0.0` для `chatom`, т.к. сателлиты `chatom-{forum,poll,voice-message}` требуют `^1.0`), `tariffler*`/`billium*`/`commerz*`/`controllm*`/`sockit* = 0.1.0`.
  - При добавлении пакетов **запрещён `composer update --lock`** (оставляет зависимости неразрешёнными); выполнять `COMPOSER_MIRROR_PATH_REPOS=1 composer update <new/pkgs...> --with-all-dependencies --no-interaction`, затем `composer install --no-interaction --no-dev`.
  - Локальный офлайн-фетчер `fetch-private` проверяет 5 отказов fail-closed: (1) побег path-traversal/symlink за `LOCAL_ROOT` до git, (2) отсутствие commit-объекта без `--allow-remote-fallback`, (3) грязный source worktree (`--strict-clean-source`), (4) неверный `HEAD` или грязный checkout в `--check`, (5) сверка каждой пары `(subdir, package_name)` с реальным `composer.json`.

| Пакет шасси | Ключевые примитивы и ответственность (0 бизнес-логики, запрет модульных namespace через `W3`) |
|---|---|
| **`packages/kernel`** | `TenantContext`, `ScopeDescriptor` (`S17`), `BelongsToTenant`/`BelongsToTenantScope`/`TenantQueryBuilder`, `TenantSqlWriteOwnerRegistry`, `TenantSqlOwnerExemptionRegistry`, `TenantSqlCarrierPolicies`; `StateMachinePort`/`StateMachineRegistry`/`HasStateMachine`/`NamedTransition`/`StateMachineSqlGuard`; `DomainEvent`/`RevisionedEvent`/`EventEnvelopeData`/`EventBus`/`EventRegistry`/`EventCodec`/`NotDurable`; `AuditPort`/`AuditRecord`; `RetentionPolicy`/`ErasureHandler`/`RetentionHoldReader`/`PersonalData`/`LocalLifecycleRegistry`. |
| **`packages/wire`** | Синхронный HTTP RPC (`POST /internal/v1/<resource>/<op>`): `ContractCatalog`, `SchemaValidator` (Opis 2020-12); `WireClient` (pre-send валидация схемы, таймауты `connect=0.5s`/`default=2.0s`/`sensitive=8.0s`, **0 авторетраев**, `Outcome::{Applied,NotApplied,Unknown}`, `refuseInsideTransaction()` → `wire.in_transaction`, `#[\NoDiscard]`); `WireKernel` (`route → bearer 401 → allowlist 403 → schema 422 → authz → observeReplay/prepare → AtomicIdempotencyRegistry → revalidate → handler → response schema → remember`); `ContractDouble` + `DoubleServer` (6 fault-сценариев по реальному HTTP). |
| **`packages/outbox`** | Таблицы в каждой owner-схеме: `carrier_outbox` (с явным `origin_scope_type/id`), `carrier_inbox`, `carrier_intents`, `carrier_audit`, `policy_snapshots`. `OutboxWriter`/`LocalEventBus`/`LocalAuditWriter` пишут в одной локальной TX. `Relay::publishPending()` выбирает `FOR UPDATE SKIP LOCKED` вне TX и вызывает `SECURITY DEFINER` `integration.appendevt(...)` (идемпотентно по `event_id`; битые строки уходят в карантин без отката батча). `FencedConsumer` атомарно в одной TX проверяет lease (`lockdelivery`), порядок ревизий, `carrier_inbox`, запускает handler, пишет `carrier_inbox`/`carrier_intents` и вызывает `ackdelivery`. `IntentWorker` исполняет side-effects вне TX. |
| **`packages/runtime`** | `Service::configure($basePath, $id)` (`FileSecrets`, `ServiceIdentity`, `RuntimeServiceProvider`, рендер `CapabilityUnavailable` → `503`); авто-неймспейсинг `cache.prefix`/`redis.prefix`/`session.cookie`/`queue`/`pgsql.search_path` из `service.json`; structured stderr JSON logging (`CorrelationProcessor` + `RedactionProcessor`); fail-closed `Unavailable*` биндинги; `/up` (`HealthController`), `/ready` (`ReadinessController` + `CarrierMetrics`), `ProgressHeartbeat`; `ConnectionHygiene::resetAll()` (`RESET ALL` + `pg_advisory_unlock_all()`) перед каждой очередью; цепочка SQL-гвардов `beforeExecuting`: `ScopeAncestrySqlGuard → StateMachineSqlGuard → TenantSqlGuard`. |
| **`packages/testing`** | `TestResourceGuard` (требует `TEST_RUN_ID`, сверяет `COMMENT ON DATABASE = '<prefix>-test-run:<id>'`, изолирует storage/cache в `runs/<id>` с маркером, запрещает `DB_URL`/`REDIS_URL`/cached config, отключает БД `127.0.0.1:1` на unit-тестах); `ModuleTestCase` (Testbench только с провайдерами модуля); `ServiceComponentTestCase` (полный `bootstrap/app.php` под реальным non-superuser `<schema>_runtime` LOGIN: проверяет невозможность загрузки чужих классов, отказ DDL/`migrations` с `42501`, работу `TenantSqlGuard` и `/up` 200); `OwnerRuntimeFixture`, `CommittedDatabase`, `ServiceWorker`. |

### 2.3 Clean Architecture модуля и двумерный Deptrac (Vertical + Horizontal)

Каждый модуль `modules/<cell>/<Module>/` — независимый Composer-пакет с `CONTEXT.md` (17 фиксированных секций + автогенерируемый блок `<!-- generated:contracts -->`), `database/{migrations,factories,seeders}/`, `resources/events-registry.json`, `tests/{Unit,Feature,Fixtures,Support,owner-boundaries.json}` и строгой слоистой `src/`:

```mermaid
flowchart TB
    subgraph Cell["Owner Cell: apps/{cell}"]
        subgraph ModA["Module A (modules/{cell}/ModuleA)"]
            PresA["Presentation/{Internal,Http,Console}"]
            InfraA["Infrastructure/{Clients,Unavailable,Persistence,Tenancy,Lifecycle,Messaging,Package}"]
            AppA["Application/{Feature VerbObject, Ports/Foreign, Jobs} + Policies"]
            DomA["Domain/{Models,Enums,Events,Fsm,Detectors} (PRIVATE)"]
            ConA["Contracts/{Ports,DTO,Exceptions} (PUBLIC SURFACE)"]
        end
        subgraph ModB["Sibling Module B (same cell)"]
            ConB["ModuleB/Contracts (PUBLIC SURFACE)"]
            IntB["ModuleB/{Domain,Application,Infrastructure,Presentation} (FORBIDDEN)"]
        end
        Chassis["packages/{kernel,wire,outbox,runtime}"]
    end
    ExtPkg["External Business Packages (Billium, Tariffler, Vaulter, Chatom, Commerz, SocKit)"]

    PresA --> AppA
    PresA --> DomA
    PresA --> ConA
    PresA --> InfraA
    InfraA --> AppA
    InfraA --> DomA
    InfraA --> ConA
    InfraA --> ExtPkg
    AppA --> DomA
    AppA --> ConA
    DomA --> ConA
    ModA -. "Allowed via Deptrac DAG" .-> ConB
    ModA -. "Chassis primitives only" .-> Chassis
```

**Правила статических границ (в FlexCRM запускаются с нулевыми baseline-файлами — `0` долга):**
1. **Вертикальный Deptrac (`tools/deptrac/layers.yaml`):**
   - `Contracts` → **`[]`** *(ужесточение FlexCRM по сравнению с legacy `Contracts → [Domain]` в Edufy: чистые интерфейсы, DTO, исключения)*;
   - `Domain` → `[Contracts]` *(запрет Eloquent-моделей чужих модулей и внешних бизнес-пакетов)*;
   - `Application` → `[Domain, Contracts]` *(use-cases именуются `VerbObject` без суффикса `Action`, например `ReserveCredits`, `IssueInvoice`)*;
   - `Infrastructure` → `[Application, Domain, Contracts]` *(единственный слой, куда допускаются namespace `Billium\*`, `Tariffler\*`, `Commerz\*`, `Vaulter\*`, `SocKit\*`, `Chatom\*`, `Tenant\Laravel\*`)*;
   - `Presentation` → `[Application, Domain, Contracts, Infrastructure]`.
2. **Горизонтальный Deptrac (`tools/deptrac/modules-<cell>.yaml`, `S13`):** `ModuleA_Internal` может зависеть только от `ModuleA_Contracts` и разрешённых `ModuleB_Contracts`; любой доступ к `ModuleB_Internal` (в первую очередь `ModuleB\Domain\Models\*`) блокируется; ацикличность `composer.json` `require` между модулями доказывается топологической сортировкой Кана (Kahn DAG test).
3. **Запрет сиротских заглушек:** каждый файл `Infrastructure/Unavailable/*` обязан трассироваться к объявленной операции в `contracts/` или утверждённой записи `unavailable-capabilities.json`.

---

## 3. Незыблемые инженерные инварианты из `core-ench` (`S00..S18`)

| Контур / Spec | Жёсткий инвариант и механизм реализации |
|---|---|
| **S00** *(Execution Contract)* | Машиночитаемый DAG (`execution.json`) + непересекающиеся `write_scope` по волнам (`write-scopes.json`), проверяемые `tools/bin/plan-check`. Source-волны никогда не правят генерируемые (`GEN`) файлы — они фиксируют `canonical_metadata_deltas`, которые применяются только в Barrier-волнах. Каждая задача формирует JSON-валидируемый `evidence/TXX.json`; `skipped`/`not-run` никогда не засчитываются как `pass`. |
| **S01 / D02, D03** *(Wire Contention & Replay)* | Вместо блокирующего `pg_advisory_xact_lock` используется неблокирующий **`pg_try_advisory_xact_lock`** (seed `6051` + общая формула ключа). Конкурентный дубль возвращает **`409 command_in_progress`** (`retryable=true`, `outcome=unknown`, `Retry-After: 1`), **не сохраняется** в `*_wire_commands` и **не авторетраится** `WireClient`. Раскатка — строго reader-first (`CommandInProgress` до включения `WIRE_IDEMPOTENCY_FAIL_FAST`). Разделённый жизненный цикл `WireKernel`: `validate → authorize → read-only find()` вне TX → при наличии вызов read-only **`observeReplay()`** (без side-effects резерва/создания) → `runCommand()` под `try_lock` → **`revalidateCommand()`** (отозванные права дают `403`, никогда устаревший `200`) → replay; иначе `prepareCommand()` вне TX → `runCommand()` → повторный `find()` → execute + `remember()`. Конкурентность тестируется детерминированным PG lock-барьером (ноль `sleep`/race). |
| **S02 / D04** *(RFC 8785 JCS)* | `ksort() + json_encode()` ломает `{}` vs `[]`, числа ES2015, сортировку UTF-16 и дубликаты ключей. Канонизация `input_hash` хранится в **`varchar(96)`** с форматом **`jcs-sha256-v1:<sha256>`** и `CHECK (~ '^([0-9a-f]{64}\|jcs-sha256-v1:[0-9a-f]{64})$')` (при миграции — `NOT VALID` + `VALIDATE CONSTRAINT` без долгого `ACCESS EXCLUSIVE`). Парсинг сырого JSON через `json_decode($raw, false)` с сохранением `stdClass` vs `list`, жёсткий отказ на дубликатах ключей, сортировка ключей по `UTF-16BE`, форматирование чисел по ES2015 (`-0.0 → 0`, golden-векторы Appendix B). *В greenfield FlexCRM стартуем сразу с `jcs-sha256-v1:` без legacy v0 dual-read.* |
| **S03** *(Deadlines, `#[\NoDiscard]`, Tracing)* | Сквозной заголовок **`<Product>-Deadline-Remaining-Ms`** на монотонных часах `hrtime(true)`: `outbound = min(localClassBudget, remaining - 50ms)`, немедленный отказ `Timeout/NotApplied` без отправки при `< 100ms`. Входящий заголовок клампится сверху классом операции (`default: 2000ms`, `sensitive: 8000ms`). SQL `SET LOCAL statement_timeout` строго меньше HTTP-бюджета (`min(remaining - 100ms, 1500ms)` / `5000ms`) против фантомных коммитов. `WireClient::call()` помечен PHP **`#[\NoDiscard]`**. Персистентный пул cURL: `curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT])` — **никогда** `CURL_LOCK_DATA_COOKIE`. Сквозной W3C **`traceparent`** (`00-<32hex>-<16hex>-<2hex>`) через HTTP и Outbox/Integration (новый child span на каждом хопе; битый заголовок не роняет запрос и не влияет на auth). Дедупликация чтений — только in-request (никогда кросс-запросный кэш для consent/auth). |
| **S04 / D06** *(Durable Local Effects & Zero IO in TX)* | **Ноль сетевого и файлового I/O внутри `DB::transaction`** (жёстко блокируется глобальным probe `WireClient::refuseInsideTransaction()` → `wire.in_transaction` при `DB::transactionLevel() > 0`). Локальное состояние обязано идемпотентно финализироваться **даже когда удалённый сервис вернул `$receipt->replayed === true`** (защита от split-brain при падении между remote commit и local commit). Реализация: owner-локальная таблица `*_effects` (ключ `(tenant_id, decision_operation_id)`, CAS-автомат `pending_local → mark_recorded \| archive_pending → archive_completed \| archive_failed`), запись эффекта в одной короткой TX с доменом, не-бросающий fast-hint в `DB::afterCommit` вне TX + периодический CAS-sweep с детерминированными UUIDv5-ключами и exponential backoff. |
| **S05 / D07** *(3-Phase Remote Activation Custody)* | Запрещена генерация нового случайного `operation_id` на ретрае. Протокол **TX1 → Network → TX2**: **TX1** (`lockForUpdate`) один раз выделяет UUIDv7 `activation_operation_id` и сохраняет неизменяемый `sha256` digest всех бизнес-входов (актор, тенант, payload); при несовпадении на повторе — fail-closed **до** сети. **Фаза 2** исполняет удалённую Wire-команду строго вне TX с сохранённым `operation_id`; **запрещено очищать custody** на `timeout/unknown` или `409 command_in_progress`. **TX2** делает compare-and-finalize с проверкой `(id, tenant_id, expected_status, activation_operation_id)`. |
| **S06 / D05** *(Outbox Deferrals, Equal Jitter, `IntentWorker`, `/ready`)* | Gap-отсрочки отделены от сбоев исполнения: колонка `out_of_order_deferrals` в `integration.deliveries`; `MAX_ATTEMPTS = 12` синхронно в SQL и PHP. Fenced `releasedelivery` (проверяет `state='leased'`, `lease_token`, `lease_expires_at > clock_timestamp()`) откатывает `attempts = GREATEST(attempts - 1, 0)`, инкрементирует `out_of_order_deferrals` и ставит **Equal Jitter** `[B/2, B]` (`B = min(30s, 1s * 2^min(d-1, 5))`). Обычный retry backoff тоже использует Equal Jitter (`B = min(3600s, 5s * 2^min(attempts-1, 10))`). **`IntentWorker`:** `DEFAULT_LIMIT = 1`, колонки `claim_token`, `submitting_lease_until`, `attempt_count`; fenced completion проверяет `id + state='submitting' + claim_token + lease > clock_timestamp()`; **истёкший `submitting` переходит в `uncertain` (НИКОГДА слепо в `pending`)**. **`/ready` диагностика:** узкая `SECURITY DEFINER` `integration.consumer_diagnostics_v1()` с фильтром по `session_user` (только агрегаты, 0 payload/PII); `consumer_gap` никогда не даёт `503`; `consumer_quarantined` отделён от `consumer_dead` (`exhausted`). |
| **S07 / D08** *(PostgreSQL Security & 4 Roles)* | Установка любой `SECURITY DEFINER` функции (`CREATE` + `OWNER TO` + `REVOKE FROM PUBLIC` + `GRANT EXECUTE`) выполняется в **одной SQL-транзакции** (нет окна `PUBLIC EXECUTE`). Каждая `SECURITY DEFINER` функция обязана явно заканчивать `search_path` на **`pg_temp`**: `SET search_path = pg_catalog[, integration], pg_temp`. Проверка гейтом **`V7`** (`tools/bin/db verify`) через `array_to_json(p.proconfig)` (обходит баги экранирования `text[]::text`). 4 роли на схему: `<s>_owner` (`NOLOGIN`), `<s>_migrator`, `<s>_maintenance`, `<s>_runtime` (`NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, connection cap, отзыв всех прав `PUBLIC`). Бюджеты через `ALTER ROLE ... SET`: **runtime** (`statement_timeout=5s`, `lock_timeout=1s`, `idle_in_transaction_session_timeout=10s`) vs **migrator/maintenance** (`60s` / `2s` / `30s`). `ConnectionHygiene::resetAll()` возвращает ролевые дефолты. |
| **S08 / D08** *(`TenantSqlTransaction` & InitPlan RLS)* | Запрещено вешать `SET LOCAL` в `TenantContext::runFor()` (оборачивает сетевой I/O). **`TenantSqlTransaction`** выставляет `pg_catalog.set_config('<app>.tenant_*', ..., true)` строго внутри коротких локальных SQL-TX; опциональный `SET TRANSACTION ISOLATION LEVEL ...` выполняется **до** `set_config` (иначе PG бросает `25001`); вложенность того же тенанта через savepoints; **смена тенанта запрещена (`LogicException`)**; детектируется переподключение PDO. Собственные доменные таблицы используют **`ENABLE + FORCE ROW LEVEL SECURITY`** с `USING` + `WITH CHECK` через PG **InitPlan** `(SELECT CASE WHEN current_setting(...) = '...' THEN NULLIF(..., '')::uuid ELSE NULL END)` (fail-closed + index scan, `< +5%` p95). Доказательство в тестах — строго под реальным `NOSUPERUSER NOBYPASSRLS` `<schema>_runtime` и владельцем таблицы (`FORCE`), прямыми PDO-негативами и `EXPLAIN (ANALYZE, BUFFERS)`. *(Исключение для upstream `Billium`: `ENABLE` без `FORCE`, см. §4.6.)* |
| **S09** *(Table Leases & Non-Blocking Partitioning)* | Сессионные `pg_try_advisory_lock` запрещены (ломают PgBouncer и висят при half-open TCP). Взамен — табличные лизы `*_worker_leases` на `clock_timestamp()`: атомарный `INSERT ... ON CONFLICT DO UPDATE WHERE lease_expires_at <= clock_timestamp()`, heartbeat-продление, `DELETE WHERE owner_token = ?` и SQL-фенс `WHERE EXISTS (...)` в каждом state-`UPDATE` против TOCTOU. Обслуживание партиций запускается строго в сервисе-владельце под `*_maintenance` вне TX: `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY` (или `FINALIZE` при `pg_inherits.inhdetachpending = true`), fail-closed при наличии `DEFAULT`-партиции (никогда fallback на `ACCESS EXCLUSIVE`), повторная проверка `relation_oid`, состояния detach и legal holds перед `DROP TABLE` (иначе `ATTACH` обратно). |
| **S10 / D09** *(Container Lifecycle & Hardening)* | Детализация см. §1.2: `volume.nocopy: true` + `flock`-защищённый `init-storage.php` (`--network=none`, 0 секретов), build-артефакты вне `storage` (`/var/www/html/var/...`), `opcache.file_cache_read_only = 1` на `read_only: true` rootfs, `SIGQUIT` (HTTP) / `SIGTERM` (worker/scheduler), dir-mount секреты `/run/secrets/<service>:ro` + inode-сверка, формула памяти `ceil64(pm * php_mem + 256M)`, `cache.serializable_classes = false`, `TRUSTED_PROXY=local`, `Schedule::alwaysOnOneServer()`. |
| **S11** *(BFF & Session Hardening)* | Онлайн-валидация Identity-proof включена fail-closed по умолчанию (`true`); отключение запрещено вне `APP_ENV=testing`; при `unavailable`/таймауте сессия очищается и возвращается `503`. Вместо плоских denylist — **рекурсивная allowlist-проекция входа и выхода** (`MAX_DEPTH`, `MAX_NODES`, `MAX_STRING_BYTES`, per-action схемы; неизвестные ключи отклоняются на входе и рекурсивно вырезаются на выходе). Сессии — только в Redis 7 (`noeviction`), никогда `file` на `tmpfs`. |
| **S12** *(File Custody & PITR Recovery)* | Единая абстракция `FileBytes`/`FilesDisk` на upload/download/purge. `FileBytePurge` подтверждает физическое удаление (`!exists()`) вне TX до записи tombstone `bytes_purged_at`. Запрещена буферизация крупных файлов в PHP-строках: только потоковая выдача `ReadableFileBytes::readStream()` + `StreamedResponse` (`stream_copy_to_stream`, O(1) RAM) или Nginx `X-Accel-Redirect` (путь берётся строго из БД после authz, никогда из запроса). Nginx-директива обязана использовать **`location ^~ /_internal_.../`** (`^~` не даёт regex-правилам статики `~* \.(js\|css)$` перехватить внутренний редирект с `Cache-Control: public, immutable`), `internal;`, `Cache-Control "private, no-store" always;`, `disable_symlinks on from=...`. S3-совместимая условная запись: `ConditionalFileWrite::putIfAbsent()` → `Stored \| AlreadyExists412 \| Conflict409` (`O_CREAT\|O_EXCL` локально, `If-None-Match: "*"` на S3). Жёсткое правило retention: **`GC_retention_hours > PITR_window_hours + 48h`**. Read-only потоковая проверка `files:verify-recovery` (`hash_update_stream` SHA-256). |
| **S13 / D10** *(Static Gates & API Compat)* | 12-шаговый `tools/bin/gate`: `workspace check` (`W1..W11`: владение каталогов/композера, `W3` ноль модулей в `packages/*`, `W6–W7` свежесть lock и выравнивание версий, `W8–W11` `CONTEXT.md`, FK-владение в миграциях `W9`, паритет `new-service`, валидация манифестов); `contracts {check,export,doubles,compat}` + pinned **`oasdiff breaking --fail-on ERR`** (SHA-256 в `oasdiff-tool.json`, сравнение с `git merge-base`); `db verify` (`V1..V7`: схема, 0 объектов в `public`, 0 кросс-схемных FK, владелец `<s>_owner`, `V7` `pg_temp`) + `db matrix` (активные CRUD/DDL/`SET ROLE`-пробы под всеми LOGIN-ролями); Larastan **`noImplicitQueryBuilderCall: true`** в `tools/bin/isolation`; **ShipMonk `composer-dependency-analyser`** на каждый модуль; вертикальный + горизонтальный Deptrac; zero-Laravel `static-arch/run.php` (`SingleWritePathTest`, `TableOwnershipTest`, `TenantBypassTest`, `TenantAmbiguousSqlTest`, `PolicyDefaultsDriftTest`, `ChassisProductLiteralTest`). |
| **S14** *(PHPStan 2.3 AST-Facts)* | Детерминированный `architecture/generated/ast-facts/<cell>.json` из **5 PHPStan 2.3 `Collector`s** (`WireHandlerBinding`, `ContainerPortBinding`, `EloquentTableAccess` включая Laravel 13 `#[Table]`, `CallEdge` включая `DB::transaction` и FSM `fire()`, `CapabilityUse`), агрегируемых в главном процессе через `ExportAstFactsRule implements Rule<CollectedDataNode>` (ноль гонок файлов между воркерами). Покрывает BFF `app/`, нормализует vendor-пути в workspace-relative, считает SHA-256 свежести (`sources/config/vendor_sha256`, проверка `<15ms` без старта PHPStan), при любой ошибке PHPStan выставляет fail-closed `coverage.status = "partial"`. |
| **S15 / D10** *(L0–L3 Agent Context & Drift Gate)* | 4-уровневое fail-closed владение таблицами (`data-ownership.json > modules.json owns_tables > owns_prefixes detector > hard error`). Прогрессивная подача контекста ИИ-агентам: **L0** `AGENTS.md ≤ 2 KB`, **L1** `ctx locate` (`1–2.5 KB`), **L2** `ctx slice` + `context-pack --compact` (`5–12 KB`, `< 150ms`, без старта Laravel/PHPStan, с 5-уровневым тегом `evidence_tier`: `declared_in_catalog \| bound_unavailable \| bound_live \| tested_with_double \| verified_in_live_env`), **L3** точечное чтение файлов. `capabilities --enable` блокируется при устаревшем/частичном `ast-facts`. `tools/bin/impact` сужает проверки до затронутых операций (с fail-safe fallback на `wholeService`/`full` для `_shared`, `packages/`, `tools/` или stale facts). `tools/bin/docs-check` режет дрейф документации негативными regex (`php8.4`, `artisan test`, хардкод `/home/...`). |
| **S16** *(Supply Chain & `binding_mode`)* | Rootless Docker auto-detect + проверка `docker compose >= 2.24.4`. Живой мультисервисный контур `dev-contour up/verify/down` на tmpfs PG (`docker/compose.scenarios.yaml`). Реальный экспорт BuildKit **SPDX SBOM + SLSA v1 Provenance (`mode=max,version=v1`)** через OCI layout / containerd / registry (**запрещён классический `docker --load`**, молча отбрасывающий аттестации), верификация на допущенном digest, запрет секретов в `--build-arg`. `tools/bin/test` автовычисляет закрытый enum **`binding_mode` (`live \| double \| mixed \| unavailable`)** + `synthetic_edges` + криптографический `receipt_binding` (`git_commit`, `input_digest_sha256`, `junit_sha256`). `release-admit` отклоняет ослабленный/отсутствующий `binding_mode`, `skipped > 0` или несовпадение коммита. |
| **S17 / D11** *(Scope Seams)* | Продуктово-нейтральный интерфейс **`ScopeDescriptor`** (`type()`, `columnName()`, `storedValue()`, `allowsNullableScope()`) в `packages/kernel`; параметризация `TenantSqlGuard` и кеша метаданных (ключ `conn\0schema\0table\0column`) через `ScopeDescriptor`; ratchet-тест `ChassisProductLiteralTest` запрещает любые продуктовые литералы в `packages/*`. |
| **S18** *(Benchmarking & Qualification)* | Воспроизводимый `tools/bin/core-benchmark` (cold vs warm `p50/p95/p99`, детерминированные PRNG-сиды, метрики SQL/PG-conn/peak-RSS, fail-closed на любой упавшей итерации). Финальная квалификация (`T46`) — 5-стадийная эскалация (`plan-check → static gates → 15 fault-injection F01..F15 → 8 benchmarks → image/attestation/release-admit`) с нулевой терпимостью к `skipped`/`not-run`. |

---

## 4. Критичные уроки интеграции пакетов из `packs-int` (Specs 01–11)

Ниже — выжимка боевых дефектов, обнаруженных 5 раундами аудита реального кода пакетов Axioma (`~/projects/packages/*`), и обязательные защитные меры.

### 4.1 `Packman` (`0.1.2`) и управление миграциями пакетов (`S21`)
- **Ловушка 5 провайдеров при `packman.schema.auto_load_migrations = false`:** выставить флаг в `RuntimeServiceProvider::register()` и продублировать в `$this->app->booting(...)` недостаточно — 5 upstream-провайдеров безусловно вызывали `$this->loadMigrationsFrom(...)`: `TarifflerServiceProvider`, `SponsorshipServiceProvider`, `QuotasServiceProvider`, `vaulter-ai` `OfficeServiceProvider` и `DocumentsAiServiceProvider`. Требуются upstream-гварды `config('packman.schema.auto_load_migrations', true) === true` во всех 5 провайдерах + **верификационный гейт `S21`**: после бута реальных провайдеров `app('migrator')->paths()` должен содержать **0** путей `vendor/axiomasoft/*` и `.private/*`. Вся DDL пакетов идёт только через host-обёртки в целевую схему (0 объектов в `public`).
- **4-факторный `down()` guard для forward-only обёрток** (безопасный clean-install `migrate:reset` в тестах без риска сноса продовой БД): (1) capability-флаг допуска, (2) `DISPOSABLE=1`, (3) `current_database() === 'clean_' . $TEST_RUN_ID`, (4) `shobj_description` в `pg_database` равен `'<prefix>-test-run:' . $TEST_RUN_ID`.
- **Единый источник ACL:** `db grants` и `db matrix` обязаны читать общую декларацию прав (критично для `Billium` `RuntimeGrants`, где вместо blanket CRUD используются column-level гранты и `SECURITY DEFINER`-рутины).

### 4.2 `Tenant` (`axiomasoft/tenant` + `axiomasoft/tenant-laravel`)
- **Профиль `laravel-scoped` vs `axiomasoft/tenant-postgres`:** в single-DB multi-schema топологии Edufy пакет `axiomasoft/tenant-postgres` **запрещён** (он провижинит отдельные БД и сбрасывает `search_path`). *Для FlexCRM (выделенная БД на аккаунт + логическое дерево компаний внутри БД) выбор между `laravel-scoped` + host DB-резолвером и доработкой `tenant-postgres` требует отдельного ADR с сохранением `search_path` клеток.*
- **Ловушки `FacilitiesValidator` при буте:** каждая отключённая facility (`database`, `session`, `storage`) обязана указывать непустые `owner` и `purpose` в `tenant.shared`. Обязательно разделение на **3 разных стора**: `cache.default` (в `tenant.cache_stores`, НЕ в `tenant.central_cache_stores`), `central` (`tenant.central_cache_stores`) и отдельный `session.store` (`*_session`).
- **Контракт `Tenant\Contracts\Runtime\Facility` (`prepare/activate/restore/verify`):**
  - `SafeTenantRuntime` хранит участников в `WeakMap` → `ParticipantFactory::create()` обязан возвращать **свежий экземпляр на каждый frame**.
  - `SafeTenantRuntime::enter()` регистрирует `[$facility, $state]` **до** `prepare()`, поэтому `restore()`/`verify()` вызываются даже при частичном сбое → писать пошаговые флаги отката в `FrameState` сразу после каждой мутации; nullable предыдущее состояние оборачивать в `['has_prev' => bool, 'value' => ?T]`, чтобы `null` восстанавливался в `null`.
  - **Open-TX poison-on-restore:** `ConnectionHygiene::resetAll()` пропускает соединения с `transactionLevel() > 0`. На выходе из корневого фрейма (`previous()->kind === 'missing'`), если любое PG-соединение осталось в открытой TX, бросать исключение fail-closed → `SafeTenantRuntime` переходит в `RuntimePoisoned` и останавливает воркер вместо утечки транзакции тенанта.
- **`Selection`, `ExtensionRef`, границы HTTP/Queue и две проекции ID:**
  - `Selection::central()` **не принимает `$extensions`** — использовать `Selection::tenant(...)` или `Selection::single(new IsolationIdentity('platform', 'installation'), [$ext])`.
  - `ExtensionRef::$type` строго `CapabilityId` (`vendor:name`), ключи `$refs` — camelCase `<= 48B`, `1..16` записей; единый allowlist в HTTP и Queue кодеках.
  - `ContextRequestBoundary` оборачивает `Http\Kernel` (это **не** Laravel middleware). Для `StreamedResponse`/`BinaryFileResponse` обязан вызываться **`$boundary->send($request, $kernel)`** (`handle()` бросает `unsupported_capability` на стримах).
  - `QueueContextBoundary` замораживает `Selection` на dispatch, вызывает `ConnectionHygiene::resetAll()` на `JobProcessing` **до гидрации моделей** и проверяет восстановление на `JobAttempted`.
  - **Разделять проекции ID:** никогда не передавать строковые `org:<uuid>` / `platform:installation` в PG `uuid`-колонки (`VAULTER_HOST_KEYS=uuid`). Развести `toDomainTenantRef(): string` и `toVaulterHostUuid(): string` (строго 36-символьный lowercase UUID + конфигурируемый platform installation UUID).

### 4.3 `Vaulter` + 4 сателлита (`vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`)
- **74 активные таблицы `v_*`** (31 базовая при `vaulter.modules.webhooks = false` + 43 сателлитные: `ai` 20, `collaboration` 6, `editor-pro` 6, `sheets` 11). В SQL tenant-guard перечислять явно без wildcard `v_*`, разделяя `uuid` `tenant_id`, строковый `varchar` `tenant_id` (`v_idempotency_keys`, 8 базовых `v_ai_*`), косвенные таблицы без `tenant_id` (**`v_ai_dispatches` не имеет `tenant_id`**) и глобальные/смешанные (`v_outbox_consumers`, `v_collaboration_permission_versions`).
- **3 раздельных конфига и DI-SPI:** `vaulter.php` (закрытые 11 ключей через `rejectUnknownKeys()` — не добавлять host-ключи), `vaulter-media.php` (`dedup.scope = 'tenant'` против кросс-тенантной дедупликации), `vaulter-drive.php`. Профили — подклассы `Vaulter\Drive\Profiles\ProfileProvider` (`profile(Profile): Profile`), замораживаются через `ProfileRegistry::freeze()`. Host-SPI (`TenantResolver`, `ResolvesOwnerTenant`, `KeyManagementPort`, `ContentScanner`, `DirectContentUrlSigner`, `NodeDeletionGuard`) биндятся в контейнере, а не в конфиг-массивах.
- **CAS и staged-загрузка (`Media`):** `stage()` находится на **`ContentStore`** (НЕ `BlobStore`): `ContentStore::stage($stream)` → серверный SHA-256 → `ClamAvContentScanner::scan()` (fail-closed, `discard()` при грязном) → `BlobStore::commitStaged($staged, BlobScope::tenant($uuid), $disk)` **вне TX** → внутри TX `BlobPins::pin($snapshot, $ownerType, $refKey)` (порядок локов `owner → blob`). Крупные файлы (`15..500 MiB`) через `v_upload_sessions` с серверным пересчётом SHA-256. В `prepare()` сначала проверять `idempotencyRegistry->find()` **до** `v_upload_sessions.expires_at` (реплей возвращает кэшированный `200`; первичный просроченный запрос даёт не-ретраемый `422 Invalid`, а не `410`).
- **Шифрованная выдача (`ext-sodium` XChaCha20-Poly1305):** `ContentDelivery::directUrl()` жёстко отклоняет зашифрованные blob (`wrapped_dek !== null`). Выдача — только через короткоживущий расшифровывающий `stream_grant` (`stream_url`, TTL `1..300s`, отказ при `> 300s` без молчаливой обрезки). Хранить композитную ссылку `vaulter:{nodeId}:{revisionId}:{blobRef}`, чтобы исторические ревизии оставались читаемыми.
- **Legal Hold и 402-ФЗ ст. 29:** флаг `v_file_revisions.keep_forever` останавливает только `PruneRevisionsCommand`, но **НЕ** `TrashNode`, `PurgeNode`, `DeleteDrive`, `PurgeDriveStepAction::finish`, `DeleteFileRevision`. Требуется upstream SPI `NodeDeletionGuard` (`HTTP 423`, в `P3.1`) + симметричный порядок локов `T(drive agg) → D(v_drives) → N(v_nodes ASC) → F(v_files ASC) → R(v_file_revisions ASC) → H(legal_holds ASC)`. Запрещён `ON DELETE RESTRICT` FK от hold/grant к `v_drives`/`v_file_revisions`. Верхняя исключающая граница хранения: `(reportingYear + max(5, configuredYears) + 1)-01-01T00:00:00Z` с проверкой `clock_timestamp() < hold_until`.
- **Критические баги и особенности 4 сателлитов:**
  1. **`VAULTER_HOST_KEYS=uuid` баги в upstream (исправляются в `P3.1`):** `vaulter-collaboration` (8 файлов с `bigint`/`(int)` — молча понижали UUID-тенантов со `strict` на `standard` room profile), `vaulter-sheets` (8 файлов: `bigint` DDL, `?? 0` в 3 писателях, `'0'`/`0` в `RunWorkbookCommand` и `RunWorkbookExchange`), `vaulter-editor-pro` (`ExchangeOperations.php:966-968` занулял non-int тенантов).
  2. **`@vaulter/collaboration-hub`** (Docker-сайдкар, Hocuspocus v4, `yjs`, HS256 JWT `<= 300s`): `hub.jwt_keys` обязан отличаться от `hub.webhook_secret` (`SecretsInvariant`); `RedisControlTransport` + `drain.cache_store = 'redis'` для субсекундного отзыва ACL; `PermissionVersions::current($driveId)` читает `['drive:<id>', 'global']` парой (SQL-гвард разрешает парный `SELECT`, запрещая запись).
  3. **`@vaulter/editor-pro-docx`:** **встроен в PHP worker-образ** (`NodeDocxExchangeRuntime` запускает локальный `Symfony\Component\Process\Process`), работает **только с DOCX** (`ExchangeFormat::Docx`) поверх `vaulter/rich-text` (без PDF и ЭП), включает защиту от ZIP-бомб.
  4. **`@vaulter/sheets-runtime` (`:3100`, Univer OSS 1.5.2) + `@vaulter/sheets-realtime` (`:3101`, `univer-sheets`):** `vaulter-sheets.realtime.url` отдаётся прямо в браузер через `WorkbookRoomDriver::endpoint()` — обязан быть публичным WSS URL (отдельно от внутреннего healthcheck `:3101`); `vaulter-sheets.exchange.formats` — строго PHP `list<string>`; CSV экспорт/импорт требует нейтрализации формул OWASP CWE-1236 (`=`, `+`, `-`, `@`, `\t`, `\r`).
  5. **`vaulter-ai`:** `vaulter-ai.database.connection === vaulter.database.connection` (иначе бросает `AiDocumentsSchema::assertSameConnectionAsCore()`); поддерживает только структурированные `ResourceType::Text` и `ResourceType::Sheet` (отклонять бинарные PDF); защищать и `middleware`, и `workspace_middleware`. `VaulterPluginActivationGate` — **глобален на процесс**, поэтому per-tenant гейтинг строится из **4 runtime-барьеров**: HTTP middleware + `HostPolicy` (заполнять **оба** поля `inputCostMicrosPerMillion` и `outputCostMicrosPerMillion`, иначе бюджетный лимит не срабатывает) + **два** декоратора `CollaborationProtocolDriver` (`yjs` и `univer-sheets`) + `LlmPort`/`ResumableOfficeExecutor`. Для асинхронного `ResumeOfficeRun` выдавать run-bound шифрованную делегацию `<= 900s` в `v_ai_run_delegations` (НИКОГДА в `v_ai_runs.input`). В resumable executor хранить явный `turn_seq` (не `count($steps)+1`), включать все бюджетные капы в input digest, отказывать при `completed` без `usage`, проверять boolean-возврат `finishRun()` на потерю lease. `ChatEventWakeup` на PG `LISTEN/NOTIFY` требует session-pinned соединения (несовместим с PgBouncer transaction pooling; свыше ~200 SSE-стримов — переезд на Centrifugo `>= 6.9`).

### 4.4 `ControLLM` (новый пакет `packages/controllm`)
- **Чистое 3-стороннее разделение без перекрытий:** `ControLLM` (Ed25519 rate cards/policies, нормализация провайдеров, BCMath COGS `NUMERIC(30,8)` + `billableCreditsMinor` `NUMERIC(38,0)`, output+reasoning clamping, 15-состояний ledger, fsync `ReceiptStore`, `UnknownPolicyGuard`, аналитика) ↔ `Tariffler` (планы, иерархии, квоты, резервы через `axiomasoft/controllm-tariffler`) ↔ `Billium` (AR, перерасход `unit='credit'`, счета/акты/УПД, налоги, PSP/54-ФЗ). 4 Packman-подпакета: `contracts` (L1 pure PHP), `core` (L2), `tariffler` (L3), `testkit` (L4).
- **Математика и клампинг:** ноль `float`, ноль нативного `+` на крупных счётчиках, ноль `(int)`. Префлайт-капы `<= 10^15` micros и `<= 10^28` credit minor. Длительность аудио — только `DualValuationCalculator::ceilMs()` (никогда `bcmul($sec, '1000', 0)`, который усекает `0.0001s` в `0ms`). 3 взаимоисключающих (`oneOf`) `ConversionMode`: `reference_model_anchor`, `cost_multiplier` (аддитивный `10000 + markupBps`), `explicit_per_model_weights` (13 модальностей; при `usage === null` без fallback ставить `reconciliation_required = true`, не выдумывать токены). `OutputClampingCalculator` проверяет платные модальности и по `$card->entry`, и по `$policy`, проверяет `visible + reasoning <= min(requestedCombinedCap ?? hardMaxOutputTokens, hardMaxOutputTokens)` при `thinkingIncludedInOutput === true` и падает fail-closed (`UnprovableUpperBoundException`) при недоказуемой верхней границе под `hardStop`.
- **Криптография, 15-состояний ledger и чеки:** `RateCardSnapshot` подписывается **только Ed25519** (0 HMAC) + PG `EXCLUDE USING gist` на пересечение `tstzrange(valid_from, valid_until, '[)')`. Отдельные ключи идемпотентности на каждый внешний эффект (`external_{reserve,dispatch,capture,overdraft,release,refund}_key`) пишутся в `cllm_external_effect_intents` **до** сети; кредитные суммы — строго в `pending_credits_minor NUMERIC(38,0)` (не в USD-колонке). PG `BEFORE UPDATE` триггер `cllm_metering_records_enforce_transitions()` фиксирует терминальные состояния, разрешает `platform_absorbed` только из `unknown | abandoned_unknown` (никогда из `reconciled_overdraft`) и защищает все `CHECK` через `IS NOT NULL` от 3-значного `UNKNOWN`. `ReceiptStore`: атомарный fsync вне TX, `pinned_receipt_sha256` + `physical_call_id` + `dispatch_fence`. `UnknownPolicyGuard`: row-lock `SELECT ... FROM cllm_policy_accounts ... FOR UPDATE` (`lock_timeout = 2s`).

### 4.5 `Tariffler` (`core` + `sponsorship` + `quotas`)
- **Worktree-риск и базовые контракты:** перед фиксацией `controllm-tariffler` свести две разошедшиеся ветки (`work/E2.1` и `work/E4.2`, где уже есть `E3.1–E3.4` и `SeatOccupancy.php`). `trf_spaces.id` — PG `UUID` (не передавать строковые слаги). Регистрация слота: 5-аргументный `$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')`, причём `version(): string` возвращает `'1'` (не `int`).
- **`held` vs `dispatching`/`pending_reconciliation`:** `SweepReservations` имеет право автоосвобождать **только `held`**; протухший `dispatching` эскалируется в `pending_reconciliation` и **никогда** не освобождается без доказательства.
- **D6 Тотальный физический порядок блокировок** (отвязан от логического spillover `rank`; доказано 0 дедлоков на 20 конкурентных PG-соединениях с синхронным барьером):
  1. Advisory space/command lock (`pg_advisory_xact_lock`)
  2. `sorted(trf_reservations.id ASC)`
  3. `sorted(trf_pools.id / trf_pool_balances.pool_id ASC)`
  4. `sorted(trf_grants.id ASC)`
  5. `sorted(trf_pool_bindings.id / trf_binding_windows.id ASC)`
  6. `sorted(ancestor_sublimit_id ASC)`
  7. `sorted(trf_consent_windows.id ASC)`
  8. Outbox append
- **Split-phase `prepare*()` / `executePrepared*()` (`UsageStore::outsideTransaction()` trap):** штатные команды `ReserveUsage`/`DispatchReservation`/`SettleUsage`/`CorrectUsage` бросают ошибку внутри host-TX. Upstream `PR-7` разделяет их на `prepare*()` (Tx0: `AuthorityVerifier`/`authorizeRevision()`, кэш плана в `WeakMap`) и `executePrepared*()` (внутри host-TX через `CommandJournal::runInTransaction()` с перепроверкой `AuthorityHeads` под локом). Ретраи SQLSTATE `40001`/`40P01`/`55P03` выполняются **снаружи** всей TX идемпотентности (пробрасывать `RetryableTransactionException` до общего `catch (Throwable)` и ловить сырой `PDOException`/`QueryException` на `pg_advisory_xact_lock` и `COMMIT`).
- **Ловушка реплея `authorize_dispatch`:** повторный вызов с тем же `operation_id` возвращает `dispatch_authorized: true` с `replayed === true`. Инициатор **обязан проверять `$result->replayed === false`** + выполнять локальный one-shot CAS до платного вызова LLM.
- **Частичный возврат грантов, 9 Wire v2 операций и закрытие окон:** `GrantLedger::voidGrant()` не имеет параметра `quantity` и аннулирует 100% свободного остатка → частичный рефанд = атомарные `voidGrant()` + `issueGrant(quantity: unused - R, replacedGrantId:, expiresAt:, priority:)`. Контракт Wire v2 (при сохранении v1 для N-1): `budget_preview`, `reserve_v2`, `authorize_dispatch`, `capture_v2` (`confirmed`+`overdraft_follows` | `conservative`), `record_overdraft_v2`, `refund_v2` (через `CorrectUsage`), `release_v2`, `renew_v2` и 5-ключевой `status_v2` (`reservation_id | external_{reserve,capture,overdraft,refund}_key`). Для overage-релея пустые факты ≠ нулевое потребление: требуется Ed25519-подписанное `usage.window_closed` с `producer_seq_watermark` и `facts_merkle_digest | empty_window_proof_digest`. 7 продуктово-нейтральных upstream PR (`PR-1..PR-7`: `FeatureEvaluation::$attributes`/coverage refs, batch `DecideAccess::decideMany`, multi-pool spillover, sublimit chain, `FundingCalendar`, `PoolMode::Capacity`, split-phase TX).

### 4.6 `Billium` (`standalone-billium`)
- **Закрытый конфиг и 2 подключения:** `BilliumOptions::TOP_KEYS` отвергает неизвестные ключи на всех уровнях; `modules.composition => 'standalone-billium'` лежит внутри `modules`; `environment` строго `'test' | 'live'` (нет `'sandbox'`); host-настройки выносить в отдельный конфиг; регистрировать два отдельных PG-подключения (`connection` и `outbox.maintenance_connection`).
- **P0-блокер `PR-0` (не-`public` схема):** помимо 2 214 ссылок `public.billium_*` в 29 миграциях, 51 runtime-файле и `RuntimeGrants::OBJECT`, найдены **2 скрытых runtime-класса с зашитым `public`**:
  1. `Billium\Core\Internal\Runner\LockSet.php:133,137` (`public."..."`);
  2. `Billium\Core\Database\OnlineDdl.php:48,60,indexStatus()` (`public.` regex, `DROP INDEX CONCURRENTLY IF EXISTS public.`, `nspname = 'public'`).
  Оба должны проверяться живыми тестами в целевой схеме (row locking + восстановление invalid concurrent index, 0 объектов `public.billium_*`).
- **Инвариант Tx0 `DatabaseOperationRunner::run()`:** бросает `OperationRunner is root-only` при `transactionLevel() > 0` и сам внутри вызывает `RlsSessionContext::apply()`. Нельзя оборачивать его в `DB::transaction()` (использовать `TransactionContext` participants или последовательные идемпотентные root-команды). Прямые host read-only запросы к `billium_*` выполнять строго в `BEGIN` с явным `RlsSessionContext::apply()`.
- **8-групповая матрица PostgreSQL RLS (151 → 152 таблицы с `billium_document_delivery`):** применяется **`ENABLE ROW LEVEL SECURITY` БЕЗ `FORCE ROW LEVEL SECURITY`** (`enforce_for_table_owner = false`: `*_migrator` как владелец обходит RLS, non-owner `*_runtime` подчиняется). Все предикаты используют `NULLIF(pg_catalog.current_setting(...), '')` (fail-closed при пустом GUC):
  - **Group A (58):** `installation_ref + seller_ref + environment` (`billium_invoice*`, `billium_obligation`, `billium_payment*`, `billium_fiscal_*`, root `billium_execution_*`).
  - **Group B (50):** `seller_ref + environment` **ONLY** — **критичная ловушка: все 11 `billium_document_*` (вкл. `billium_document_legal`, `billium_document_delivery`) и 10 `billium_usage_*` НЕ имеют колонки `installation_ref`!**
  - **Group C (5):** `installation_ref` ONLY (`billium_financial_session`, `billium_installation_state`, `billium_module_*`, `billium_feed_observation_command`).
  - **Group D1 (11):** `seller_ref` ONLY (`billium_rating_{booking,commitment_term,correction,event,source_frontier}`, 6 `billium_schedule_*`).
  - **Group D2a (3):** JSONB `source_scope` (`billium_outbox_command`, `billium_feed_subscription`, `billium_feed_bootstrap_lease`).
  - **Group D2b (2):** `routing_scope_key` (`billium_authority_route`, `billium_intent_binding` → `RoutingScope::key()`, закрывает кросс-селлерную утечку).
  - **Group D3 (20):** parent-FK `EXISTS(...)` (`billium_outbox_command_delivery`, `billium_feed_bootstrap_pin_auth`, `billium_rating_rated_line`, др.).
  - **Group D4 (3):** глобальный control-plane (`billium_event_contract`, `billium_money_commit_log`, `billium_outbox_watermark`) — гейт на non-null `billium.installation_ref` + `RuntimeGrants`.
- **Финансовая безопасность, налоги РФ 2026+ и SPI:**
  - `FinancialAdmissionToken` (`deploymentGeneration`, `attachmentGeneration`, `authorityEpoch`, подпись, TTL `<= 300s`) хранить **вне финансовой БД** (control-plane / `FileSecrets`), чтобы восстановленный бэкап БД не мог инициировать PSP-списания.
  - `TaxSnapshotPort` и `DocumentTaxSnapshotPort` имеют несовместимые сигнатуры `resolve()` → **два отдельных адаптера** поверх общего чистого калькулятора. Никогда не мутировать `$request->convention`; `taxPoint` брать из замороженного базиса документа (не `now()`); математику делегировать `DocumentTaxArithmetic::calculate()`.
  - **Налоги РФ 2026+:** базовая ставка НДС — **22% (`2200 bps`) с 2026-01-01** (20% до 2026); УСН (`usn_6`/`usn_15`) **не означает автоматически** освобождение от НДС (режим `standard | usn_vat_5 | usn_vat_7 | exempt` отдельно по строкам).
  - Прочие ловушки: `billium_document_legal.id` — **`BIGINT GENERATED ALWAYS AS IDENTITY`** (не UUID); `StoreRenderBlob` без доменных метаданных (писать локальный binding `(seller_ref, environment, upload_key)` до `store()`); `PaymentDriver` = 9 методов, `Billium\Execution\Contracts\Fiscal\FiscalDriver` = 6 методов; `ProviderAbsenceVerifier`: 404/timeout/`canceled` никогда не дают `AbsenceCertificate`, HMAC покрывает все поля с UTC-микросекундами (`'Y-m-d\TH:i:s.u\Z'`, не `DATE_ATOM`); единицы проверять через `Codec::forRevision($specRevision)->supportedUnits()`.

### 4.7 `Commerz`
- **Конфиг и мультитенантность:** `StockMode` допускает только `'inventory'` и `'unlimited'` (нет `'mixed'`/`'tracked'`); `SalesOptions::CHECKOUT_KEYS` — закрытый allowlist. В таблицах `cmz_*` нет `tenant_id` (ADR D6) → изоляция через host-маппинг `Store`/`Channel` + entity-link guard на каждом чтении/записи (`S15`).
- **`ORD-01` (multi-seller checkout):** штатный `cmz_orders` имеет `UNIQUE(cart_id)` и падает при `count($splits) > 1`. Чистая PG-схема взаимоисключения single vs group + защиты от cross-cart swap: вставлять `<prefix>cart_placements` **первым** (с `DEFERRABLE INITIALLY DEFERRED` составными FK `(order_id, cart_id)` и `(order_group_id, cart_id)`), затем `<prefix>order_groups` / `<prefix>orders` (со stored generated `placement_mode` + IMMEDIATE FK `(cart_id, placement_mode) → cart_placements(cart_id, mode)` и `UNIQUE(id, cart_id)`). При сплите сначала суммировать линейные `QuotedLine::$adjustments` и `$taxLines` по продавцу, пропорционально делить только order-level скидки/доставку; сравнивать `Money::$amountMinor` + `$currency->code` (не `$money->amount`).
- **Outbox, `paid_at` и pre-PSP заморозка возврата (`E2E-14`):** `Commerz\Outbox\Data\IntegrationEvent` использует `$event->type` (не `$event->name`), payload не содержит позиций (догружать `cmz_order_lines`). Неизменяемый `paid_at` читать строго из `cmz_order_events` (`type = 'payment_state_changed' AND data->>'to' = 'paid'`, никогда `cmz_orders.updated_at`). Так как `sales.refund_succeeded` стреляет **после** выплаты PSP, а `GatewayRefundRequest` не имеет `meta`, проверку квот/использования + атомарную заморозку грантов выполнять **внутри `BilliumPaymentGateway::refund()`**; отказ через `Commerz\Sales\Gateways\Exceptions\PaymentDeclined` (`RefundStatus::Failed`, 0 вызовов PSP); разморозка (`releaseFreeze()`) при терминальном `Failed` в `findRefund()`. Реализовать `SellableProvider` (`Commerz\Ports\Sellables\Contracts\SellableProvider`) и `PiiCipherPort` (AES-256-GCM + HMAC blind index под 152-ФЗ).

### 4.8 `Chatom` + `SocKit` + `Laravel Reverb`
- **`Chatom`:** `Chatom\Plugins\Contracts\Plugin` удалён → реализовывать `Packman\Plugins\Contracts\Registry\ExtensionPlugin` + `Chatom\Plugins\Contracts\ChatomExtension` (`PluginManifest` без параметра `name`). `config/chatom.php`: `spaces` — плоский список FQCN (переживает `config:cache`), `channel_types` — только массивы (классы через `PluginRegistrar::channelType()`). Версия ядра — строго **`"1.0.0"`**. `MessagePurgeMemberV2` чистит только отдельные сообщения → полное удаление субъекта делать host-оркестратором с fail-closed проверкой точного множества spaces **до** первого удаления + durable completion receipt.
- **`Laravel Reverb`:** `reverb:start --host=0.0.0.0 --port=8081` + Redis scaling. `REVERB_APP_SECRET` хранится **только** в сервисе-владельце realtime; BFF проксирует `POST /realtime/auth`. Имена каналов синхронизировать с `Chatom\Realtime\Internal\DefaultChannelNamer`. Crash-safe кросс-сервисный пуш: pre-ACK таблица намерений у консьюмера с **`UNIQUE(source_event_id, recipient_id)`** (не `UNIQUE(source_event_id)`, который отбрасывает второго получателя!) + асинхронный диспетчер Reverb.
- **`SocKit`:** `sockit:make-panel` принимает полные manifest ID `--modules=sockit.posts,sockit.groups` (согласованные с `--connection` и `storage.deployments`). `SurfaceKindId` — dotted kebab-case **без подчёркиваний** (`a.b-c`). `ActionAuthorizer`: никогда не ставить allow-all; обязан разрешать `'sockit.events.deliver'` строго для `ContextProvenance::Worker` + `ActorKind::Service|System` (иначе ломается `OutboxRelay`); использовать точные upstream-имена действий (`reactions.add`/`remove`, `posts.publish`, `groups.create`/`policy`); не допускать DI-рекурсии при оборачивании тарифным декоратором. В `OutboxConsumer::consume()` реальные поля: `$event->eventType` и `$event->payload['post']` (`ResourceRef`), ID событий — 36-символьные UUIDv7 (расширять legacy `CHAR(26)` до `VARCHAR(36/64)`). `Posts::erase` обязан ставить **`body = NULL`** (никогда `''`) под `CHECK ((body IS NOT NULL) = (content_state = 'retained'))`, очищая `post_revisions.body` без перезаписи `action` + добавляя ревизию `'erase'`.

---

## 5. Эталонный формат Markdown-плана, карточек задач и протокола исполнения (`executor != reviewer`)

### 5.1 Структура каталога `plan/<program>/`

```text
plan/<program>/
├── README.md                                  # Навигация, индекс спеков, незыблемые правила для агентов
├── 00-MASTER-PLAN.md                          # Архитектурный Mermaid, целевой стек, SHA репо, протоколы,
│                                              # карта схем БД, матрица контрактов, DAG фаз/задач, релизный DoD
├── EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md    # Роли, матрица N задач, preflight, CLI-команды, жизненный цикл
│                                              # CANDIDATE_SHA, готовый /goal-промпт оркестратора
├── AUDIT-CLOSURE-LEDGER.md                    # Построчный трекинг всех аудит-находок (ID|Severity|Defect|Fix|Proof)
├── specs/01..NN-<topic>.md                    # Глубокие спецификации, каждая с гейтами приёмки и инвариантами
├── examples/{config,contracts,manifests,migrations,php}/   # Верифицированные эталоны под реальные SPI/схемы
└── phases/phase-0X-<slug>/
    ├── PHASE.md                               # Цель, спеки, таблица задач, исполняемый bash-гейт выхода фазы
    └── PX.Y-<task-slug>.md                    # Самодостаточная механическая карточка задачи
```

### 5.2 Анатомия механической карточки задачи (`PX.Y-<slug>.md`)

Каждая карточка содержит **таблицу метаданных** (`Task ID`, `Phase`, `Repository(ies)`, `Executor`, `Independent Reviewer`, `Dependencies`, `Size`, `Coverage Tags`) и **6 обязательных секций**:

1. **§1 Minimal Starting Reads (`Reads`):** явная политика — `Reads` является **минимальным обязательным стартом** (исполнители и ревьюеры вправе читать дополнительные вызываемые SPI, точки входа, DDL и скрипты гейтов; жёстко заблокирован только `Write Set`) + нумерованный список файлов / команда `context-pack`.
2. **§2 Exact `Write Set` (STRICTLY LOCKED):** три подраздела — **Create**, **Modify**, **DO NOT TOUCH** с точными путями и инвариантами содержимого.
3. **§3 Step-by-Step Mechanical Instructions:** пронумерованные шаги с точными сигнатурами классов/методов, SQL-ограничениями, ключами конфигов, CLI-командами и явными ловушками.
4. **§4 Mandatory Tests & Invariants:** точные классы тестов, позитивные/негативные/конкурентные/crash-сценарии и целевой runner.
5. **§5 Exact Acceptance Gate Commands:** copy-pasteable `bash`-блок с `set -euo pipefail`, сохранением логов в gitignored `storage/hybrid/<program>/<TaskId>/` и проверкой JSON через `jq -e`.
6. **§6 Independent Reviewer Checklist (`- [ ]`):** бинарные P0/P1 чекбоксы под самые жёсткие инварианты задачи.

### 5.3 Ростер ролей, OS-песочница `:ro`, `CANDIDATE_SHA` и Double Review

| Роль | Модель / Контур | Полномочия и жёсткие запреты |
|---|---|---|
| **Supervisor-Orchestrator** | `Gemini 4 Hydrogen` | Управляет DAG, сам прогоняет гейты на `CANDIDATE_SHA`, собирает `:ro` snapshot-песочницу, ведёт gitignored `PROGRESS.md`, эскалирует. **Никогда не правит продакшен-код руками.** |
| **Senior Executor** | `codex · gpt-6.2-astra · effort=high` | Инфра, PG/RLS, конкурентность, криптография, upstream PR, платежи, реконсиляция. |
| **Linear Executor** | `codex · gpt-6.2-sol · effort=high` | Скаффолдинг, CRUD, конфиги, BFF-связка, каталоги контрактов, обвязка приёмки. |
| **Independent Reviewer** | **`executor != reviewer` на КАЖДОЙ задаче** | Автор `gpt-6.2-astra` → ревьюер **`Gemini 4 Neon`**; автор `gpt-6.2-sol` → ревьюер **`GPT-6.2-Astra`**. После 2 провалов `sol` — эскалация на `astra` с автопереключением ревьюера на `Gemini 4 Neon`. |
| **Release Gate (финальная задача)** | **Double Review** | Обязательны **две** подписи: `Gemini 4 Neon` + `GPT-6.2-Astra` (отказ от single-signer waiver; при эскалации автора на `astra` саморевью запрещено → `Neon` + пользователь / 3-я не-авторская модель). |

- **Правило параллелизма:** строго **`parallel = 1`** внутри основного монорепозитория; параллельный запуск разрешён только для независимых внешних репозиториев пакетов без зависимостей по DAG.
- **Preflight Gate (до `P0.1`):** проверить доступность всех 3 моделей (жёсткий стоп при недоступности, ноль тихого fallback на автора), закоммитить план и записать неизменяемый `BASE_SHA` + `base_shas` всех репо в `storage/hybrid/<program>/preflight-baseline.json`.
- **Точные CLI-вызовы и истинная OS-изоляция read-only ревью:**
  - Executor (`gpt-6.2-astra` / `gpt-6.2-sol`): `codex -a never exec -s workspace-write -m <model> -c 'model_reasoning_effort="high"' --ephemeral -C <repo> --add-dir <packages_dir> "<prompt>" < /dev/null`.
  - Reviewer (`GPT-6.2-Astra`): `codex -a never exec -s read-only -m gpt-6.2-astra -c 'model_reasoning_effort="high"' --ephemeral -C <snapshot_dir> "<prompt>" < /dev/null`.
  - Reviewer (`Gemini 4 Neon`, `agy`): **`agy --mode plan` и `chmod a-w` НЕ являются OS-границей записи!** Оркестратор экспортирует `git archive` от `CANDIDATE_SHA` (без `.git` и живых worktree) + `changed_files.json` + логи гейтов в `/tmp/review-export-<TaskId>` и запускает `agy` строго внутри **`bwrap --ro-bind /tmp/review-export-<TaskId> /review ...`** (или `docker run --read-only -v ...:/review:ro`), после чего сверяет неизменность SHA и чистоту `git status --porcelain` в живых репо.

```mermaid
sequenceDiagram
    participant Sup as Supervisor Hydrogen
    participant Exe as Executor Astra or Sol
    participant Gate as Acceptance Gates
    participant Rev as Reviewer Neon or Astra RO
    participant Git as Target Branch

    Sup->>Exe: Dispatch PX.Y with workspace-write and locked Write Set
    Exe->>Git: Commit immutable CANDIDATE_SHA on candidate branch - no amend
    Sup->>Gate: Run all section 5 gates directly on CANDIDATE_SHA
    Gate-->>Sup: Separate stdout, stderr, exit code, dynamic summary.json
    Sup->>Sup: Export git archive of CANDIDATE_SHA and logs to /tmp/review-export without .git
    Sup->>Rev: Mount export read-only via bwrap --ro-bind or docker :ro
    alt CHANGES_REQUESTED
        Rev-->>Sup: Findings list
        Sup->>Exe: Fix creates NEW CANDIDATE_SHA invalidating prior signatures
    else APPROVED or Double Review on Release
        Rev-->>Sup: Signed approval binding CANDIDATE_SHA
        Sup->>Git: git merge --ff-only CANDIDATE_SHA - never git commit --amend
        Sup->>Sup: Verify clean git status and write receipt to gitignored PROGRESS.md
    end
```

- **Эталон релизного харнесса (`packs-int-acceptance.sh` blueprint):**
  - Запрещён `set +e` вокруг блоков (маскирует `false; true`): каждый блок запускается дочерним `bash -euo pipefail "$SCRIPT_SELF" --run-block "$n"` с раздельными `block-<N>.{out,err,exit}`.
  - Обязательные независимые переменные `BASE_SHA` (без тихих фолбэков), уникальный `TEST_RUN_ID` с проверкой **отсутствия** предсуществующей БД, in-process DB-квитанции с того же PDO-соединения, верификация SHA-256 JUnit-квитанций против **scenario manifest** (`zero_test_scenarios == 0` и `missing_scenarios == 0`), динамическая сборка `summary.json` (0 захардкоженных нулей), строгая проверка 40-hex `\A[0-9a-f]{40}\z` чистоты всех репо.
  - **3 сквозных доказательства:** (1) чистая установка с нуля + DB ownership/grants/matrix/RLS, (2) живой финансовый crash-recovery drill (инъекция падения между внешним эффектом и локальным коммитом), (3) шифрованный цикл файла (`store → decrypt stream → legal_hold → blocked delete`) под реальной non-owner PG runtime-ролью.
  - **Гигиена Bash/PHP/`jq`:** в гейтах запрещён `php -r 'assert(...)'` (`zend.assertions=-1` пропускает его — писать явный `if (...) exit(1)`); перед негативным `grep` проверять непустоту списка файлов; вызывать `contracts compat --base-dir` с `jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.breaking == 0) and (.errors == 0)'` (вызов без `--base-dir` даёт ложный PASS).

---

## 6. Матрица переноса в FlexCRM: Adopt Verbatim / Adapt / Defer / Drop

Матрица совмещает требования `from-edufy-agent.md`, `00-BRIEF-SYNTHESIS.md` (backend/API+MCP-first, выделенная PG БД на аккаунт + логическое дерево компаний/отделов, кросс-аккаунтный пользователь `flex1.ru`, `Billium` не блокирует первый MVP) и все аудированные паттерны Edufy.

### 6.1 Adopt Verbatim (в шасси и CI FlexCRM с первого коммита)

| Элемент | Обоснование и точка внедрения |
|---|---|
| **Целевой runtime-стек `packs-int` v6.0** | PHP `^8.6` (пакеты `>=8.4 <8.7`), Laravel `^13.8` (`dont-discover: ["*"]`, `withEvents(discover: false)`), PG 19 (`/var/lib/postgresql` mount, `data_directory` `/var/lib/postgresql/19/docker`, нативный `uuidv7()`), Redis 7 (`AOF everysec` + `noeviction`), Node `26.13.1` + `libatomic1`, ClamAV `>= 1.5.5`, `brick/math ^1.0`, `laravel/reverb`, `packman 0.1.2`. |
| **Топология монорепозитория & Clean Architecture** | `apps/<cell>/`, `modules/<cell>/<Module>/`, `packages/{kernel,wire,outbox,runtime,testing}/`, `contracts/`, `architecture/`, `tools/`. Строгие слои + вертикальный (`Contracts → []`) и горизонтальный Deptrac с **нулевым baseline**. |
| **Все инварианты `Wire` & `S01–S05`** | `pg_try_advisory_xact_lock` → `409 command_in_progress` (`Retry-After: 1`), `observeReplay()` / `revalidateCommand()`, **сразу `jcs-sha256-v1:` (RFC 8785) в `varchar(96)`** (0 legacy v0), `<Product>-Deadline-Remaining-Ms` + SQL `statement_timeout < HTTP budget`, `#[\NoDiscard]`, `curl_share_init_persistent([DNS, CONNECT])`, W3C `traceparent`, `WireClient::refuseInsideTransaction()`, durable `*_effects` (идемпотентный локальный эффект при `replayed === true`), 3-phase remote activation (`TX1 UUIDv7+digest → Network → TX2`). |
| **`Outbox`, `S06`, `S07`, `S09`** | `carrier_outbox`/`carrier_inbox`/`carrier_intents`, `out_of_order_deferrals`, `MAX_ATTEMPTS = 12`, Equal Jitter, `IntentWorker` (`DEFAULT_LIMIT=1`, recovery в `uncertain`), `/ready` `consumer_diagnostics_v1()` (`gap` ≠ 503). 4 PG-роли на схему (`owner/migrator/maintenance/runtime`), транзакционный `SECURITY DEFINER` с `pg_temp` (`V7`), role-level таймауты, `ConnectionHygiene::resetAll()`, табличные лизы `*_worker_leases` (0 сессионных `pg_advisory_lock`), `DETACH PARTITION CONCURRENTLY`. |
| **Docker Hardening & File Custody (`S10–S12`)** | `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges`, `volume.nocopy: true` + `flock` `init-storage.php`, `opcache.file_cache_read_only=1`, `SIGQUIT` (HTTP) / `SIGTERM` (worker/scheduler), dir-mount `/run/secrets/<cell>:ro`, формула памяти `ceil64(pm*mem+256M)`. `FileBytes`, `ConditionalFileWrite::putIfAbsent()` (`If-None-Match: "*"`), `StreamedResponse` / `location ^~ /_internal_.../` `X-Accel-Redirect`, `GC > PITR + 48h`, `files:verify-recovery`, онлайн-перепроверка прав при скачивании. |
| **Анти-деградационный CI & L0–L3 (`S00, S13–S16, S18`)** | `W1..W11`, `V1..V7`, `db matrix`, `contracts` + pinned `oasdiff breaking`, Larastan `noImplicitQueryBuilderCall: true`, ShipMonk, `static-arch/run.php`, PHPStan 2.3 5 Collectors (`ast-facts`), L0–L3 `ctx`/`context-pack`, `docs-check` drift gate, `TestResourceGuard`, BuildKit SPDX SBOM + SLSA v1 (OCI/registry, не `--load`), автовыводимый `binding_mode` + `release-admit`, `core-benchmark`. |
| **Протокол Markdown-плана и `executor != reviewer`** | 6-секционная карточка задачи, `AUDIT-CLOSURE-LEDGER.md`, `parallel=1` в монорепо, `bwrap`/Docker `:ro` песочница для `agy`, неизменяемый `CANDIDATE_SHA` + `--ff-only` (0 `amend`), Double Review на релизе, child-process acceptance harness. |
| **Накопленные upstream-PR `packs-int/specs/05`** | Все продуктово-нейтральные фиксы (`auto_load_migrations` в 5 провайдерах, `vaulter` `NodeDeletionGuard` + UUID-фиксы сателлитов, `tariffler` merge + D6 + `PR-1..PR-7`, `billium` `PR-0..PR-2`, `commerz` `ORD-01`, `sockit` 4 PR, общий `controllm`) переиспользуются FlexCRM без дублирования. |

### 6.2 Adapt (целенаправленная структурная адаптация под FlexCRM)

| Область | Как в Edufy | Как адаптировать в FlexCRM |
|---|---|---|
| **Топология клеток** | 14 приложений (`12 owner + 2 BFF`), 215 Wire-операций, высокий fan-out. | **3–5 когезивных макро-клеток** (например: `platform/identity-billing` или `crm-core`, `office/docs` (`Vaulter*`), `comms` (`Chatom`/`SocKit`/Reverb/вебхуки), `ai-mcp` (`ControLLM`/MCP); `web-bff` — пост-MVP). Внутри клетки модули общаются через локальные PHP `Contracts` под жёстким горизонтальным Deptrac, сохраняя дешёвый вынос в отдельный сервис. |
| **2-уровневая тенантность и RLS (`S08 + S17`)** | 1 общая БД, 1-уровневый `TenantKey` (со школьным наследием), RLS как пилот + `ScopeDescriptor`. | **Физический уровень 1:** выделенная PG-БД на купленный аккаунт FlexCRM (провижининг триггером из `flex1.ru`, кросс-аккаунтный пользователь по `identity_id`). **Логический уровень 2 внутри БД:** дерево компаний/холдинга/отделов через чистый `ScopeDescriptor` (`account_id` + `company_id`/`department_id`/`scope_type`). `ENABLE + FORCE ROW LEVEL SECURITY` + InitPlan с **первой таблицы** всех собственных модулей (для `Billium` сохранять `ENABLE` без `FORCE` и 8-групповую матрицу). Отдельный ADR по совместимости `Tenant` (`laravel-scoped` vs per-account DB switching без сноса `search_path`). |
| **БД-транспорт Outbox и кросс-схемные исключения** | 1 БД с `integration` schema + legacy SQL-исключения K1 (`identity`) и K2 (`files`). | **Ноль K1/K2 SQL-хаков** — между клетками только Wire HTTP и Outbox Events. В рамках выделенной БД аккаунта клетки делят схему `integration` (или локальный `carrier_outbox` + HTTP/broker relay за тем же контрактом `OutboxWriter`/`FencedConsumer` при разнесении клеток по разным БД). |
| **Продуктовые неймспейсы и конфиги** | `Edufy\*`, `EDUFY_*`, `Edufy-Deadline-Remaining-Ms`, `https://contracts.edufy.internal/`. | `FlexCrm\*`, `FLEXCRM_*`, `FlexCrm-Deadline-Remaining-Ms`, `https://contracts.flexcrm.internal/`. Убрать legacy `compose.yaml` (root app / `svc-*`) и `compose.prod.files.yaml` — сразу единственный prod-режим с dir-mount секретами. |
| **Расширения пакетов под специфику CRM** | `Tariffler` (`academic_year`), `Vaulter` (DOCX-only, `Text`/`Sheet` в `vaulter-ai`), `Chatom` (внутренний чат), `Billium` (обязателен в ядре). | Проверить в Deep Research / upstream PR: квартальные/годовые каденсы `FundingCalendar` (`quarterly`/`annual`), per-seat/per-company метрики CRM; CRM-инструменты `vaulter-ai` и шаблонизация/PDF-экспорт (вне `vaulter-editor-pro` DOCX-only); привязка `Chatom`-тредов к сущностям CRM (сделки/задачи/документы); слабая связность `Billium` (подключаемый контур, не блокер MVP) + граница к будущей бухгалтерии `AiFina`. |

### 6.3 Defer (Trigger-Gated — чистые швы с дня 1, включение строго по метрикам)

| Технология / Контур | Подготовленный шов с дня 1 | Измеримый триггер включения |
|---|---|---|
| **PgBouncer (dual-pool 6432/5432)** | Ноль сессионных `pg_advisory_lock` (`S09`), `SET LOCAL` в `TenantSqlTransaction` (`S08`), role-level таймауты (`S07`). | Пик `pg_stat_activity > 70%` от `max_connections` или `cl_waiting > 0`. |
| **Внешний брокер (NATS JetStream / Kafka / RabbitMQ)** | Интерфейс `EventPublisher` / `OutboxWriter` / `Relay` / `FencedConsumer` + AsyncAPI 3.0. | Устойчивый поток `> 200–500 events/s` или неуправляемый MVCC bloat таблиц доставки. |
| **Temporal / BPM-движок** | `carrier_intents` + `IntentWorker` + `*_effects` + идемпотентные Wire-команды доменов. | `> 10` многонедельных ветвящихся кросс-клеточных воронок/согласований (выносится отдельным сервисом `automation`, а не ядром CRM). |
| **Kubernetes / Multi-Host HA** | Immutable digest-образы, `read_only: true`, `/up`+`/ready`, `SIGQUIT`/`SIGTERM`, Redis-сессии, `alwaysOnOneServer()`. | `>= 3–4` вычислительных узла. |
| **Выделенный S3-кластер (вместо локального MinIO/диска)** | `FileBytes` + `ConditionalFileWrite` (`If-None-Match: "*"`) + потоковая выдача + `GC > PITR + 48h`. *(В FlexCRM S3-совместимый MinIO локально / S3 в проде закладывается с первого дня по `from-edufy-agent.md`.)* | Продовый cutover / объём `> 500 GB` / `> 1` HTTP-узел файлов. |
| **Centrifugo `>= 6.9` (вместо PG `LISTEN/NOTIFY` в `vaulter-ai`)** | Изолированный адаптер wakeup-уведомлений в `vaulter-ai`. | `> ~200` одновременных SSE-стримов или ввод PgBouncer transaction pooling. |
| **Выделенный `pgvector` / Octane / FrankenPHP** | Scoped DI-биндинги (`scoped()`, без мутабельных request-синглтонов) и AI/search порты. | `> 3–5M` векторов / buffer cache hit `< 98%` или доказанный ботлнек бута PHP-FPM. |
| **Фронтенд / `web-bff`, вертикальные приложения, `AiFina`** | OpenAPI 3.1 + MCP контракты, `Tariffler` feature-gates, `Billium AccountingMapper`. | Стабилизация backend-ядра MVP. |
| **Вынос шасси в внешний Private Packagist / Copier** | `packages/*` в монорепо под гейтами `W3` и `ChassisProductLiteralTest` (`0` продуктовых литералов). | Появление второго продукта, активно потребляющего шасси FlexCRM. |

### 6.4 Drop (полный отказ в FlexCRM)

- Вся школьно-государственная доменная модель Edufy (`school_id`, `ministry`, `club`, `student`, minor consent, 44-ФЗ школьные привязки).
- Кросс-схемные SQL-исключения `K1` (`identity.assert_canonical_reference_v1`) и `K2` (`files.commit_binding_v1`).
- Legacy v0 `input_hash` dual-read (`ksort() + json_encode()`) и двухфазная миграция `varchar(96)` (greenfield сразу на `jcs-sha256-v1:`).
- Миграционный долг и легаси-реестры: `contracts/_cutover/`, `architecture/ledger/test-migration.json`, `architecture/ledger/table-ownership-baseline.json`, непустые Deptrac-бейзлайны, legacy `compose.yaml` с root app и `svc-*` профилями.
- Слепое переиспользование прикладных модулей `corex` (`corex-access`, `corex-tenancy`, `flex/crm`) — вместо них используются чистый `packman 0.1.2`, `AzGuard`, `Tariffler`, `Tenant` и продуктово-нейтральное шасси `packages/*`.
- Приватная стадия сборки документации VitePress внутри app-образов (не нужна в backend/API-first MVP).
