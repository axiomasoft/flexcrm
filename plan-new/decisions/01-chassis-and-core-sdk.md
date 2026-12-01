# Кластер 01: Ядро, Шасси, Пакеты Axioma (Open-Core), Core SDK и Композиция клеток (ADR-N01 … ADR-N06)

> **Статус:** Заморожено консилиумом. Подчиняется [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (§1 Quick Reference Law, §2 Кластер 01, §3 CF-01/04/05/07/09/10/14/20/22).
> **Целевой стек:** **PHP 8.6**, **Laravel 13.44**, **PostgreSQL 19**, **Redis 7**.

---

## 0. Общая картина кластера

```mermaid
flowchart TB
  subgraph R0["Кольцо 0: нейтральное шасси FlexChassis (S17, 0 продуктовых литералов)"]
    K["packages/kernel<br/>FlexChassis\\Kernel<br/>ChassisBrandConfig + Single-Pass SQL + JCS + UuidV7"]
    W["packages/wire<br/>FlexChassis\\Wire"]
    O["packages/outbox<br/>FlexChassis\\Outbox"]
    RT["packages/runtime<br/>FlexChassis\\Runtime<br/>OperationPipeline + ManifestCompiler"]
    T["packages/testing<br/>FlexChassis\\Testing"]
  end
  subgraph R05["Кольцо 0.5: собственные пакеты Axioma (.private-vendor/*, Open-Core Ready)"]
    AX["18 пакетов axiomasoft/*<br/>azguard · tenant · tariffler · billium · commerz<br/>controllm · vaulter* · chatom · sockit · notific<br/>knowkit · agentools · packman · proxyma<br/>(компактное ядро + чистые SPI-точки, 0 FlexCrm\\*)"]
  end
  subgraph R1["Кольцо 1: продуктовый Core SDK (0 I/O)"]
    SDK["packages/sdk<br/>FlexCrm\\Sdk<br/>Access · Federation (шов iFina) · TariffGate"]
    BR["FlexCrm\\Sdk\\Bridge<br/>(точка сборки клетки)"]
  end
  subgraph MOD["Продуктовая логика"]
    M["modules/&lt;cell&gt;/&lt;Module&gt;<br/>FlexCrm\\Modules\\*"]
    V["modules/verticals/&lt;Vertical&gt;<br/>FlexCrm\\Verticals\\*"]
  end
  subgraph APPS["6 клеток apps/*"]
    A["central · crm · files · messenger · feed · ai<br/>App\\"]
  end
  W --> K
  O --> K & W
  RT --> K & W & O & AX
  T --> K & W & O & RT
  SDK --> K
  BR --> SDK & RT
  M --> SDK & K & AX
  V --> SDK & K & AX
  A --> BR & M & V & RT & AX
```

| ADR | Суть | Связанные S-правила | Закрываемые конфликты |
|---|---|---|---|
| N01 | Многокольцевая архитектура: Кольцо 0 (`FlexChassis\*`), Кольцо 0.5 (`.private-vendor/*` Open-Core), Кольцо 1 (`FlexCrm\Sdk\*`), `Access`, шов `iFina` | S15, S17, S21 | CF-01, CF-04, CF-22 |
| N02 | `ModuleManifest` и AOT `ManifestCompiler` (инжекция `ChassisBrandConfig`) | S02, S13, S15, S17 | — (запрет статических `mcp-tools.json`) |
| N03 | `OperationDefinition` и `OperationPipeline` | S03, S04, S05, S08, S11 | CF-05, CF-09, CF-10, CF-14 |
| N04 | `DomainProblem` и `ProblemProjector` | S01, S11, S13 | — (54 класса → 1) |
| N05 | Composer `path`-репозитории, Open-Core доработка `.private-vendor/*` и ликвидация `packages/kernel/vendor/` | S10, S14, S21 | — |
| N06 | Ликвидация всех 7 утечек `S17` через `ChassisBrandConfig`, консолидация дублей и ремонт всех 19 P0/P1 багов шасси | S01–S09, S11, S17, S18 | CF-07, CF-10, CF-14, CF-20 |

---

## ADR-N01. Многокольцевое ядро: `FlexChassis\*`, Кольцо 0.5 Axioma (Open-Core), `FlexCrm\Sdk\*`, `Access` и посадочный шов под `iFina`

### 1. Контекст и фактические дефекты

| # | Дефект или конфликт |
|---|---|
| 1 | Конфликт CF-01: расхождение между `packages/sdk` (`FlexCrm\Sdk\`) и `packages/core-sdk` (`FlexChassis\CoreSdk\`). |
| 2 | Параллельные пространства имён `FlexCrm\Core\Sdk\*` и `FlexCrm\Kernel\*` размывают границу шасси и продукта. |
| 3 | Декларативные атрибуты смешаны с I/O-пайплайном исполнения: SDK тянет за собой рантайм и инфраструктуру. |
| 4 | В `packages/{kernel,wire,outbox,runtime,testing}/src` и `database/` присутствуют 7 продуктовых утечек `S17` (запрещены литералы `flexcrm`, `company_id`, `vaulter`, `comms`, `cns`, `aifina` и др.), а в `packages/kernel` ошибочно присутствует `TariffGatePort`. |
| 5 | Смешанное именование портов (CF-04): `*Port`, `*Interface` и чистые ролевые имена в доменных модулях. |
| 6 | Отсутствие зафиксированного правила по доработке 18 собственных пакетов Кольца 0.5 (`.private-vendor/*`, `axiomasoft/*`) порождает костыли-обходы в `modules/*` либо протаскивание бизнес-терминов FlexCRM в ядро пакетов. |
| 7 | Устаревшее имя модуля и пространства прав `AccessControl` вместо канонического `Access` (`ADR-N08`). |
| 8 | Конфликт CF-22: жёсткий regex-бан `aifina` в `CanonicalToolRegistry.php:21` при отсутствии отдельной 1st-party системы `iFina` в текущем цикле разработки требует закладки универсального посадочного шва без реализации самой `iFina` в монорепо CRM. |

### 2. Принятое решение

#### 2.1. Кольцо 0 — нейтральное шасси (`FlexChassis\*`)

| Каталог | Composer | PSR-4 | Допустимые зависимости |
|---|---|---|---|
| `packages/kernel` | `axiomasoft/flex-kernel` | `FlexChassis\Kernel\` | только PHP, `brick/math`, `illuminate/database` и PSR |
| `packages/wire` | `axiomasoft/flex-wire` | `FlexChassis\Wire\` | `kernel`, `illuminate/database` |
| `packages/outbox` | `axiomasoft/flex-outbox` | `FlexChassis\Outbox\` | `kernel`, `wire`, `illuminate/database` |
| `packages/runtime` | `axiomasoft/flex-runtime` | `FlexChassis\Runtime\` | `kernel`, `wire`, `outbox`, `axiomasoft/tenant`, `axiomasoft/tenant-laravel`, `laravel/framework` |
| `packages/testing` | `axiomasoft/flex-testing` | `FlexChassis\Testing\` | всё Кольцо 0, `laravel/framework`, `phpunit/phpunit` |

- В Кольце 0 поддерживается **строгая нейтральность `S17` (`0` продуктовых литералов в `src/` и `database/`)**: все продуктовые префиксы URN (`'urn:flexcrm:error'`), GUC (`'flexcrm.'`), HTTP-заголовков (`'FlexCrm-'`), имена scope-клеймов, список клеток и карты ролей/статусов инжектируются из хоста (`packages/sdk` и `apps/*`) через [`ChassisBrandConfig`](#22-нейтрализация-s17-инжекция-chassisbrandconfig) и специализированные конфиг-объекты.
- `TariffGatePort` из `packages/kernel` удаляется: контракт `TariffGate` живёт строго в Кольце 1 (`packages/sdk`).

#### 2.2. Кольцо 0.5 — собственные пакеты Axioma (`.private-vendor/*`, `axiomasoft/*`) в философии Open-Core Ready

18 собственных пакетов автора в `.private-vendor/*` (`axiomasoft/*`: `azguard`, `tariffler`, `billium`, `commerz`, `controllm`, `vaulter*`, `chatom`, `sockit`, `notific`, `knowkit`, `agentools`, `packman`, `proxyma`, `tenant` — включая `axiomasoft/tenant`, `axiomasoft/tenant-laravel`, `knowkit/mcp-bridge`, `vaulter-ai`) образуют **Кольцо 0.5**:

1. **Upstream-доработка разрешена и рекомендуется:** начиная с `E0.1`, `E0.2` и во всех последующих фазах необходимые расширения функциональности вносятся непосредственно в исходники `.private-vendor/*` вместо написания костылей и обходных адаптеров в `modules/*`.
2. **Философия Open-Core Ready:** каждый пакет `axiomasoft/*` поддерживается как **компактное, мощное, самодостаточное доменно-нейтральное ядро с чистыми расширяемыми SPI-точками и стратегиями** (например, `AzGuard\Contracts\Sources\ProvidesPermissions`, `Tenant\Contracts\Runtime\Facility`, `Tenant\Contracts\Runtime\FrameState`), готовое к выделению и публикации части пакетов в open-source.
3. **Жёсткие запреты для Кольца 0.5:**
   - **0 импортов `FlexCrm\*` или `App\*`** и **0 бизнес-терминов FlexCRM** (сделки, компании, вертикали, счета CRM и т.п.) внутри ядра пакетов `.private-vendor/*`.
   - **0 автозагрузки вендорных миграций (`S21`):** `loadMigrationsFrom()` из вендора запрещён; все миграции БД живут под контролем хоста и `RuntimeServiceProvider` принудительно блокирует `packman.schema.auto_load_migrations` (через конфиг-реестр `runtime.pinned_config_false`).
   - **Неприкосновенность устоявшихся публичных вендорных FQCN** при рефакторинге модулей: продуктовые адаптеры реализуют SPI-контракты вендора (например, `PermissionCatalogContributor` в `packages/sdk` поверх `AzGuard\Contracts\Sources\ProvidesPermissions`, `ScopeFacility` поверх `Tenant\Contracts\Runtime\Facility`), не ломая обратную совместимость Кольца 0.5.

#### 2.3. Кольцо 1 — продуктовый Core SDK (`packages/sdk`)

`packages/sdk` → Composer **`axiomasoft/flex-sdk`** → PSR-4 **`FlexCrm\Sdk\`**. **Строго 0 I/O**: только чистые контракты, атрибуты PHP 8.6, DTO, `EntityRef`, дескрипторы прав, настроек, вертикалей и федерации. В SDK запрещены фасады Laravel, `PDO`, `Redis`, HTTP-клиенты и файловые операции.

**Структура `packages/sdk/src/`:**

```text
packages/sdk/src/
  Module/               ModuleManifest, ModuleDefinition, Cell, ModuleKind, ModuleSlug
  Operation/            Action, Query, OperationContext, IdempotencyMode, TxMode
  Operation/Attribute/  Operation, ExposeRest, ExposeWire, ExposeMcp, McpInternalOnly
  Entity/               EntityTypeKey, EntityRef
  Access/               PermissionDescriptor, PermissionCatalogContributor   # переименовано из AccessControl (ADR-N08)
  Billing/              TariffGate                                          # перенесено из kernel (S17)
  Settings/             ModuleSettingsContributor, SettingDescriptor
  Federation/           FederatedModuleContract, SiblingSsoDelegation, AppPlacement, FederatedMcpNamespaceMount
  Id/                   AccountId, CompanyId, UserId, RoleId
  Bridge/               ← единственное место SDK, которому разрешены контракты FlexChassis\Runtime\Contracts\*
```

**Ключевые типы Кольца 0 и Кольца 1:**

```php
<?php declare(strict_types=1);

namespace FlexChassis\Kernel\Context;

use FlexChassis\Kernel\Time\Deadline;

/** Нейтральный контекст исполнения: не знает ни про account, ни про company (S17). */
final readonly class ExecutionContext
{
    /** @param array<non-empty-string, scalar|null> $attributes  непрозрачные для шасси атрибуты хоста */
    public function __construct(
        public TenantBinding $tenant,            // непрозрачные tenantKey + bindingProof
        public PrincipalRef $principal,          // непрозрачные subject + roleKey
        public OperationId $operationId,
        public Deadline $deadline,               // монотонный (S03)
        public ?IdempotencyKey $idempotencyKey,
        public TraceParent $trace,
        public array $attributes = [],
    ) {}
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Operation;

use FlexChassis\Kernel\Context\{IdempotencyKey, OperationId, TraceParent};
use FlexChassis\Kernel\Time\Deadline;
use FlexCrm\Sdk\Id\{AccountId, CompanyId, RoleId, UserId};

/** Продуктовая проекция ExecutionContext; строится только в FlexCrm\Sdk\Bridge. */
final readonly class OperationContext
{
    /** @param list<CompanyId> $visibleCompanyIds */
    public function __construct(
        public AccountId $accountId,
        public CompanyId $activeCompanyId,
        public array $visibleCompanyIds,
        public UserId $actorUserId,
        public RoleId $activeRoleId,             // ровно одна активная роль (|active_roles| = 1)
        public OperationId $operationId,
        public Deadline $deadline,
        public ?IdempotencyKey $idempotencyKey,
        public TraceParent $trace,
    ) {}
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

final readonly class EntityTypeKey
{
    private const string PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/'; // <domain>.<entity> | sp.<slug>

    private function __construct(public string $value) {}

    public static function of(string $value): self
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException('entity_type_key.invalid');
        }
        return new self($value);
    }
}

final readonly class EntityRef
{
    public function __construct(public EntityTypeKey $type, public string $id) {}
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Bridge;

use FlexChassis\Kernel\Context\ExecutionContext;
use FlexCrm\Sdk\Operation\OperationContext;

/** Чистый маппинг без I/O; реализацию регистрирует клетка (apps/<cell>). */
interface OperationContextFactory
{
    #[\NoDiscard]
    public function fromExecution(ExecutionContext $ctx): OperationContext;
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Billing;

use FlexCrm\Sdk\Operation\OperationContext;

/** Продуктовый тарифный шлюз: живёт строго в Кольце 1 (packages/sdk), удалён из packages/kernel (S17). */
interface TariffGate
{
    #[\NoDiscard]
    public function allowsSlot(OperationContext $ctx, string $slotKey): bool;
}
```

#### 2.4. Переименование `AccessControl → Access` и правило посадочного шва под отдельно разрабатываемую `iFina` (`aifina`)

1. **Переименование `AccessControl → Access` (ADR-N08):** во всех пространствах имён SDK (`FlexCrm\Sdk\Access\*`), модулях (`modules/central/Access`, `FlexCrm\Modules\Access\`, Composer `flexcrm/mod-access`) и схеме БД (`access`, таблицы `access.acc_app_seat_assignments`, `access.acc_seat_pool_caps`, процедура `access.verify_epoch_fence_v1`) используется исключительно короткое имя `Access`. Ссылки на `AccessControl` запрещены.
2. **Посадочный шов под отдельно разрабатываемую `iFina` (`aifina`, CF-22 / ADR-N24 / ADR-N38):**
   - **Сама система `iFina` (`aifina`) разрабатывается отдельно и в текущий цикл реализации FlexCRM не входит.** Создание кода `iFina` внутри монорепо CRM, требование живого бэкенда `iFina` для прохождения этапов приёмки или заведение дублирующей вертикали `Accounting` запрещены.
   - В текущем контуре в Кольце 1 (`FlexCrm\Sdk\Federation\*`), схеме манифеста `app-manifest.v2.schema.json`, модуле `Billing` и `McpHub` закладывается **100% готовое посадочное место (Seam)**:
     - `FederatedModuleContract`, `SiblingSsoDelegation` и слоты `AppPlacements` с режимом `federated_shell_mfe` под единый `@flexcrm/ui-kit` (без чужеродного `iframe`) для `external_app` уровня доверия `trust_tier = first_party_sibling` (и `verified_partner`);
     - резерв тарифного слота `app:accounting` в статусе `reserved_seam`;
     - сохранение N−1 контракта `AiFinaExportPort::pull()` / `acknowledge()` в `Billing`;
     - механизм `FederatedMcpNamespaceMount` в `McpHub` и замена жёсткого regex-бана `aifina` в `CanonicalToolRegistry` (`CanonicalToolRegistry.php:21`) на манифестный допуск (проверяется в тестах на mock-провайдере `first_party_sibling`).
   - Боевая стыковка с живой `iFina` выполняется отдельным этапом после готовности самой `iFina`, при этом в Кольце 0 (`packages/{kernel,wire,outbox,runtime,testing}/src/`) литерал `aifina` остаётся под жёстким запретом `S17`.

#### 2.5. Именование интерфейсов (CF-04)

- В `packages/sdk`, `modules/**` и `modules/verticals/**` используются чистые ролевые имена без суффиксов: `DealRepository`, `EntityAuthority`, `DigestMailer`, `TariffGate` в `Domain/Contracts/` или `Application/Contracts/`; реализации — `PgDealRepository`, `WireEntityAuthority`, `RedisAclCache`.
- В `packages/kernel` сохраняются публичные `*Port` (за исключением удалённого `TariffGatePort`) с версионированными алиасами.
- Вендорные FQCN (`.private-vendor/*`) не меняются.

### 3. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| `packages/core-sdk` + `FlexChassis\CoreSdk\*` | Продуктовые понятия попадают в нейтральное пространство `FlexChassis`, нарушая `S17` на уровне имён. |
| `FlexCrm\Core\Sdk\*`, `FlexCrm\Kernel\*` | Появляется третье «ядро» с неясным владельцем (`S15`) и дублируется `FlexChassis\Kernel`. |
| SDK с I/O (фасады Laravel, PDO, Redis) | Модули перестают тестироваться без инфраструктуры; возникает цикл SDK ↔ runtime; I/O утекает в транзакции (`S04`). |
| Обходные костыли в `modules/*` вместо SPI в `.private-vendor/*` | Порождает дублирующие адаптеры, ломает единые инварианты прав/тенантности/RAG и препятствует развитию Open-Core Ready архитектуры. |
| Разработка `iFina` внутри монорепо CRM или дублирующая вертикаль `Accounting` | Размывает границы отдельного продукта `iFina`, создаёт ложную зависимость на живой сервис в CI и дублирует учётный контур. |
| Оставить `AccessControl` или `TariffGatePort` в `packages/kernel` | Противоречит стандарту нейминга `ADR-N08` (`Access`) и вносит продуктовую тарифную модель в нейтральное шасси (`S17`). |

### 4. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N01-I1 | Граф слоёв Кольца 0, Кольца 0.5, Кольца 1, модулей, вертикалей и клеток; `skip_violations` пуст (`0`-baseline) | Deptrac 3.0 |
| N01-I2 | В `FlexCrm\Sdk\*` нет I/O: запрещены `PDO`, `Redis`, `Illuminate\*`, `GuzzleHttp\*`, `Psr\Http\Client\*`, функции `f*open`, `file_*`, `curl_*`, `socket_*`, `stream_*`, `pg_*`, `exec`, `shell_exec`, `proc_open`, `mail` | PHPStan `flexcrm.sdkNoIo` |
| N01-I3 | `FlexChassis\*` и `axiomasoft/*` (Кольцо 0.5) не импортируют `FlexCrm\*` и `App\*` | Deptrac, PHPStan |
| N01-I4 | Сканер `S17` по `packages/{kernel,wire,outbox,runtime,testing}/{src,database}` находит `0` вхождений словаря (без учёта регистра); `TariffGatePort` отсутствует в `packages/kernel` | `tools/bin/gate`, `ChassisProductLiteralTest`, PHPStan `flexcrm.chassisNeutral` |
| N01-I5 | В модулях нет `*Port` и `*Interface` у интерфейсов; отсутствует пространство имён `AccessControl` | PHPStan `flexcrm.bannedSuffix` |
| N01-I6 | Нет каталогов `packages/core-sdk` и пространств `FlexChassis\CoreSdk`, `FlexCrm\Core\Sdk`, `FlexCrm\Kernel` | CI path ban, `composer validate` |
| N01-I7 | Посадочный шов `iFina` (`FederatedModuleContract`, `FederatedMcpNamespaceMount`, `app:accounting` `reserved_seam`, `AiFinaExportPort`) тестируется на mock-провайдере без живого бэкенда `iFina` | Интеграционный тест федерации с mock `first_party_sibling` |

```yaml
# deptrac.yaml (базовый граф кластера 01)
deptrac:
  paths: [packages, .private-vendor, modules, apps]
  layers:
    - { name: Kernel,   collectors: [{ type: classLike, value: '^FlexChassis\\Kernel\\' }] }
    - { name: Wire,     collectors: [{ type: classLike, value: '^FlexChassis\\Wire\\' }] }
    - { name: Outbox,   collectors: [{ type: classLike, value: '^FlexChassis\\Outbox\\' }] }
    - { name: Runtime,  collectors: [{ type: classLike, value: '^FlexChassis\\Runtime\\' }] }
    - { name: RuntimeContracts, collectors: [{ type: classLike, value: '^FlexChassis\\Runtime\\Contracts\\' }] }
    - { name: Testing,  collectors: [{ type: classLike, value: '^FlexChassis\\Testing\\' }] }
    - { name: VendorDomainPackages, collectors: [{ type: directory, value: '^\.private-vendor/' }] }
    - name: Sdk
      collectors:
        - type: bool
          must:     [{ type: classLike, value: '^FlexCrm\\Sdk\\' }]
          must_not: [{ type: classLike, value: '^FlexCrm\\Sdk\\Bridge\\' }]
    - { name: SdkBridge, collectors: [{ type: classLike, value: '^FlexCrm\\Sdk\\Bridge\\' }] }
    - { name: Modules,   collectors: [{ type: classLike, value: '^FlexCrm\\Modules\\' }] }
    - { name: Verticals, collectors: [{ type: classLike, value: '^FlexCrm\\Verticals\\' }] }
    - { name: Apps,      collectors: [{ type: classLike, value: '^App\\' }] }
    - { name: ForbiddenIo, collectors: [{ type: classLike, value: '^(PDO|Redis|Illuminate\\|GuzzleHttp\\|Psr\\Http\\Client\\)' }] }
  ruleset:
    Kernel: ~
    Wire: [Kernel]
    Outbox: [Kernel, Wire]
    Runtime: [Kernel, Wire, Outbox, VendorDomainPackages]
    Testing: [Kernel, Wire, Outbox, Runtime, VendorDomainPackages]
    VendorDomainPackages: ~         # 0 зависимостей на FlexCrm\*, App\* и FlexChassis\* (Open-Core Ready)
    Sdk: [Kernel, VendorDomainPackages]
    SdkBridge: [Sdk, Kernel, RuntimeContracts, VendorDomainPackages]
    Modules: [Sdk, Kernel, VendorDomainPackages]     # I/O разрешён только в Infrastructure (уточняется ADR-N08)
    Verticals: [Sdk, Kernel, VendorDomainPackages]   # Vertical -> Vertical и Module -> Vertical запрещены
    Apps: [Kernel, Wire, Outbox, Runtime, VendorDomainPackages, Sdk, SdkBridge, Modules, Verticals, ForbiddenIo]
  skip_violations: {}
```

---

## ADR-N02. Декларативный `ModuleManifest` и AOT `ManifestCompiler`

### 1. Контекст и фактические дефекты

| # | Дефект |
|---|---|
| 1 | Статические читатели `mcp-tools.json` с диска и ручные `*McpTool` для стандартных операций дублируют код сценариев. |
| 2 | Отсутствие единого машинного источника владения нарушает `S15` («resolve ownership from manifests»): файлы `architecture/manifests/*.json` при ручном редактировании дрейфуют от кода. |
| 3 | При `pm.max_requests = 1` (до прохождения `FpmPoisonReplacementTest`, CF-20) рефлексия атрибутов на каждом HTTP-запросе многократно удорожает старт процесса FPM. |
| 4 | DAG модулей, инвариант владения PG-схемами («1 схема = 1 владелец») и глобальная уникальность MCP-имён не верифицируются единым компилятором. |

### 2. Принятое решение

```mermaid
flowchart LR
  A["modules/**/&lt;Module&gt;Module.php<br/>ModuleDefinition::manifest()"] --> R["FlexCrm\\Sdk\\Bridge\\<br/>AttributeDefinitionSource<br/>(build-time рефлексия)"]
  B["Application/Actions/*Action<br/>Application/Queries/*Query<br/>#[Operation] #[Expose*]"] --> R
  R --> C["FlexChassis\\Runtime\\Manifest\\<br/>ManifestCompiler<br/>(+ DI ChassisBrandConfig)"]
  P["CompilerPolicy[] от хоста<br/>(regex MCP, Wire URL, схемы)"] --> C
  C --> X["bootstrap/cache/flex_manifest.php<br/>(OPcache, ~0.37 мс)"]
  C --> J["architecture/manifests/*.json<br/>(RFC 8785 JCS + hash)"]
  X --> RTM["OperationPipeline / роутеры REST·Wire·MCP"]
  J --> G["tools/bin/gate · ctx · N−1 diff"]
```

#### 2.1. Декларация модуля (`packages/sdk`, 0 I/O)

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Module;

enum Cell: string
{
    case Central = 'central';
    case Crm = 'crm';
    case Files = 'files';
    case Messenger = 'messenger';
    case Feed = 'feed';
    case Ai = 'ai';
}

enum ModuleKind: string
{
    case Core = 'core';
    case NativeVertical = 'native_vertical';
}

interface ModuleDefinition
{
    public static function manifest(): ModuleManifest;
}

final readonly class ModuleManifest
{
    /**
     * @param non-empty-string                 $namespace      FlexCrm\Modules\<Module>\ | FlexCrm\Verticals\<Vertical>\
     * @param non-empty-string                 $composerName   flexcrm/mod-<slug> | flexcrm/vertical-<slug>
     * @param non-empty-list<non-empty-string> $schemas        PG-схемы во владении (1 схема = 1 владелец)
     * @param list<ModuleSlug>                 $dependsOn      ацикличный DAG
     * @param list<non-empty-string>           $publishes      события <domain>.<entity>.<event>.v<N>
     * @param list<non-empty-string>           $consumes
     * @param list<class-string>               $contributors   PermissionCatalogContributor | ModuleSettingsContributor | ...
     * @param list<non-empty-string>           $entityTypes    EntityTypeKey values
     */
    public function __construct(
        public ModuleSlug $slug,
        public Cell $cell,
        public ModuleKind $kind,
        public string $namespace,
        public string $composerName,
        public array $schemas,
        public array $dependsOn = [],
        public array $publishes = [],
        public array $consumes = [],
        public array $contributors = [],
        public array $entityTypes = [],
        public string $contractVersion = 'v1',
    ) {}
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Modules\Tasks;

use FlexCrm\Sdk\Module\{Cell, ModuleDefinition, ModuleKind, ModuleManifest, ModuleSlug};

final class TasksModule implements ModuleDefinition
{
    #[\Override]
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            slug: ModuleSlug::of('tasks'),
            cell: Cell::Crm,
            kind: ModuleKind::Core,
            namespace: 'FlexCrm\\Modules\\Tasks\\',
            composerName: 'flexcrm/mod-tasks',
            schemas: ['tasks'],
            dependsOn: [ModuleSlug::of('calendar'), ModuleSlug::of('entities')],
            publishes: ['tasks.task.created.v1'],
        );
    }
}
```

#### 2.2. Нейтральный компилятор в `packages/runtime` (`S17`)

`ManifestCompiler` принимает `ChassisBrandConfig` через DI и формирует метаданные и контракты без хардкода продуктовых строк в шасси:

```php
<?php declare(strict_types=1);

namespace FlexChassis\Runtime\Manifest;

use FlexChassis\Kernel\Host\ChassisBrandConfig;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Operations\OperationDefinition;

/** Нейтральный дескриптор модуля: слоты-строки без продуктовой семантики. */
final readonly class ModuleDescriptor
{
    /** @param array<non-empty-string, scalar|list<scalar>> $meta */
    public function __construct(public string $key, public string $owner, public array $meta) {}
}

interface ModuleSource
{
    /** @return iterable<ModuleDescriptor> */
    public function modules(): iterable;
}

interface DefinitionSource
{
    /** @return iterable<OperationDefinition> */
    public function operations(ModuleDescriptor $module): iterable;
}

/** Политики хоста: regex имён MCP/Wire, владение схемами, DAG и т.д. */
interface CompilerPolicy
{
    #[\NoDiscard]
    public function check(CompiledManifest $manifest): ViolationList;
}

final class ManifestCompiler
{
    /** @param iterable<CompilerPolicy> $policies */
    public function __construct(
        private readonly ModuleSource $modules,
        private readonly DefinitionSource $definitions,
        private readonly iterable $policies,
        private readonly JcsCanonicalizer $jcs,
        private readonly ChassisBrandConfig $brand,
    ) {}

    /** @throws ManifestCompilationFailed со списком всех нарушений (fail-closed) */
    #[\NoDiscard]
    public function compile(): CompiledManifest { /* … */ }
}

final readonly class CompiledManifest
{
    /** @param array<string, mixed> $data */
    public function __construct(public array $data, public string $sha256) {}

    /** Атомарная запись: tmp → fsync → rename. */
    public function writePhpCache(string $path): void { /* var_export → OPcache immutable array */ }

    /** @return list<string> пути JSON, канонизированных по RFC 8785 */
    public function writeJsonManifests(string $dir): array { /* … */ }
}
```

#### 2.3. Правила компиляции

- Рефлексия атрибутов идёт **только на build-time** (`php artisan flex:manifest:compile` в каждой клетке). В рантайме читается `bootstrap/cache/flex_manifest.php` (~0.37 мс в OPcache).
- `architecture/manifests/*.json` генерируются автоматически и не правятся вручную. Это единственный машинный источник для `tools/bin/ctx` (`S15`) и N−1 сравнения (`S13`).
- `sha256` скомпилированного манифеста — источник заголовка `<WireHeaderPrefix>Contract-Hash` (`FlexCrm-Contract-Hash` при конфиге FlexCRM).

### 3. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Сканировать атрибуты рефлексией на каждом запросе | Повторная стоимость на каждый процесс FPM при `pm.max_requests = 1`; ошибки конфигурации всплывают только в проде. |
| Рукописные YAML/JSON-манифесты рядом с кодом | Два источника истины и дрейф — прямой аналог запрещённых статических `mcp-tools.json`. |
| Только Laravel package discovery и ServiceProvider | Отсутствуют контракты, DAG, владение схемами и экспозиции, нечего сравнивать с N−1. |
| Компилятор внутри `packages/sdk` | SDK обязан иметь `0` I/O, а компилятор пишет кеш и манифесты на диск. |
| Продуктовые правила внутри `packages/runtime` | Нарушает `S17`; продуктовые правила приходят через `ChassisBrandConfig` и `CompilerPolicy` из DI хоста. |

### 4. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N02-I1 | `flex:manifest:compile --check` даёт пустой diff с закоммиченными `architecture/manifests/*.json` | шаг `tools/bin/gate` |
| N02-I2 | JSON-манифесты байт-в-байт равны своей JCS-канонизации (RFC 8785, без дублей ключей, `S02`) | тест `ManifestCanonicalFormTest` |
| N02-I3 | DAG `dependsOn` ацикличен, нет зависимостей `Vertical → Vertical` и `Core → Vertical` | `CompilerPolicy`, Deptrac |
| N02-I4 | Каждая PG-схема принадлежит ровно одному модулю | `SchemaOwnershipPolicy` |
| N02-I5 | Биекция: `modules/<cell>/<Module>` ↔ `FlexCrm\Modules\<Module>\` ↔ `flexcrm/mod-<kebab>`, и `cell` совпадает с каталогом | `LayoutBijectionPolicy` |
| N02-I6 | Уникальны `Operation.id`, Wire URL, MCP-имена и `errorCode` | `UniquenessPolicy` |
| N02-I7 | В рантайм-коде (`Presentation`, роутеры, `OperationPipeline`) нет `ReflectionClass::getAttributes` | PHPStan `flexcrm.noRuntimeReflection` |
| N02-I8 | В репозитории отсутствуют статические читатели `mcp-tools.json` с диска | CI grep ban |
| N02-I9 | Манифест сравнивается с утверждённым N−1 снапшотом, удаление или сужение без `deprecatedBy` запрещено (`S13`) | `tools/bin/gate` contract diff |

---

## ADR-N03. Единый `OperationDefinition`: атрибуты на `*Action`/`*Query` и `OperationPipeline`

### 1. Контекст и фактические дефекты

| # | Дефект или конфликт |
|---|---|
| 1 | Конфликт CF-05 по классам сценариев: `*Operation::handle()`, `*CommandHandler` или `*Action`/`*Query::execute()`. |
| 2 | Дублирование бизнес-логики в Controller, Wire и MCP; ручные контроллеры и ручные `*McpTool`. |
| 3 | Wire: единый слепой `/operations/invoke`, заголовки `X-FlexCrm-*` и `X-Flex-Wire-*` вместо канонических пооперационных маршрутов и заголовков `FlexCrm-*` (CF-10). |
| 4 | MCP-имена с точками (`sales.move_deal_stage`) и криптичными префиксами (`soc_`, `comms_`, `tsk_`, `cns_`, `att_`) вместо формата `<domain>_<verb>_<noun>` без точек (CF-09). |
| 5 | Дедлайн `clamp(30, 150)` против штатного убывающего бюджета `WireDeadlineBudget` (CF-14). |

### 2. Принятое решение

#### 2.1. Атрибуты и маркеры SDK (`packages/sdk`, 0 I/O)

Каждый `#[Operation]` обязан нести либо `#[ExposeMcp]`, либо `#[McpInternalOnly(reason: ...)]` (проверяется AST-коллектором).

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Operation\Attribute;

use Attribute;
use FlexCrm\Sdk\Operation\{IdempotencyMode, TxMode};

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Operation
{
    /**
     * @param non-empty-string $id          '<domain>.<resource>.<verb>', например 'tasks.task.create'
     * @param non-empty-string $permission  ключ из PermissionCatalogContributor
     * @param positive-int     $deadlineMs  собственный SLO; фактический дедлайн = min(SLO, бюджет родителя)
     */
    public function __construct(
        public string $id,
        public string $permission,
        public TxMode $tx = TxMode::ReadWrite,
        public IdempotencyMode $idempotency = IdempotencyMode::Required,
        public int $deadlineMs = 2_000,
        public string $since = 'v1',
        public ?string $deprecatedBy = null,
    ) {}
}

enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
    case Delete = 'DELETE';
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeRest
{
    public function __construct(public HttpMethod $method, public string $path, public int $successStatus = 200) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeWire
{
    /** @param ?non-empty-string $path null → выводится из id: /internal/v1/<domain>/<resource>/<kebab-action> */
    public function __construct(public ?string $path = null, public int $minReceiverBudgetMs = 151) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeMcp
{
    /** @param non-empty-string $name ^(?!mcp__)[a-z][a-z0-9_]{2,63}$, вид <domain>_<verb>_<noun> */
    public function __construct(
        public string $name,
        public string $title,
        public bool $destructive = false,
        public bool $requiresConfirmation = false, // → ConfirmationGate (ADR-N31)
    ) {}
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class McpInternalOnly
{
    /** @param non-empty-string $reason обоснование исключения операции из MCP-каталога */
    public function __construct(public string $reason) {}
}
```

```php
<?php declare(strict_types=1);

namespace FlexCrm\Sdk\Operation;

enum TxMode: string { case ReadWrite = 'rw'; case ReadOnly = 'ro'; }
enum IdempotencyMode: string { case Required = 'required'; case Optional = 'optional'; case NotApplicable = 'n/a'; }

/**
 * Маркер мутации. Форма execute(<X>Input, OperationContext): <X>Output со #[\NoDiscard]
 * верифицируется PHPStan-правилом flexcrm.operationShape.
 * @template TInput of object
 * @template TOutput of object
 */
interface Action {}

/** @template TInput of object @template TOutput of object */
interface Query {}
```

#### 2.2. Канонический сценарий

```php
<?php declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Sdk\Operation\{Action, OperationContext};
use FlexCrm\Sdk\Operation\Attribute\{ExposeMcp, ExposeRest, ExposeWire, HttpMethod, Operation};

/** @implements Action<CreateTaskInput, CreateTaskOutput> */
#[Operation(id: 'tasks.task.create', permission: 'tasks.task.create')]
#[ExposeRest(HttpMethod::Post, '/api/v1/tasks', successStatus: 201)]
#[ExposeWire]                                   // → POST /internal/v1/tasks/task/create
#[ExposeMcp(name: 'tasks_create_task', title: 'Создать задачу')]
final readonly class CreateTaskAction implements Action
{
    public function __construct(private TaskRepository $tasks, private TaskOutbox $outbox) {}

    #[\NoDiscard]
    public function execute(CreateTaskInput $in, OperationContext $ctx): CreateTaskOutput
    {
        // выполняется внутри Tx1; удалённых эффектов нет, только намерения в outbox (S04, S05)
    }
}
```

#### 2.3. Нейтральный движок в `packages/runtime` (`S17`)

`OperationPipeline` получает `ChassisBrandConfig` через DI, не хранит продуктовых строк и исполняет каждый сценарий строго по трёхфазной модели `Tx0 → Tx1 → Tx0'`:

```php
<?php declare(strict_types=1);

namespace FlexChassis\Runtime\Operations;

use FlexChassis\Kernel\Context\ExecutionContext;
use FlexChassis\Kernel\Host\ChassisBrandConfig;
use Illuminate\Database\ConnectionInterface;

enum OperationKind: string { case Mutation = 'mutation'; case Read = 'read'; }

final readonly class Exposure
{
    /** @param array<non-empty-string, scalar> $options */
    public function __construct(public string $channel /* rest|wire|mcp */, public string $address, public array $options = []) {}
}

final readonly class OperationDefinition
{
    /**
     * @param class-string                    $handler
     * @param class-string                    $input
     * @param class-string                    $output
     * @param list<Exposure>                  $exposures
     * @param array<non-empty-string, scalar> $policy  host-defined: permission, confirmation и т.п.
     */
    public function __construct(
        public string $id,
        public OperationKind $kind,
        public string $handler,
        public string $input,
        public string $output,
        public bool $readOnlyTx,
        public string $idempotency,
        public int $deadlineMs,
        public array $exposures,
        public array $policy,
        public string $contractHash,
    ) {}
}

/** Tx0 (до транзакции): аутентификация, AzGuard, тариф/AppSeat, валидация, дедлайн, replay-фенс идемпотентности. */
interface PreTransactionStage { public function before(OperationCall $call): void; }

/** Tx1 (внутри транзакции): tenant binding, SET LOCAL GUC, epoch fence; без внешнего I/O. */
interface TransactionalStage { public function within(OperationCall $call, ConnectionInterface $tx): void; }

/** Tx0' (после COMMIT): пробуждение outbox, realtime wake, проекция ответа. */
interface PostCommitStage { public function after(OperationCall $call, object $output): void; }

interface HandlerInvoker
{
    #[\NoDiscard]
    public function invoke(OperationDefinition $def, object $input, ExecutionContext $ctx): object;
}

interface TransactionRunner
{
    /** Транзакционные неблокирующие локи (S01, S09); сессионные advisory-локи запрещены. */
    #[\NoDiscard]
    public function run(ExecutionContext $ctx, bool $readOnly, \Closure $work): mixed;
}

final class OperationPipeline
{
    /**
     * @param iterable<PreTransactionStage> $pre
     * @param iterable<TransactionalStage>  $inTx
     * @param iterable<PostCommitStage>     $post
     */
    public function __construct(
        private readonly iterable $pre,
        private readonly TransactionRunner $tx,
        private readonly iterable $inTx,
        private readonly iterable $post,
        private readonly HandlerInvoker $invoker,
        private readonly ChassisBrandConfig $brand,
    ) {}

    #[\NoDiscard]
    public function run(OperationDefinition $def, object $input, ExecutionContext $ctx): OperationResult { /* … */ }
}
```

```mermaid
sequenceDiagram
  autonumber
  participant E as Вход (REST / Wire / MCP)
  participant P as OperationPipeline
  participant Z as AzGuard + Entitlements
  participant DB as PG 19 (Tx1)
  participant H as *Action / *Query
  participant OB as Outbox worker
  E->>P: OperationDefinition + Input + ExecutionContext
  rect rgb(235,245,255)
  Note over P,Z: Tx0: вне транзакции (S04)
  P->>P: монотонный дедлайн, caller ≥ 201 мс, receiver ≥ 151 мс (S03)
  P->>Z: 7-контурная проверка доступа
  P->>P: идемпотентность и replay-фенс по FlexCrm-Operation-Id (S01)
  end
  rect rgb(255,245,230)
  Note over P,DB: Tx1: одна транзакция
  P->>DB: проверка public.tenant_binding, SET LOCAL flexcrm.* (S08)
  P->>DB: access.verify_epoch_fence_v1
  P->>H: execute(Input, OperationContext)
  H->>DB: запись и outbox intent по operation ID (S05)
  P->>DB: COMMIT
  end
  rect rgb(235,255,235)
  Note over P,OB: Tx0': после COMMIT
  P->>OB: wakeup (fencing token, S06)
  P-->>E: Output или DomainProblem через ProblemProjector
  end
```

#### 2.4. Каноны адресации

- **Wire:** `POST /internal/v1/<domain>/<resource>/<kebab-action>`. Заголовки строго `FlexCrm-*` без `X-` (`FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash` + W3C `traceparent`). Для `X-FlexCrm-*` допускается только переходное N−1 окно через изолированный адаптер.
- **MCP:** `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` символов, `0` точек), 100% автогенерация из `#[ExposeMcp]`.
- **Бюджет дедлайна (CF-14):** штатный убывающий бюджет родителя `caller >= 201ms`, `receiver >= 151ms` (`150ms` резерв и целевой SLO p99, без `clamp(30, 150)`).

### 3. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| `*Operation::handle()` | Имя путается с нейтральной `OperationDefinition` шасси; отсутствует `#[\NoDiscard]`-контракт (CF-05). |
| Command/Query bus + `*CommandHandler`/`*QueryHandler` | Два класса на сценарий, косвенность, сигнатура скрыта от PHPStan. |
| Отдельные Controller, WireHandler и McpTool | Дублирование логики в трёх местах, дрейф прав и валидации между каналами. |
| Единый слепой `/operations/invoke` | Невозможны пооперационный WAF, rate-limit, трассировка и контрактный diff по URL. |
| Атрибуты на методе `execute()` | В классе один сценарий; атрибут на классе проще индексировать на build-time. |

### 4. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N03-I1 | Класс в `Application/Actions` — `final`, имя `*Action`, `implements Action`, ровно один `#[Operation]`, наличие `#[ExposeMcp]` или `#[McpInternalOnly]`, ровно один публичный метод `execute(<X>Input, OperationContext): <X>Output` с `#[\NoDiscard]`; аналогично для `Application/Queries` + `*Query` (`Get|List|Search`) | PHPStan `flexcrm.operationShape`, AST-коллектор |
| N03-I2 | Запрещены классы `*Operation`, `*CommandHandler`, `*QueryHandler`, `*McpTool` в `modules/**` | PHPStan `flexcrm.bannedSuffix` |
| N03-I3 | `Operation.id` соответствует `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`, Wire URL — `^/internal/v1/[a-z0-9-]+/[a-z0-9-]+/[a-z0-9-]+$`, MCP — `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `CompilerPolicy` |
| N03-I4 | `*Action`/`*Query` не зависят от HTTP-клиентов, S3, Mailer, Queue dispatch и Redis publish: внешний I/O только через outbox (`S04`, `S05`) | PHPStan `flexcrm.noIoInTransaction`, Deptrac |
| N03-I5 | В `packages/**/src` и `apps/**` нет заголовков `X-FlexCrm-*`/`X-Flex-Wire-*`, кроме N−1 адаптера `LegacyHeaderAdapter` | CI grep с allowlist одного файла |
| N03-I6 | Каждая операция с `ExposeWire` проходит контрактный тест: подпись запроса и ответа, дайджест, бюджет `>= 151ms`, повтор с тем же `Operation-Id` даёт `FlexCrm-Replayed: true` | `FlexChassis\Testing\WireContractTestCase` |
| N03-I7 | MCP `tools/list` строится из манифеста без статических JSON с диска | `McpCatalogFromManifestTest` |
| N03-I8 | Возврат `execute()` не отброшен: PHPStan и `E_WARNING` от `#[\NoDiscard]` переводятся в исключение в тестах (`S03`) | PHPStan, bootstrap PHPUnit |

---

## ADR-N04. Единый `DomainProblem` (RFC 9457 v2) + N−1 адаптер

### 1. Контекст и фактические дефекты

| # | Дефект |
|---|---|
| 1 | 54 класса исключений в модулях: каждый со своей формой и маппингом в HTTP. |
| 2 | Локальные `FeedProblem`, `MessengerProblem`, `CrmProblem`, `RenderVaultProblem` с перевёрнутыми аргументами конструктора. |
| 3 | Неподписанные 4xx в Wire (`badRequest()`): клиент не отличает аутентичный отказ удалённой клетки от подмены прокси/MITM и запускает бесконечные ретраи. |
| 4 | Разнородные форматы ошибок в MCP вместо единого `CallToolResult { isError: true }`. |

### 2. Принятое решение

#### 2.1. Ядро модели ошибок (`packages/kernel`, нейтрально)

```php
<?php declare(strict_types=1);

namespace FlexChassis\Kernel\Problem;

enum ProblemCategory: string
{
    case Validation         = 'validation';
    case Unauthenticated    = 'unauthenticated';
    case Forbidden          = 'forbidden';
    case NotFound           = 'not_found';          // hidden ≡ not_found (анти-оракул, ADR-N12)
    case Conflict           = 'conflict';
    case PreconditionFailed = 'precondition_failed';
    case QuotaExceeded      = 'quota_exceeded';
    case RateLimited        = 'rate_limited';
    case DeadlineExceeded   = 'deadline_exceeded';
    case Unavailable        = 'unavailable';
    case Internal           = 'internal';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Validation => 422,
            self::Unauthenticated => 401,
            self::Forbidden => 403,
            self::NotFound => 404,
            self::Conflict => 409,
            self::PreconditionFailed => 412,
            self::QuotaExceeded => 402,
            self::RateLimited => 429,
            self::DeadlineExceeded => 504,
            self::Unavailable => 503,
            self::Internal => 500,
        };
    }

    public function defaultRetryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::DeadlineExceeded, self::Unavailable => true,
            default => false,
        };
    }
}

/** errorCode v2: '<domain>.<snake_reason>' */
final readonly class ErrorCode
{
    private const string PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,63}$/';

    private function __construct(public string $domain, public string $reason) {}

    public static function of(string $code): self
    {
        if (preg_match(self::PATTERN, $code) !== 1) {
            throw new \InvalidArgumentException('error_code.invalid');
        }
        [$d, $r] = explode('.', $code, 2);
        return new self($d, $r);
    }

    public function toString(): string { return $this->domain . '.' . $this->reason; }
}

final readonly class Violation
{
    public function __construct(public string $pointer /* RFC 6901 */, public ErrorCode $code, public string $message) {}
}

/** Безопасный контекст: только скаляры, ключи по allowlist, без ПДн; рекурсивная проекция (S11). */
final readonly class ProblemContext
{
    /** @param array<non-empty-string, scalar|null> $values */
    public function __construct(public array $values = []) {}
}

final class DomainProblem extends \RuntimeException
{
    /** @param list<Violation> $violations */
    private function __construct(
        public readonly ProblemCategory $category,
        public readonly ErrorCode $errorCode,
        string $detail,
        public readonly ProblemContext $context,
        public readonly bool $retryable,
        public readonly array $violations,
        ?\Throwable $previous,
    ) {
        parent::__construct($detail, 0, $previous);
    }

    /** Порядок аргументов закреплён различными типами: перепутать их невозможно. */
    public static function create(
        ProblemCategory $category,
        ErrorCode $code,
        string $detail,
        ProblemContext $context = new ProblemContext(),
        ?bool $retryable = null,
        array $violations = [],
        ?\Throwable $previous = null,
    ): self {
        return new self($category, $code, $detail, $context, $retryable ?? $category->defaultRetryable(), $violations, $previous);
    }

    public static function validation(ErrorCode $code, string $detail, Violation ...$violations): self
    {
        return self::create(ProblemCategory::Validation, $code, $detail, violations: array_values($violations));
    }

    public static function notFound(ErrorCode $code, string $detail): self
    {
        return self::create(ProblemCategory::NotFound, $code, $detail);
    }

    public static function conflict(ErrorCode $code, string $detail, ProblemContext $ctx = new ProblemContext()): self
    {
        return self::create(ProblemCategory::Conflict, $code, $detail, $ctx);
    }
}
```

#### 2.2. Проектор и URN (префикс из `ChassisBrandConfig`, `S17`)

```php
<?php declare(strict_types=1);

namespace FlexChassis\Runtime\Problem;

use FlexChassis\Kernel\Problem\{DomainProblem, ErrorCode};
use FlexChassis\Wire\Signing\ResponseSigner;

enum ProblemProfile: string { case V2 = 'v2'; case V1 = 'v1'; }

/** Конфигурируется из ChassisBrandConfig::$problemTypeNs ('urn:flexcrm:error' -> '<ns>:<domain>:<reason>'). */
interface ProblemTypeResolver
{
    public function typeUri(ErrorCode $code): string;
}

interface ProblemProjector
{
    /** application/problem+json (RFC 9457); для Internal detail редактируется. */
    #[\NoDiscard]
    public function toHttp(DomainProblem $p, ProblemProfile $profile, string $instance): ProblemDocument;

    /** Каждый 4xx/5xx Wire-ответ подписан HMAC: FlexCrm-Signature + FlexCrm-Content-Digest. */
    #[\NoDiscard]
    public function toWire(DomainProblem $p, ProblemProfile $profile, ResponseSigner $signer, string $operationId): SignedWireResponse;

    /** MCP CallToolResult { isError: true, structuredContent: <v2 document> }. */
    #[\NoDiscard]
    public function toMcp(DomainProblem $p): McpToolError;
}
```

```json
{
  "type": "urn:flexcrm:error:tasks:task_not_found",
  "title": "Not Found",
  "status": 404,
  "detail": "Task is not available",
  "instance": "urn:flexcrm:op:01JF0Z7Q8M3V4K2N6P9R",
  "errorCode": "tasks.task_not_found",
  "category": "not_found",
  "retryable": false,
  "context": {},
  "violations": []
}
```

#### 2.3. N−1 адаптер

- Профиль `v1` выбирается по `FlexCrm-Contract-Hash` клиента, совпадающему с утверждённым N−1 снапшотом (`S13`), либо по `Accept: application/problem+json; v=1`.
- Таблица отображения `errorCode v2 → legacy code v1` генерируется в `architecture/manifests/error-codes.json` с полем `legacyCode` на основе N−1 снапшота и удаляется по закрытии N−1 окна.

### 3. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Оставить 54 класса исключений и центральный маппер | Маппер раздувается вместе с модулями; сохраняются перевёрнутые конструкторы и разнородные ответы. |
| Иерархия «класс на категорию» (`NotFoundProblem`, `ConflictProblem`…) | Взрыв числа классов и `instanceof`-ветвления; категория закрыта enum `ProblemCategory`. |
| `Result<T, E>` вместо исключений | Неидиоматично для Laravel, PHPUnit и автоматического отката `Tx1`. |
| Неподписанные 4xx в Wire | Невозможно отличить подмену/прокси 400 от подлинного отказа сервера (Баг #1). |
| Литерал `urn:flexcrm:` внутри `packages/kernel` | Нарушает `S17`; префикс задаётся через `ChassisBrandConfig` → `ProblemTypeResolver`. |

### 4. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N04-I1 | В `modules/**` и `modules/verticals/**` нет `extends \Exception|\RuntimeException|\DomainException|\LogicException` и классов `*Problem`/`*Exception` | PHPStan `flexcrm.problemOnly` |
| N04-I2 | Все `ErrorCode::of('…')` с литералом проходят regex и уникальны глобально; реестр компилируется в манифест | PHPStan, `UniquenessPolicy` |
| N04-I3 | Каждый 4xx/5xx Wire-ответ с валидными корреляционными заголовками несёт `FlexCrm-Signature` и `FlexCrm-Content-Digest`; неподписанный `badRequest()` ограничен не-Wire запросами | `SignedFourXxAndMitmRejectionTest`, `WireContractTestCase` |
| N04-I4 | HTTP-ответы валидны по JSON Schema RFC 9457 v2 и по N−1 v1 | `ProblemDocumentSchemaTest` |
| N04-I5 | MCP-ошибки возвращаются как `isError: true` без JSON-RPC error для доменных отказов | `McpProblemProjectionTest` |
| N04-I6 | `context` содержит только скаляры по allowlist; для `Internal` `detail` редактируется | `ProblemContextRedactionTest` |
| N04-I7 | `Forbidden` и `NotFound` неразличимы для скрытых сущностей: одинаковые тело, статус и время в пределах допуска | `AntiOracleProblemTest` |

---

## ADR-N05. Composer `path`-репозитории, Open-Core политика `.private-vendor/*` и ликвидация `packages/kernel/vendor/`

### 1. Контекст и фактические дефекты

| # | Дефект |
|---|---|
| 1 | Ручной автолоадер [packages/runtime/src/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/bootstrap.php) и `spl_autoload_register` в тестовых бутстрапах подключают пакеты и не-PSR-4 скрипт [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php) в обход Composer. |
| 2 | Нетрекаемый каталог `packages/kernel/vendor/` порождает теневые версии зависимостей и невоспроизводимые сборки (`Makefile`, `compose.scenarios.yaml`, `tools/bin/suite`, `packages/{wire,outbox}/tests/bootstrap.php`). |
| 3 | Расхождение версий PHP и списков зависимостей между 5 `packages/*/composer.json`: неиспользуемый `psr/clock` в `packages/outbox`, отсутствие `axiomasoft/tenant` и `axiomasoft/tenant-laravel` в `packages/runtime`, риск попадания исходников соседних клеток в Docker-образ клетки. |
| 4 | Размытый статус пакетов `.private-vendor/*`: смешение прав на upstream-доработку с запретами на `FlexCrm\*` и `loadMigrationsFrom()`. |

### 2. Принятое решение

#### 2.1. Корневой `composer.json` (`flexcrm/workspace`) и 5 пакетов шасси

- Единая версия PHP во всех `composer.json` — **`"php": "^8.6"`**.
- Точные зависимости пакетов Кольца 0:
  - [packages/kernel/composer.json](file:///home/vostrikov/projects/flexcrm/packages/kernel/composer.json): `"php": "^8.6"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-mbstring": "*"`, `"ext-pdo": "*"`, `"brick/math": "^1.0"`, `"illuminate/database": "^13.0"`.
  - [packages/wire/composer.json](file:///home/vostrikov/projects/flexcrm/packages/wire/composer.json): `"php": "^8.6"`, `"ext-curl": "*"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-mbstring": "*"`, `"ext-pdo": "*"`, `"axiomasoft/flex-kernel": "^1.0"`, `"illuminate/database": "^13.0"`, `require-dev`: `"phpunit/phpunit": "^12.0 || ^13.0"`.
  - [packages/outbox/composer.json](file:///home/vostrikov/projects/flexcrm/packages/outbox/composer.json): `"php": "^8.6"`, удалить неиспользуемый `"psr/clock": "^1.0"`, оставить `"axiomasoft/flex-kernel": "^1.0"`, `"axiomasoft/flex-wire": "^1.0"`, `"illuminate/database": "^13.0"`, `"ext-hash": "*"`, `"ext-json": "*"`, `"ext-pdo": "*"`, `"ext-redis": "*"`.
  - [packages/runtime/composer.json](file:///home/vostrikov/projects/flexcrm/packages/runtime/composer.json): `"php": "^8.6"`, добавить недостающие `"axiomasoft/tenant": "^1.0"` и `"axiomasoft/tenant-laravel": "^1.0"` к `axiomasoft/flex-{kernel,wire,outbox}` и `"laravel/framework": "^13.44"`.
  - [packages/testing/composer.json](file:///home/vostrikov/projects/flexcrm/packages/testing/composer.json): `"php": "^8.6"`, `axiomasoft/flex-{kernel,runtime}: "^1.0"`, `"laravel/framework": "^13.44"`, `"phpunit/phpunit": "^12.0 || ^13.0"`.
- Корневой [composer.json](file:///home/vostrikov/projects/flexcrm/composer.json) (`flexcrm/workspace`) обслуживает тулинг монорепо и unit-тесты шасси без `laravel/framework` в корне:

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
  ],
  "config": { "sort-packages": true, "optimize-autoloader": true, "allow-plugins": {} }
}
```

#### 2.2. Подключение в клетках `apps/{central,crm,files,messenger,feed,ai}/composer.json` и модулях

- Каждый модуль `modules/<cell>/<Module>` и вертикаль `modules/verticals/<Vertical>` оформляются библиотечным пакетом (`flexcrm/mod-<slug>` и `flexcrm/vertical-<slug>`):

```json
{
  "name": "flexcrm/mod-tasks",
  "type": "library",
  "autoload": { "psr-4": { "FlexCrm\\Modules\\Tasks\\": "src/" } },
  "autoload-dev": { "psr-4": { "FlexCrm\\Modules\\Tasks\\Tests\\": "tests/" } },
  "require": {
    "php": "^8.6",
    "axiomasoft/flex-sdk": "1.0.0",
    "axiomasoft/flex-kernel": "1.0.0",
    "flexcrm/mod-calendar": "1.0.0"
  }
}
```

- Каждая из 6 клеток `apps/<cell>/composer.json` подключает через нативные Composer `path`-репозитории `../../packages/*` (включая `axiomasoft/flex-sdk`), свои модули `../../modules/<cell>/*` (плюс `../../modules/verticals/*` для `crm`) и собственные пакеты Кольца 0.5 из `../../.private-vendor/*` и `../../.private-vendor/*/packages/*`:

```json
{
  "require": {
    "php": "^8.6",
    "axiomasoft/flex-kernel": "1.0.0",
    "axiomasoft/flex-outbox": "1.0.0",
    "axiomasoft/flex-runtime": "1.0.0",
    "axiomasoft/flex-wire": "1.0.0",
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
          "axiomasoft/flex-outbox": "1.0.0",
          "axiomasoft/flex-runtime": "1.0.0",
          "axiomasoft/flex-sdk": "1.0.0",
          "axiomasoft/flex-testing": "1.0.0",
          "axiomasoft/flex-wire": "1.0.0"
        }
      }
    },
    { "type": "path", "url": "../../modules/<cell>/*", "options": { "symlink": true } },
    { "type": "path", "url": "../../.private-vendor/*", "options": { "symlink": true } },
    { "type": "path", "url": "../../.private-vendor/*/packages/*", "options": { "symlink": true } }
  ]
}
```

- В production Docker-сборке клетки (`S10`) выполняется `COMPOSER_MIRROR_PATH_REPOS=1 composer install --no-dev --classmap-authoritative`: path-пакеты копируются в `vendor/`, симлинки не используются, исходники соседних клеток в образ не попадают.

#### 2.3. Политика доработки Кольца 0.5 (`.private-vendor/*`, `axiomasoft/*`)

1. Локальные `path`-репозитории `.private-vendor/*` позволяют атомарно развивать ядро пакетов `axiomasoft/*` вместе с продуктом, не создавая обходных адаптеров в `modules/*`.
2. Любое изменение в `.private-vendor/*` проходит проверку на философию **Open-Core Ready**: компактный и переиспользуемый дизайн ядра, параметризованные SPI-точки вместо продуктовых ветвлений, полное отсутствие `FlexCrm\*` и `App\*` и отсутствие автомиграций (`S21`).

#### 2.4. Ликвидация ручного автолоадера и `packages/kernel/vendor/`

- Удалить [packages/runtime/src/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/bootstrap.php) и все 25 его подключений `require_once` в `apps/*/bootstrap/app.php`, тестах и `tools/bin/*`.
- Заменить все 4 ссылки на `packages/kernel/vendor/`:
  - [Makefile](file:///home/vostrikov/projects/flexcrm/Makefile#L6-L7): `PHP_BIN ?= $(shell command -v php8.6 || command -v php)` и `PHPUNIT ?= vendor/bin/phpunit`.
  - [compose.scenarios.yaml](file:///home/vostrikov/projects/flexcrm/compose.scenarios.yaml#L33): `packages/kernel/vendor/bin/phpunit` → `vendor/bin/phpunit`.
  - [tools/bin/suite](file:///home/vostrikov/projects/flexcrm/tools/bin/suite#L89): `[ROOT."/apps/$cell/vendor/bin/phpunit", ROOT.'/vendor/bin/phpunit']`.
  - [packages/wire/tests/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/wire/tests/bootstrap.php) и [packages/outbox/tests/bootstrap.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/tests/bootstrap.php): однострочный `require_once dirname(__DIR__, 3).'/vendor/autoload.php';` (удалить `packages/kernel/vendor/autoload.php`, ручной `spl_autoload_register` и `require_once integration_schema_installer.php`).
- Удалить каталог `packages/kernel/vendor/` и зафиксировать `packages/*/vendor/` в `.gitignore`.

### 3. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Оставить `spl_autoload_register` и `packages/runtime/src/bootstrap.php` | Зависимости скрыты от Composer и Deptrac, отсутствует `classmap-authoritative`. |
| Один общий PSR-4 map в корневом `composer.json` | Стираются границы модулей и клеток; невозможно собрать минимальный образ отдельной клетки. |
| `wikimedia/composer-merge-plugin` | Лишний Composer-плагин при `allow-plugins: {}`; нативные `path`-репозитории решают задачу напрямую. |
| Оставить `packages/kernel/vendor/` или дубли зависимостей | Невоспроизводимые сборки, расхождение версий PHPUnit/библиотек, нарушение `S10`/`S14`. |
| Заморозить `.private-vendor/*` на чтение и писать обходы в `modules/*` | Увеличивает связность в продуктовых модулях вместо чистого развития SPI-точек Open-Core пакетов. |

### 4. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N05-I1 | `spl_autoload_register` отсутствует в `packages/`, `modules/`, `apps/` (без `vendor/`) | CI grep, PHPStan `flexcrm.noAutoloadRegister` |
| N05-I2 | `git ls-files 'packages/*/vendor/**'` и `test ! -d packages/kernel/vendor` | шаг `tools/bin/gate` |
| N05-I3 | `composer validate --strict` проходит для каждого `composer.json` в `packages/*`, `modules/*/*`, `apps/*` | CI matrix |
| N05-I4 | `composer dump-autoload --classmap-authoritative --strict-psr` проходит без предупреждений | CI |
| N05-I5 | Каждый внешний FQCN покрыт `require` своего пакета, неиспользуемых `require` нет | `composer-dependency-analyser` |
| N05-I6 | Граф Composer `require` ⊆ разрешённому графу Deptrac (`ADR-N01`) | скрипт сверки в `tools/bin/gate` |
| N05-I7 | В образе клетки `vendor/composer/installed.json` содержит только модули своей клетки из манифеста | контейнерный тест образа |
| N05-I8 | Пакеты `.private-vendor/*` не содержат `FlexCrm\*`, `App\*` и вызовов `loadMigrationsFrom()` (`S21`) | Deptrac (`VendorDomainPackages`), CI grep |

---

## ADR-N06. Закалка 19 багов шасси, ликвидация 7 утечек `S17` и консолидация дублей

### 1. Контекст и фактические дефекты

Аудит Кольца 0 (`packages/{kernel,wire,outbox,runtime,testing}`) выявил:
- **19 багов надёжности (P0/P1/P2):** `#1`–`#4` в `packages/wire`, `#5`–`#13` в `packages/{kernel,runtime}` и `OrgScopeFacility`, `#14`–`#19` в `packages/outbox`, плюс сквозные дефекты `S09`/`S17`/`S18` в `packages/testing` и `in-tx-allowlist`;
- **7 продуктовых утечек `S17`** (`company_id`, `company_mode`, `comms`, `vaulter`, `packman`, роли и статусы конкретных модулей внутри нейтрального шасси);
- **6 дублей базовых примитивов** (двойная токенизация SQL, дубль JCS, 4 реализации `UuidV7`, 2 транзакционных раннера, дубль ключей Dirty-Set и 4 копии `ChassisProductLiteralTest`), а также монолитный не-PSR-4 скрипт `integration_schema_installer.php` (2 086 LOC).

---

### 2. Ликвидация всех 7 утечек `S17` и нейтрализация через `ChassisBrandConfig`

#### 2.1. `ChassisBrandConfig` — единый контракт инжекции продуктовых литералов

```php
<?php declare(strict_types=1);

namespace FlexChassis\Kernel\Host;

use InvalidArgumentException;

/**
 * Единственная точка инжекции продуктовых префиксов и имён хоста в Кольцо 0 (S17).
 * Внутри packages/{kernel,wire,outbox,runtime,testing}/src/ сохраняется 0 продуктовых литералов.
 */
final readonly class ChassisBrandConfig
{
    /**
     * @param non-empty-string       $gucPrefix         хост передаёт 'flexcrm.'        → SET LOCAL flexcrm.<key>
     * @param non-empty-string       $wireHeaderPrefix  хост передаёт 'FlexCrm-'        → заголовки FlexCrm-*
     * @param non-empty-string       $problemTypeNs     хост передаёт 'urn:flexcrm:error'
     * @param non-empty-string       $instanceUrnNs     хост передаёт 'urn:flexcrm:op'
     * @param non-empty-string       $tenantKeyName     хост передаёт 'account_id'
     * @param non-empty-string       $scopeIdClaim      хост передаёт 'company_id'
     * @param non-empty-string       $scopeModeClaim    хост передаёт 'company_mode'
     * @param list<non-empty-string> $scopeGucs         закрытый реестр разрешённых GUC без префикса
     */
    public function __construct(
        public string $gucPrefix,
        public string $wireHeaderPrefix,
        public string $problemTypeNs,
        public string $instanceUrnNs,
        public string $tenantKeyName,
        public string $scopeIdClaim,
        public string $scopeModeClaim,
        public array $scopeGucs,
    ) {
        if (
            preg_match('/\A[a-z][a-z0-9_]{0,31}\.\z/', $gucPrefix) !== 1
            || preg_match('/\A[A-Za-z][A-Za-z0-9-]{0,63}\z/', $wireHeaderPrefix) !== 1
            || $problemTypeNs === ''
            || $instanceUrnNs === ''
            || $tenantKeyName === ''
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeIdClaim) !== 1
            || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $scopeModeClaim) !== 1
            || $scopeIdClaim === $scopeModeClaim
            || $scopeGucs === []
        ) {
            throw new InvalidArgumentException('Invalid ChassisBrandConfig.');
        }
    }

    public function problemTypePrefix(): string
    {
        return rtrim($this->problemTypeNs, ':') . ':';
    }
}
```

- Значения задаются в `packages/sdk` / `apps/<cell>/config/flex.php` и передаются через DI в `ManifestCompiler`, `OperationPipeline`, `ProblemProjector`, `ContextRequestBoundaryMiddleware` (`$brand->problemTypePrefix()`), `WireHeaderConfig` (`$brand->wireHeaderPrefix`, `$brand->scopeIdClaim`, `$brand->scopeModeClaim`) и `TenantSqlTransaction` (`$brand->gucPrefix`).
- Предикаты скоупа и `RlsPolicyBuilder` принимают имена GUC и колонок как параметры.

#### 2.2. Карта устранения всех 7 утечек `S17` по файлам

| # | Утечка и точный файл:строки | Затронутые литералы | Целевой нейтральный контракт / конфиг |
|---|---|---|---|
| **S17-1** | [WireContext.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireContext.php#L17-L89), [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L204), [WireCommandStore.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireCommandStore.php#L163) | `companyId`, `companyMode`, `'company_id'`, `'company_mode'` | Переименовать свойства `WireContext` в `public ?string $scopeId` и `public ScopeMode $scopeMode`. Параметризовать имена JSON-клеймов в `WireHeaderConfig` через `ChassisBrandConfig`: `public string $scopeIdClaim = 'scope_id'`, `public string $scopeModeClaim = 'scope_mode'`. |
| **S17-2** | [WireHeaderConfig.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireHeaderConfig.php#L15-L16) | `['central', 'crm', 'files', 'comms', 'ai']`, `'central'` | Удалить дефолтные значения у `$cells` и `$controlPlaneCell` — сделать оба параметра обязательными (`non-empty-list<string>`). Хост передаёт `['central', 'crm', 'files', 'messenger', 'feed', 'ai']` и `'central'` из конфига клетки. |
| **S17-3** | [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L315), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L179-L1028) | `company_id`, `p_company_id`, `'company', 'department', 'vertical'` | Ввести `OutboxSchemaConfig(schema: 'integration', scopeColumn: 'scope_id', allowedOriginScopeTypes: ['control_plane', 'account', 'scope', 'entity'])`. В `FencedConsumer` принимать `private string $scopeColumn = 'scope_id'`; в SQL-DDL и PL/pgSQL подставлять квотированный `$config->scopeColumn` и `$config->allowedOriginScopeTypes`. |
| **S17-4** | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L35-L46) | 10 ролей `cp_runtime`, `crm_core_runtime`, `office_files_*`, `comms_social_*`, `ai_gateway_*` | Удалить `DEFAULT_ROLE_TO_CELL_MAP` полностью. Ввести обязательный `OutboxRoleMap` в `FlexChassis\Outbox\Schema\OutboxRoleMap`; FlexCRM передаёт актуальную карту 33 ролей (включая раздельные `messenger_*` и `feed_*`) из миграций хоста. |
| **S17-5** | [TenantRefBridge.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantRefBridge.php#L11-L35) | `$vaulterHostUuid`, `toVaulterHostUuid()`, комментарий `file custody` | Переименовать в `private string $hostUuid` и `public function toHostUuid(): string`; делегировать валидацию в `FlexChassis\Kernel\Identifiers\UuidV7::isValid()`. |
| **S17-6** | [RemoteCustodyEffectStore.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L189-L190), [CustodyEffectRepository.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/CustodyEffectRepository.php#L203), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L380) & `:1890` | `'mark_recorded'`, `'archive_pending'`, `'archive_completed'`, `'archive_failed'` | Ввести `CustodyStateMap` (нейтральные дефолты: `pending`, `submitting`, `uncertain`, `completed`, `failed`). Передавать `CustodyStateMap` в `RemoteCustodyEffectStore`, `CustodyEffectRepository`, `SchemaDdlBuilder` и `RoutineDdlBuilder`. |
| **S17-7** | [RuntimeServiceProvider.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/RuntimeServiceProvider.php#L21-L23), [EpochFenceReaderInterface.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/EpochFenceReaderInterface.php#L13-L14) | `'packman.schema.auto_load_migrations'`, `access.verify_epoch_fence_v1`, `access.acc_epoch_fence` | **7a:** В `RuntimeServiceProvider` заменить хардкод на конфиг-управляемый `runtime.pinned_config_false` (плюс `cache.serializable_classes => false`); FlexCRM передаёт `['packman.schema.auto_load_migrations']` в конфиге клетки.<br>**7b:** В `EpochFenceReaderInterface` очистить PHPDoc до нейтрального описания (`SECURITY DEFINER epoch fence verification routine`). |

#### 2.3. Усиление `ChassisProductLiteralTest` и исправление `in-tx-allowlist`

- **Единый [ChassisProductLiteralTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/ChassisProductLiteralTest.php):** схлопывает 4 копии в один тест, сканирующий **оба** каталога `packages/*/{src,database}/**/*.{php,sql}` без исключений (`allow: []`):

```php
private const string FORBIDDEN_PATTERN =
    '/(?:flexcrm|edufy|vaulter|packman|tariffler|billium|commerz|azguard|chatom|sockit|knowkit|proxyma|aifina|402-fz)'
    .'|\b(?:school_id|company_id|company_mode|comms|cns|construction|smeta|ks2'
    .'|cp_runtime|cp_worker|crm_core_runtime|crm_core_worker|office_files_runtime|office_files_worker'
    .'|comms_social_runtime|comms_social_worker|ai_gateway_runtime|ai_gateway_worker'
    .'|mark_recorded|archive_pending|archive_completed|archive_failed'
    .'|verify_epoch_fence_v1|acc_epoch_fence|TariffGatePort)\b'
    .'|Illuminate\\\\Database\\\\Eloquent|PDO::PGSQL_|curl_(?:init|exec)|CURL_LOCK_DATA_COOKIE|pg_(?:try_)?advisory_lock\(/i';
```

- **Исправление [in-tx-allowlist.schema.json](file:///home/vostrikov/projects/flexcrm/architecture/schemas/in-tx-allowlist.schema.json#L6) и [LocalPortTransactionGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/LocalPortTransactionGuard.php#L155-L201):** схема ранее запрещала поля `signature`, `method`, `methods` (`additionalProperties: false`), из-за чего [in-tx-allowlist.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/in-tx-allowlist.json) не мог авторизовать ни один метод, а `LocalPortTransactionGuard::canonicalJson()` сортировал по UTF-8 вместо UTF-16BE. В схему добавляются `signature` (`^[0-9a-f]{64}$`) и `oneOf: [required: ["method"], required: ["methods"]]`, а `canonicalJson()` заменяется на `JcsCanonicalizer::canonicalizeValue($copy, zeroFloat: true)`.

---

### 3. Карта консолидации дублей и разбиение `integration_schema_installer.php`

#### 3.1. Консолидация дублей шасси

| Дублировавшиеся сущности | Единый канонический владелец | Удаляемые / заменяемые дубли |
|---|---|---|
| **SQL-лексер и разбор запросов** | `FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer` (`packages/kernel/src/Database/Sql/`) | Удалить [SqlTokens.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlTokens.php) и [SqlMutationColumns.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/SqlMutationColumns.php). |
| **RFC 8785 JCS + `StreamingJsonLexer` + `JcsDigest`** | `FlexChassis\Kernel\Json\{JcsCanonicalizer,StreamingJsonLexer,JcsDigest,JsonObject,DuplicateJsonKeyException}` (`packages/kernel/src/Json/`) | Удалить `LocalPortTransactionGuard::canonicalJson()` ([LocalPortTransactionGuard.php:183-201](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/LocalPortTransactionGuard.php#L183-L201)); перевести импорты `packages/wire/src/Jcs/` на `FlexChassis\Kernel\Json\*`. |
| **UUIDv7 (генератор + валидатор + regex)** | `FlexChassis\Kernel\Identifiers\UuidV7` (`packages/kernel/src/Identifiers/UuidV7.php`) | Удалить дубли из [WireContext.php:12](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireContext.php#L12), [TenantRefBridge.php:22-25](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantRefBridge.php#L22-L25) и [UuidV7.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/UuidV7.php). |
| **Транзакционный раннер** | `FlexChassis\Kernel\Database\TenantSqlTransaction` (`run()` + `customInitializer`) | Удалить [TenantTransactionRunner.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantTransactionRunner.php) после перевода [FlexCrmTenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/FlexCrmTenantSqlTransaction.php#L64-L71) на `TenantSqlTransaction::run(..., customInitializer: ...)`. |
| **Ключи шардов Redis Dirty-Set** | `FlexChassis\Outbox\DirtySet\DirtySetKeySchema` | Убрать копипасту `shardFor()`/`dirtyKey()`/`inflightKey()`/`quarantineKey()` из [RedisDirtySetCoordinator.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L124-L149) и [TenantQuarantinePolicy.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/TenantQuarantinePolicy.php#L59-L84). |
| **Проверка продуктовой нейтральности** | Единый `ChassisProductLiteralTest` в `packages/kernel/tests/` | Удалить 3 ослабленные копии в `packages/{runtime,wire,testing}/tests/`. |
| **Двойная конфигурация `MigrationDownGuard`** | Единый `MigrationDownGuardConfig` | Объединить `assertConfiguredTarget()` и дефолтную ветку в [MigrationDownGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php) с проверкой через `hash_equals()`. |

#### 3.2. Модульное разбиение `integration_schema_installer.php` (2 086 LOC → 6 PSR-4 классов)

Монолитный скрипт [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php) разбивается на 6 PSR-4 классов в `packages/outbox/src/Schema/` (`FlexChassis\Outbox\Schema\`):
1. `OutboxSchemaConfig` — `schema`, `scopeColumn` (`'scope_id'`), `allowedOriginScopeTypes`, `CustodyStateMap`, `maxAttempts = 12`.
2. `OutboxRoleMap` — обязательные `roleToCellMap`, `publisherRoles`, `workerRoles`, `operatorRoles`, `readinessRoles`, `utilityReadRoles`, `ownerRole`, `migratorRole`, `maintenanceRole`.
3. `SchemaDdlBuilder` — таблицы, партиции, индексы, `CHECK`-ограничения.
4. `RoutineDdlBuilder` — все `SECURITY DEFINER`-функции (`SET search_path = pg_catalog, <schema>, pg_temp`, `S07`) с унифицированным неймингом `snake_case_v1` (`append_event_v1`, `ack_delivery_v1`, `release_delivery_v1`, `fail_delivery_v1`, `consumer_diagnostics_v1`, `transition_intent_v1`, `claim_intents_v1` и др.; deprecated-алиасы старых имён на 1 релизный цикл).
5. `GrantDdlBuilder` — `ALTER ... OWNER TO`, `REVOKE ALL ... FROM PUBLIC`, узкие `GRANT EXECUTE` (включая `consumer_diagnostics_v1()` для `readinessRoles` / `*_runtime`), `ALTER DEFAULT PRIVILEGES`.
6. `PartitionMaintainer` — `ensureDailyPartitions()`, `detachPartitionConcurrently()` (`try/finally` восстановление таймаутов), `detachExpiredPartitionsConcurrently()`.

---

### 4. Реестр 19 багов шасси и сквозной закалки `packages/testing`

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
    alt "Pre-auth / Post-auth WireError (4xx)"
        K->>K: "Verify correlation headers (opId, digest, traceparent, sig)"
        alt "Valid Wire correlation headers present"
            K-->>N: "HTTP 4xx SIGNED envelope (v1-response, outcome=not_applied)"
            N-->>C: "Signed 4xx WireResponse"
            C->>C: "Verify remoteCell HMAC + opId + input_hash + traceparent"
            C-->>W: "WireReceipt(outcome=NotApplied, retryable=false)"
            W->>W: "Transition -> DeadLetter / failureStatus"
        else "Malformed non-Wire garbage request"
            K-->>N: "HTTP 400 unsigned RFC 9457 application/problem+json"
        end
    else "Valid signature + context"
        opt "Non-mutation read (op.mutation === false)"
            K->>R: "SET wire:nonce:v1:{local}:{issuer}:{nonce} 1 PX 65000 NX"
            alt "Already exists (Replay)"
                K-->>C: "HTTP 409 SIGNED NotApplied (error_code=replay_detected)"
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

#### Ключевая оптимизация RTT в `TenantSqlTransaction` и `SqlGuardChain` (Баги #7, #9, #10)

```mermaid
flowchart LR
    SQL["Raw SQL Query"] --> V["PostgresIdentity::verifyOnce(PDO) [WeakMap, 0 RTT после 1-го запроса]"]
    V --> PW["TenantSqlGuard::warmUpIfIdle(Connection, PDO) [1 batch до BEGIN]"]
    PW --> LEX["SqlStatementAnalyzer::analyze(SQL) [SINGLE PASS: Lexer + Clause AST]"]
    LEX --> ANA["SqlStatementAnalysis (cteNames, tableReferences, mutations)"]
    ANA --> TGT["TenantSqlGuard::targets(Connection, Analysis, searchPath)"]
    TGT -->|"targets != []"| CTX["TenantSqlGuard::context(Connection) + ScopeAncestrySqlGuard::assertAllowed()"]
    TGT -->|"targets == []"| FSM
    CTX --> FSM["StateMachineSqlGuard::assertAnalysisAllowed(Analysis, Connection, mergedProtectedTables)"]
    FSM --> RLS["TenantSqlGuard::assertAllowed(Connection, Context, Targets) [проброс 25P02]"]
    RLS --> EXEC["Execute SQL on PG 19"]
```

| Этап жизненного цикла транзакции | До (RTT) | После (RTT) | За счёт чего сокращено |
|---|---:|---:|---|
| `ConnectionHygiene::resetAll()` | `2` (`DISCARD ALL` + `pg_advisory_unlock_all()`) | `1` (`DISCARD ALL`) | В PG 19 `DISCARD ALL` уже снимает все сессионные локи |
| `PostgresIdentity::verify()` в `SafeTenantRuntime` | `1` на каждую TX | `0` (`1` раз на жизнь `PDO`) | Кеш `WeakMap<PDO, string>` (`verifyOnce()`) |
| `TenantSqlGuard` metadata lookup (N таблиц) | до `N` внутри TX (риск `25P02`) | `0` внутри TX (`1` batch на старт `PDO`) | Batch pre-warm `pg_class`/`pg_attribute` до `BEGIN` |
| `BEGIN` + `ISOLATION` + 1-RTT CTE | `2–3` | `1–2` (`BEGIN` [+ `SET TRANSACTION`] + CTE с `statement_timeout`) | Удалён `WireKernel::pinTimeout()`; `statement_timeout` внутри 1-RTT CTE |
| Проверка `pg_backend_pid()` перед `COMMIT` | `1` (+2 на savepoint) | `0` (в штатном пути) | `PDO` object id + `inTransaction` + `depth` (0 RTT); смена `backend_pid` ловится на CTE следующей TX (сохраняется `strictPidProbeOnCommit`) |
| **Итого на 1 корневую Wire/Tenant TX (warm PDO)** | **6–8 RTT** | **2–3 RTT** | **−60% сетевых RTT на транзакцию** |

#### Полная матрица 19 багов шасси и сквозной закалки

| # | Sev | Точный файл и класс::метод | Первопричина и суть исправления | Обязательный негативный регрессионный тест |
|---|---|---|---|---|
| **1** | P0 | [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L56-L81) `handle()`, [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L99-L273) `rejectRequest()` / `verifyResponse()`, [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L255-L270), [RemoteCustodyEffectStore.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/RemoteCustodyEffectStore.php#L240-L257) | `WireKernel` возвращал неподписанный `badRequest()`, который клиент превращал в `502 Unknown (retryable: true)` → бесконечные ретраи. Исправление: подписывать детерминированные 4xx ключом `localCell` (`v1-response`, привязка к `request_signature`, `operation_id`, `input_hash`, `traceparent`); различать signed `NotApplied` (`retryable=false` → `DeadLetter`) и unsigned MITM/502 (`Unknown` → `Uncertain`). | `SignedFourXxAndMitmRejectionTest` |
| **2** | P1 | [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L39-L51) & `#L123-L133`, [WireSignatureVerifier.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireSignatureVerifier.php#L9-L40) + `NonceReplayStoreInterface` / `RedisNonceReplayStore` / `InMemoryRingNonceStore` | Read-операции (`mutation === false`) не используют `WireCommandStore`, поэтому подписанный запрос можно реплеить в окне ±30с. Исправление: атомарный `SET wire:nonce:v1:{local}:{issuer}:{nonce} 1 PX 65000 NX` строго *после* проверки HMAC; fail-closed `503 replay_guard_unavailable` при отказе стора; `409 replay_detected` при повторе. | `ReadNonceReplayRejectionTest` |
| **3** | P1 | [CurlWireTransport.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/CurlWireTransport.php#L30-L90) `send()`, [WireProtocol.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/WireProtocol.php#L74-L132) | Отсутствие `CURLOPT_NOSIGNAL => true` вызывало ложные `CURLE_OPERATION_TIMEDOUT` при `<1000ms` без c-ares; `CURLOPT_POSTFIELDS` слался даже на `GET`/`HEAD`. Исправление: `CURLOPT_NOSIGNAL => true`; для `GET`/`HEAD` использовать `CURLOPT_HTTPGET`/`CURLOPT_NOBODY`, запрещать HTTP-тело, считать дайджест от `'{}'`. | `CurlWireTransportVerbAndSignalTest` |
| **4** | P2 | [JcsCanonicalizer.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Jcs/JcsCanonicalizer.php#L42-L84) → `packages/kernel/src/Json/JcsCanonicalizer.php` | `ini_set('serialize_precision', '-1')` мутирует глобальный INI процесса. Исправление: pure-PHP Dragon4 с IEEE-754 binary64 round-to-even через `Brick\Math\BigInteger` и форматированием ECMA-262 §6.1.6.1.20 / RFC 8785 §3.2.2.3, `0` вызовов `ini_set()`. | `JcsRfc8785PureFormatterTest` |
| **5** | P0 | [StateMachineSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/StateMachineSqlGuard.php#L16-L238) `runGuarded()`, `enter()`, `leave()`, `assertQueryAllowed()` | `$entityType` никогда не проверялся (переход сделки открывал `UPDATE tasks...`), `leave()` игнорировал `$gucName`, состояние хранилось в `private static`. Исправление: привязка фрейма к `non-empty-list<string> $allowedTables` (запрет `'*'`), валидация `$gucName` и `$expectedToken` в `leave()`, instance-level `WeakMap<ConnectionInterface, ...>`, регистрация singleton в `RuntimeServiceProvider`. | `StateMachineCrossTableIsolationTest` |
| **6** | P0 | [StateMachine.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/StateMachine/StateMachine.php#L78-L118) `extractState()` | `is_callable([$entity, $method])` давал `true` для всех классов с `__call()` (Eloquent), а `get_object_vars()` пропускал `__isset`/`__get`. Исправление: `method_exists()` + `ReflectionMethod::isPublic()` (не-static, 0 обязательных аргументов) + чтение magic `__isset`/`__get` без импорта Eloquent (`S17`). | `StateMachineMagicCallModelTest` |
| **7** | P0 | [SqlGuardChain.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SqlGuardChain.php#L21-L61) `attach()`, `protectState()` | `[]` по умолчанию затирал `StateMachineSqlGuard::DEFAULT_PROTECTED_TABLES = ['*' => ['status', 'stage_id', 'state']]`; выполнялась двойная токенизация SQL. Исправление: слияние дефолтной карты в `effectiveProtectedTables()` + единый проход через `SqlStatementAnalyzer::analyze($sql)`. | `SqlGuardChainDefaultProtectionTest` |
| **8** | P0 | [ContextRequestBoundaryMiddleware.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Http/ContextRequestBoundaryMiddleware.php#L23-L104), [RecoveryGenerationFence.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/RecoveryGenerationFence.php#L34-L37) | Возвращался пустой dummy `Response 200` с отложенным выполнением в `send()` (ломало CORS, OTel, `TestResponse`) и не-RFC-9457 JSON `{"code":...}`. Исправление: синхронный `$this->boundary->handle($request, $pipeline)` (через нативный `ContextRequestBoundary` из `axiomasoft/tenant` `1.0.0`) с реальным `Response`; `application/problem+json` с префиксом из `ChassisBrandConfig`; запрет unmanaged `StreamedResponse` внутри фрейма (`S04`). | `ContextRequestBoundaryMiddlewarePipelineTest` |
| **9** | P1 | [TenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantSqlTransaction.php#L84-L255), [TenantTransactionRunner.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantTransactionRunner.php#L15-L118), [WireKernel.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/WireKernel.php#L92-L189), [SafeTenantRuntime.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/SafeTenantRuntime.php#L23-L39), [PostgresIdentity.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/PostgresIdentity.php#L12-L38), [ConnectionHygiene.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ConnectionHygiene.php#L49-L72) | `finally` стирал флаг `poisoned` через `unset($frames[$db])`; делалось 6–8 RTT на транзакцию; дублировался `TenantTransactionRunner`. Исправление: `WeakMap<PDO, TransportHealth>` до `DISCARD ALL` + `clearPoison($pdo)`; `statement_timeout` в 1-RTT CTE (`ScopeContext::withStatementTimeoutMs()`); `PostgresIdentity::verifyOnce()`; удаление `pinTimeout()` и `pg_advisory_unlock_all()`; слияние `TenantTransactionRunner`. | `TenantTransactionPoisonPersistenceAndRttTest` |
| **10** | P1 | [TenantSqlGuard.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/TenantSqlGuard.php#L44-L114) `targets()`, `warmUpIfIdle()`, `assertAllowed()` | Плоский `in_array` по токенам срабатывал на алиасы, колонки, CTE и путал одноимённые таблицы разных схем; cache miss в aborted TX затирал `25P02`. Исправление: сопоставление только `SqlStatementAnalysis::tableReferences` с учётом схемы, `search_path` и CTE; batch pre-warm RLS до `BEGIN`; явный проброс `PDOException('25P02')`. | `TenantSqlGuardPrecisionAnd25P02Test` |
| **11** | P1 | [ScopeContext.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Scope/ScopeContext.php#L116-L124) & `#L181-L184` `__construct()`, `matchesTransactionIdentity()` | Несортированный `visibleScopeIds` (`['a','b']` vs `['b','a']`) ломал вложенные TX ошибкой `TenantContextSwitchException`. Исправление: детерминированная `sort($normalizedVisible, SORT_STRING)`. | `ScopeContextVisibleOrderNestedTxTest` |
| **12** | P1 | [OrgScopeFacility.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/OrgScopeFacility.php#L40-L124), [FlexCrmTenantSqlTransaction.php](file:///home/vostrikov/projects/flexcrm/apps/crm/app/Tenancy/FlexCrmTenantSqlTransaction.php#L41) → `packages/runtime/src/Tenancy/{ScopeFacility,ActiveScopeFrame}.php` | Мутация неинициализированных `readonly`-свойств в `prepare()` вызывала фатальный `Error: Cannot modify readonly property` при повторном входе. Исправление: полностью stateless `ScopeFacility`, хранящий `ActiveScopeFrame` строго в `FrameState`. | `ScopeFacilityReentrancyTest` |
| **13** | P2 | [ProgressHeartbeat.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/ProgressHeartbeat.php#L14-L33), [TenantBindingAdapter.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Tenancy/TenantBindingAdapter.php#L84-L181), [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L209), [MigrationDownGuard.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/MigrationDownGuard.php#L137), [TestResourceGuard.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/TestResourceGuard.php#L36-L41) | Зависимость от wall-clock (`time()`, `filemtime()`, `DateTimeImmutable('now')`); жёсткий `array_diff_key` отвергал безопасные PDO-опции (`ATTR_TIMEOUT`, `ATTR_ERRMODE`); `===`/`!==` для секретов/имён БД. Исправление: `hrtime(true) + boot_id` в `ProgressHeartbeat`; allowlist PDO-опций + PG `clock_timestamp()` в `TenantBindingAdapter` и `claim_intents_v1()`; `hash_equals()` в guard'ах. | `MonotonicClockAndPdoOptionsTest` |
| **14** | P0 | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1073-L1086) & `#L1251-L1317` (`releasedelivery` → `release_delivery_v1`, `claim_deliveries_v1`) | Перевод доставки в `dead_letter` по `out_of_order_timeout` (или `attempts >= 12` при sweep) оставлял `events.published_at = NULL`, навечно возвращая тенант в Dirty-Set каждые 300с. Исправление: обновлять `events.published_at = COALESCE(e.published_at, v_now)` при отсутствии других `pending`/`leased` доставок. | `OutOfOrderDlqMarksEventPublishedTest` |
| **15** | P0 | [Service.php](file:///home/vostrikov/projects/flexcrm/packages/runtime/src/Service.php#L44-L53), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1394-L1451) & `#L1943-L2012` → `GrantDdlBuilder` | `/ready` вызывал `consumer_diagnostics_v1()` под ролью `*_runtime`, но `GRANT EXECUTE` был выдан только `worker`/`operator` (`42501 permission denied` → вечный `503`). Исправление: выдать `EXECUTE` всем `*_runtime` (`readinessRoles` / `publisherRoles`) + `SET statement_timeout = '2s'`. | `ReadinessUnderRuntimeRolePgTest` |
| **16** | P0 | [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L1730-L1773) `transition_intent_v1()` | Не проверялось `lease_expires_at > clock_timestamp()`, поэтому зависший воркер с истёкшей лизой коммитил устаревший переход; `COALESCE(p_error_redacted, '')` превращал `NULL` в `''`. Исправление: lock-then-clock CTE (`FOR UPDATE`, затем проверка `li.lease_expires_at > pg_catalog.clock_timestamp()`) и сохранение `NULL`. | `ExpiredIntentLeaseTransitionRejectedTest` |
| **17** | P1 | [FencedConsumer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/FencedConsumer.php#L84-L195) & `#L242-L298` `consumeBatch()`, `claimBatch()` | В settlement-вызовы передавался `$workerLease` (`null` при авто-захвате) вместо `$lease`; `claimBatch()` не освобождал авто-захваченную лизу; `$db->transactionLevel()` пропускал сырые `PDO::beginTransaction()`. Исправление: передавать `$lease`, сделать `WorkerLease` обязательным в `claimBatch()`, проверять `TransactionState::isOpen($db)`, освобождать авто-лизу в `finally`. | `FencedConsumerLeaseAndRawPdoTxTest` |
| **18** | P1 | [FaultIsolatedWorkerLoop.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php#L85-L94), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L435-L476) → `PartitionMaintainer` | `requeueTail()`/`complete()` вне `try/catch` роняли цикл при сбое Redis после успешной TX; `detachPartitionConcurrently()` оставлял сессионный `lock_timeout = '2s'`. Исправление: `try/catch` без карантина здорового тенанта + `EX_TEMPFAIL (75)`; `try/finally` восстановление `lock_timeout` и `statement_timeout`. | `WorkerLoopRedisSettlementAndDetachTimeoutTest` |
| **19** | P1 | [DeliverySettlement.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/DeliverySettlement.php#L179), [IntentWorker.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/IntentWorker.php#L274), [ReconciliationSweeper.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/ReconciliationSweeper.php#L138), [PhpRedisDirtySetClient.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/PhpRedisDirtySetClient.php#L130-L144), [RedisDirtySetCoordinator.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RedisDirtySetCoordinator.php#L26-L81), [TenantQuarantinePolicy.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/TenantQuarantinePolicy.php#L59-L85) | Сырой `$error->getMessage()` (SQL/PII/токены) писался в БД; `EVAL` слал тело Lua-скрипта каждый раз; `CLAIM_LUA_SCRIPT` начинал с `offset = 0` и обрывался на `maxScan = 512` (голодание аккаунта №513+). Исправление: `ErrorRedactor::redact()` (до 512 байт); `EVALSHA` + `NOSCRIPT → SCRIPT LOAD`; `DirtySetKeySchema` + lazy-прунинг карантина и rotating cursor `KEYS[5]`. | `ErrorRedactorEvalShaAndNoStarvationTest` |
| **S09 / S17 / S18** | P0/P1 | [GuardedPostgresProvisioner.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/GuardedPostgresProvisioner.php#L158-L190), [TenantTxIsolationOrderLivePgTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php#L33-L52), [ChassisProductLiteralTest.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/tests/ChassisProductLiteralTest.php) | Сессионный `pg_advisory_lock(..., 0)` в тестовом провижионере (`S09`), `markTestSkipped` (`S18`), ослабленные копии literal-теста. Исправление: `flock(LOCK_EX)` в приватном каталоге `0700`; удаление `markTestSkipped` (fail при отсутствии PG env); единый `ChassisProductLiteralTest` по `packages/*/{src,database}`. | `ChassisHygieneGateTest` |

Дополнительное эксплуатационное требование `pm.max_requests` (CF-20): сохранять `pm.max_requests = 1` до зелёного прохождения интеграционного стенда `FpmPoisonReplacementTest` под живым PHP-FPM master + `axiomasoft/tenant` (доказательство физической смерти отравленного PID и отсутствия утечек между тенантами A/B); только после этого переключать на `950..1050`.

### 5. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Чинить баги точечно без негативных регрессионных тестов | Без механических тестов рой исполнителей воспроизведёт те же дефекты при следующих правках (`ADR-N37`). |
| Переписать шасси с нуля | Ломает N−1 контракты (`S13`) и вендорные контракты `.private-vendor/*`. |
| Подключить C-расширение `libpg_query` вместо single-pass `SqlStatementAnalyzer` | Усложняет supply-chain, сборку и SLSA-аттестацию каждого контейнера под PHP 8.6 + PG 19 ради ~20 µs разницы. |
| Оставить продуктовые литералы с временным allowlist | Allowlist закрепляется навсегда и разрушает нейтральность `S17`. |
| In-memory PHP circuit breaker для деградации Wire | В PHP-FPM нет разделяемой памяти между запросами, состояние теряется. |
| Сразу выставить `pm.max_requests = 1000` | Без доказанного убийства отравленного дочернего PID возникает риск утечки контекста между тенантами A и B. |
| Сессионные `pg_advisory_lock` ради простоты | Несовместимы с PgBouncer transaction mode (`S09`), блокировки утекают между сессиями. |

### 6. Автоматические инварианты приёмки

| ID | Инвариант | Механизм |
|---|---|---|
| N06-I1 | Все 19 регрессионных тестов из матрицы + `ChassisHygieneGateTest` существуют, исполняются, `0` skipped/incomplete и зелёные | `GateCompletenessTest`, `tools/bin/gate` |
| N06-I2 | Сканер `S17` и `ChassisProductLiteralTest` по `packages/*/{src,database}/**/*.{php,sql}` находят `0` вхождений; `TariffGatePort` удалён | `tools/bin/gate`, PHPStan `flexcrm.chassisNeutral` |
| N06-I3 | В `packages/{wire,runtime,outbox}` отсутствуют `time()`, `microtime()`, `date()`, `new DateTime*` для дедлайнов и freshness-проверок | PHPStan `flexcrm.monotonicTime` |
| N06-I4 | В SQL-литералах и heredoc отсутствуют `pg_advisory_lock(` и `pg_advisory_unlock(`; GUC ставятся только через `SET LOCAL` или `set_config(..., true)` | SQL AST-коллектор (`ADR-N35`), PHPStan `flexcrm.noSessionAdvisoryLock` |
| N06-I5 | `json_decode` подписываемых payload запрещён вне `JcsCanonicalizer` и строгого `StreamingJsonLexer` (отказ на дублях ключей, `S02`) | PHPStan |
| N06-I6 | Сравнение подписей, подтверждений БД и токенов только через `hash_equals()` | PHPStan |
| N06-I7 | `#[\NoDiscard]` стоит на всех публичных `verify*`, `try*`, `run`, `compile` в шасси | PHPStan `flexcrm.noDiscardRequired` |
| N06-I8 | Публичный API шасси не имеет ломающих удалений относительно N−1 снапшота (`S13`) | contract diff в гейте |
| N06-I9 | Бенчмарки пайплайна, RTT-счётчики и Wire-профили записаны в receipt, пропуск квалификации запрещён (`S18`) | `--receipt-out=/tmp/gate.json` |

---

## Приложение A. Сводный набор PHPStan-правил кластера (уровень L8/L9, `0`-baseline)

| Идентификатор | Что запрещает или требует | ADR |
|---|---|---|
| `flexcrm.sdkNoIo` | I/O-классы и функции в `FlexCrm\Sdk\*` | N01 |
| `flexcrm.chassisNeutral` | Продуктовые литералы и `FlexCrm\*`/`App\*` в `FlexChassis\*` и `axiomasoft/*` | N01, N06 |
| `flexcrm.bannedSuffix` | `*Port`/`*Interface` в модулях; `*Operation`/`*CommandHandler`/`*QueryHandler`/`*McpTool`; старое имя `AccessControl` | N01, N03 |
| `flexcrm.operationShape` | Форма `*Action`/`*Query`, `#[Operation]`, `#[ExposeMcp]`/`#[McpInternalOnly]`, `#[\NoDiscard]` | N02, N03 |
| `flexcrm.noRuntimeReflection` | Рефлексия атрибутов в рантайм-пути | N02 |
| `flexcrm.noIoInTransaction` | Внешний I/O в `*Action`/`*Query` и `TransactionalStage` | N03, N06 |
| `flexcrm.problemOnly` | Собственные классы исключений в модулях | N04 |
| `flexcrm.noAutoloadRegister` | `spl_autoload_register` | N05 |
| `flexcrm.monotonicTime` | Wall-clock в дедлайнах и freshness-проверках | N06 |
| `flexcrm.noSessionAdvisoryLock` | Сессионные advisory-локи, `SET` без `LOCAL` | N06 |

## Приложение B. Команда приёмки кластера

```bash
FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json
```

Кластер принят, если в receipt одновременно выполнено всё:
- все 12 шагов гейта зелёные;
- `0` skipped и incomplete во всех обнаруженных тестах;
- Deptrac `skip_violations: {}` (включая слой `VendorDomainPackages` Кольца 0.5);
- сканер `S17` и `ChassisProductLiteralTest` = `0` совпадений;
- `flex:manifest:compile --check` без diff;
- N−1 contract diff без несовместимостей.
