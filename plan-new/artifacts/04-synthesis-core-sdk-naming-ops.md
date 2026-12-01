# Wave 1 Synthesis (R1): Core Architecture, Naming Standard & Unified Operation SDK

> **Источники синтеза:** Промпты `01..03` и отчёты `1_Эталонная Архитектура Ядра FlexCRM.md` (**#1**), `2_Стандарт Нейминга и Рефакторинг FlexCRM.md` (**#2**), `3_Архитектура единого Operation SDK FlexCRM.md` (**#3**).
> **Базовый стек и инварианты:** PHP `^8.6` (PHP-FPM + Nginx, без Octane/Fibers), Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL `19.0` (`DEFAULT uuidv7()`, `ENABLE + FORCE RLS`, `ltree`, `\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`), Redis `7`, `axiomasoft/packman 0.1.2` (`auto_load_migrations = false`), `opis/json-schema ^2.6`, `brick/math`, `PHPStan 2.3.1`, `Deptrac 3.0.0`, `ShipMonk composer-dependency-analyser 1.8.4`.

---

## 1. Топология пакетов, расхождение по Core SDK и Composer-упаковка

### 1.1. Кольцо 0: Нейтральное шасси (`packages/*` — `FlexChassis\*`, инвариант S17)
Во всех трёх отчётах сохраняются 5 пакетов нейтрального шасси с полным запретом продуктовых/CRM литералов (`company_id`, `deal`, `crm`, имена клеток и вертикалей):
- `packages/kernel` (`axiomasoft/flex-kernel`, `FlexChassis\Kernel\`): `ScopeContext`, `DomainProblem`, `ProblemDetails`, `ProblemCategory`, `TariffGatePort`, `TenantTransactionPort`, `ExternalIoGuard`, `AuditPort`. Зависит только от PHP 8.6 и `AllowedDomainLibraries` (`Brick\Math`, `Ramsey\Uuid`, `Psr\Clock`, `Uri\Rfc3986`, `Time`).
- `packages/wire` (`axiomasoft/flex-wire`, `FlexChassis\Wire\`): `WireProtocol`, `WireClient`, `WireKernel`, `JcsCanonicalizer` (RFC 8785), `WireHeaderConfig`.
- `packages/outbox` (`axiomasoft/flex-outbox`, `FlexChassis\Outbox\`): `OutboxWriter`, `FencedConsumer`, `DirtySet`, `IntentWorker`, `[NEW] OutboxAuditAdapter`, `[NEW] JcsValidatingEventCodec`, `[NEW] Wakeup\` (`WakeupEngine`).
- `packages/runtime` (`axiomasoft/flex-runtime`, `FlexChassis\Runtime\`): `[NEW] CellBootstrap`, `[NEW] ManifestCompiler`, `[NEW] ProblemProjector`, `[NEW] PostgresConnectionConfigFactory`, `[NEW] PgTenantTransactionPort`, `[NEW] ResolveTenantScopeMiddleware`.
- `packages/testing` (`axiomasoft/flex-testing`, `FlexChassis\Testing\`): `TestResourceGuard`, `GuardedPostgresProvisioner` (строго `require-dev`, изолирован от prod boot).

### 1.2. Расхождение по новому продуктовому SDK пакету (#1 vs #2 vs #3)

| Параметр | Отчёт #1: `packages/sdk` | Отчёт #2: Без нового пакета в `packages/` | Отчёт #3: `packages/core-sdk` |
|---|---|---|---|
| **Путь и Composer** | `packages/sdk` (`axiomasoft/flex-sdk`) | Нет (только 5 пакетов шасси + `modules/crm/VerticalHost`) | `packages/core-sdk` (имя пакета явно не зафиксировано, по конвенции `axiomasoft/flex-core-sdk`) |
| **PHP Namespace** | `FlexCrm\Sdk\` | — | `FlexChassis\CoreSdk\Operations\` |
| **Состав и зависимости** | **Строго Stateless, Zero-I/O, Zero-DB, Zero-Framework, Zero-Vendor** (зависит только от `axiomasoft/flex-kernel`). Хранит `ModuleManifest`, `*Contributor`, `EntityRef`, `FlexOrgScopeDecoder`, `VerticalModuleContract`, `CompiledEntityCatalog` | Контракты вертикалей предполагаются в `VerticalHost` (`modules/crm/VerticalHost`) и шасси | Хранит И декларативные контракты/атрибуты (`#[Operation]`, `#[Expose*]`, `InputDTO`/`OutputDTO` VOs), И рантайм-исполнители (`OperationPipeline`, `SchemaCompiler`, `RecursiveBoundarySchemaValidator`, `StrictJsonLexicalGuard`, `JcsContractHasher`), зависящие от `opis/json-schema`, `brick/math`, `TariffGatePort`, `AzGuard` |
| **Соблюдение S17** | **Да**: продуктовые контракты вынесены в `FlexCrm\Sdk\`, а `FlexChassis\` чист на 100% | **Нарушает кросс-клеточную потребность**: `central`, `files`, `messenger`, `feed`, `ai` не могут импортировать `modules/crm/VerticalHost` | **Нарушает S17**: внутри `FlexChassis\CoreSdk\` объявлен продуктовый `enum CellId` (`central\|crm\|files\|messenger\|feed\|ai`), `mask_152fz` и `cf_*` правила кастомных полей CRM |
| **Плюсы** | Чистая граница Deptrac (`FlexSdk -> [ChassisKernel]`); доступен всем 6 клеткам и вертикалям; невозможно протащить SQL/Laravel внутрь SDK | Минимум пакетов | Единый коробочный `OperationPipeline` + compile-time `ops-compile` для REST + Wire + MCP |
| **Минусы** | Операции в #1 описаны через внешние `inputSchemaPath` вместо DTO-генерации #3 | Вакуум между `FlexChassis\` и 6 клетками для `ModuleManifest`, `EntityRef` и `OperationDefinition` | Смешивает чистые декларативные атрибуты/DTO (нужные в `Domain`/`Application`) с тяжёлым рантайм-пайплайном (место которому в `packages/runtime`) |

### 1.3. Изолированная Composer-упаковка монорепозитория (Вариант C из #1)
- **Удаляются навсегда:** нетрекаемый `packages/kernel/vendor/` (27 MB), ручной `packages/runtime/src/bootstrap.php` (`spl_autoload_register`), хаки и глобальные классы в `apps/files/bootstrap/providers.php` (`FilesSheetsScopeServiceProvider`, `FilesSheetsTariffCommand` → `FlexCrm\Files\Spreadsheets\Presentation\Console\SyncSheetsTariffCommand`), брошенная папка `apps/comms/`, чужие зависимости `Chatom` и `Messenger\*` из `apps/feed`.
- **Корневой `composer.json` (`flexcrm/workspace-tools`):** dev-only CLI тулинг (`phpstan`, `larastan`, `deptrac`, `composer-dependency-analyser`, `rector`). Ни один `packages/*` или `modules/*/*` не имеет своей папки `vendor/`.
- **Клеточная изоляция (`apps/<cell>/composer.json`):** каждая из 6 клеток имеет собственный `composer.json` и `composer.lock`, подключая через `"type": "path"` с `"options": {"symlink": true, "reference": "none"}` только `../../packages/*`, `.private-vendor/*` и **строго модули своей клетки** (`../../modules/<cell>/*`, плюс `../../modules/verticals/*` для `apps/crm`). В `autoload_psr4.php` клетки `feed` физически отсутствуют пути к классам `crm` или `messenger`.
- **Prod Docker сборка:** `COMPOSER_MIRROR_PATH_REPOS=1 composer install --working-dir=apps/<cell> --no-dev --prefer-dist --classmap-authoritative`.
- **CLI синхронизации и аудита lock-файлов:** `tools/bin/workspace composer:sync` и `tools/bin/workspace lock:verify-consistent` (проверяет отсутствие вложенных `vendor/`, `"php": "^8.6"`, `"dont-discover": ["*"]`, идентичность версий сторонних пакетов между 6 `apps/*/composer.lock`, прогон `composer-dependency-analyser` на `SHADOW_DEPENDENCY` и `DEV_DEPENDENCY_IN_PROD`).

---

## 2. Контракты Ядра, `ModuleManifest`, `CellBootstrap` и шаблон модуля (Отчёт #1)

### 2.1. Полные сигнатуры `ModuleManifest` и продуктовых контрибьюторов (`packages/sdk`, PHP 8.6)

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Sdk\Module;

use FlexCrm\Sdk\Compliance\{PersonalDataEraserDescriptor, RetentionRuleDescriptor};
use FlexCrm\Sdk\Entitlements\{TariffFeatureDescriptor, TariffQuotaDescriptor};
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Lifecycle\LifecycleHookDescriptor;
use FlexCrm\Sdk\Messaging\{OutboxEventDescriptor, WorkerDescriptor};
use FlexCrm\Sdk\Operation\OperationContributor;
use FlexCrm\Sdk\Security\PermissionCatalogContributor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

enum TenancyPlane: string {
    case Control = 'control';
    case TenantData = 'tenant_data';
}

enum ModuleTier: string {
    case PlatformCore = 'platform_core';
    case BusinessDomain = 'business_domain';
    case IndustryVertical = 'industry_vertical';
}

interface CoreModuleInterface {
    public string $id { get; }
    public string $cellId { get; }
    public TenancyPlane $plane { get; }
    public ModuleTier $tier { get; }
    public string $version { get; }
}

interface ModuleManifest extends
    CoreModuleInterface,
    PermissionCatalogContributor,
    ModuleSettingsContributor,
    EntityTypeContributor,
    OperationContributor
{
    /** @var list<string> Эксклюзивные PG-схемы модуля (для генерации data-ownership.json) */
    public array $ownedSchemas { get; }
    /** @var list<string> Строгий DAG ID модулей-зависимостей (порядок загрузки и Packman SchemaSet) */
    public array $dependsOn { get; }
    /** Относительный путь к миграциям для Packman SchemaSet (auto_load_migrations = false) */
    public ?string $migrationSetPath { get; }
    /** Опциональный единственный ServiceProvider (<= 150 LOC) только для вендорных движков */
    public ?string $serviceProvider { get; }

    /** @return list<class-string<PermissionCatalogContributor|ModuleSettingsContributor|EntityTypeContributor|OperationContributor>> */
    public function contributors(): array;
    /** @return array<class-string, class-string> Stateless/scoped DI-биндинги */
    public function bindings(): array;
    /** @return list<TariffFeatureDescriptor> */
    public function tariffFeatures(): array;
    /** @return list<TariffQuotaDescriptor> */
    public function tariffQuotas(): array;
    /** @return list<OutboxEventDescriptor> */
    public function events(): array;
    /** @return list<WorkerDescriptor> */
    public function workers(): array;
    /** @return list<LifecycleHookDescriptor> */
    public function lifecycleHooks(): array;
    /** @return list<RetentionRuleDescriptor> */
    public function retentionRules(): array;
    /** @return list<PersonalDataEraserDescriptor> */
    public function personalDataErasers(): array;
    /** @return list<ModuleExtensionPoint> */
    public function extensionPoints(): array;
}

final readonly class ModuleExtensionPoint {
    /**
     * @param string $slotKey Идентификатор слота Packman (напр. 'crm.deal.stage_guard')
     * @param class-string $contractInterface PHP-интерфейс точки расширения
     * @param list<class-string> $contributors Классы-обработчики от модуля
     */
    public function __construct(
        public string $slotKey,
        public string $contractInterface,
        public array $contributors = [],
        public int $priority = 0,
    ) {}
}

interface VerticalModuleContract extends ModuleManifest {
    /** Короткий slug для маршрутов /api/v1/verticals/{appSlug}/* и неймспейса сущностей */
    public string $appSlug { get; }
    /** Ортогональный слот аддона в Tariffler */
    public string $tariffAddonSlot { get; }
    /** Ключ пер-пользовательской квоты мест (в #1: 'vertical.construction.seats') */
    public string $seatQuotaKey { get; }
    /** @return list<string> Ключи стандартных сущностей CRM для монтирования UI-панелей Packman */
    public function attachedEntityTypes(): array;
}
```

**Специализированные контрибьюторы и `EntityRef` (`packages/sdk`):**
```php
namespace FlexCrm\Sdk\Security;
interface PermissionCatalogContributor {
    /** @return list<PermissionDescriptor> */
    public function permissions(): array;
    /** @return list<SystemRoleGrantDescriptor> */
    public function defaultRoleGrants(): array;
}

namespace FlexCrm\Sdk\Settings;
interface ModuleSettingsContributor {
    /** @return list<SettingGroupDescriptor> */
    public function settings(): array;
}

namespace FlexCrm\Sdk\Entity;
final readonly class EntityRef {
    /** @param non-empty-string $type '<module_id>.<entity_slug>' или 'smart.<process_slug>'
     *  @param non-empty-string $id UUIDv7 */
    public function __construct(public string $type, public string $id) {}
}
interface EntityTypeContributor {
    /** @return list<EntityTypeDescriptor> */
    public function entities(): array;
}

namespace FlexCrm\Sdk\Operation;
enum OperationKind: string { case Query = 'query'; case Command = 'command'; }

final readonly class McpToolAnnotations {
    public function __construct(
        public bool $readOnlyHint,
        public bool $destructiveHint = false,
        public bool $idempotentHint = false,
        public bool $openWorldHint = false,
    ) {}
    public static function readOnlyClosedWorld(): self {
        return new self(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false);
    }
}
final readonly class HttpBinding {
    /** @param 'GET'|'POST'|'PUT'|'PATCH'|'DELETE' $method */
    public function __construct(public string $method, public string $path, public int $successStatus = 200) {}
}
final readonly class WireBinding {
    /** @param list<string> $allowedCallerCells */
    public function __construct(public string $procedure, public array $allowedCallerCells, public bool $allowInsideCallerTx = false) {}
}
final readonly class McpBinding {
    public function __construct(public string $toolName, public string $title, public string $description, public McpToolAnnotations $annotations) {}
}
final readonly class OperationDescriptor {
    /** @param class-string $handlerClass */
    public function __construct(
        public string $operationId,
        public OperationKind $kind,
        public string $handlerClass,
        public string $requiredPermission,
        public string $inputSchemaPath,
        public string $outputSchemaPath,
        public ?string $requiredFeatureKey = null,
        public ?string $requiredAppSeatKey = null,
        public ?HttpBinding $http = null,
        public ?WireBinding $wire = null,
        public ?McpBinding $mcp = null,
    ) {}
}
interface OperationContributor {
    /** @return list<OperationDescriptor> */
    public function operations(): array;
}
```

### 2.2. `ManifestCompiler` и `CellBootstrap` (`packages/runtime`)
- **`ManifestCompiler`** (`FlexChassis\Runtime\Bootstrap\ManifestCompiler`, CLI `tools/bin/workspace manifest:compile --verify-clean`):
  - На этапе сборки читает список `ModuleManifest` классов клетки (`apps/<cell>/bootstrap/manifests.php`), проверяет топологическую сортировку `dependsOn` (DAG без циклов), уникальность ключей (включая префикс `vertical.<appSlug>.*`), валидность JSON Schema через `Opis\JsonSchema\CompliantValidator` и полноту `McpToolAnnotations`.
  - Компилирует O(1) OPcache-файл `apps/<cell>/bootstrap/cache/flex_manifest.php` (0 рефлексии на запрос в PHP-FPM) + автогенерирует `architecture/manifests/{modules,capabilities,tariff-catalog,data-ownership}.json` (ликвидируя ручную синхронизацию 6 файлов).
- **`CellBootstrap`** (`FlexChassis\Runtime\Bootstrap\CellBootstrap`):
  - Сжимает `apps/<cell>/bootstrap/app.php` всех 6 клеток до **20 LOC** (лимит `<= 25 LOC`):
    ```php
    <?php
    declare(strict_types=1);

    use FlexChassis\Runtime\Bootstrap\{CellBootstrap, CellProfile, TenancyPlane};
    use FlexCrm\Sdk\Tenancy\FlexOrgScopeDecoder;

    return CellBootstrap::configure(
        basePath: dirname(__DIR__),
        profile: new CellProfile(
            cellId: 'crm',
            plane: TenancyPlane::TenantData,
            runtimeRole: 'crm_runtime',
            workerRole: 'crm_worker',
            defaultSchema: 'crm_platform',
            scopeDecoder: FlexOrgScopeDecoder::class,
        ),
        manifests: require __DIR__ . '/manifests.php',
    )->create();
    ```
  - **`PostgresConnectionConfigFactory`**: единый конфиг БД для всех 6 клеток без копипасты `config/database.php`: `'sslmode' => env('DB_SSLMODE', 'verify-full')` + обязательный `'sslrootcert'`, `\PDO::ATTR_PERSISTENT => false`, `\PDO::ATTR_EMULATE_PREPARES => false` (не ломает boolean в PG), `\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` (замена депрекейтнутого в PHP 8.5+ `PDO::PGSQL_ATTR_DISABLE_PREPARES`, совместимость с PgBouncer transaction pooling), `\PDO::ATTR_STRINGIFY_FETCHES => false`.
  - **Единый конвейер скоупов:** `ResolveTenantScopeMiddleware` (`packages/runtime`) + `FlexOrgScopeDecoder` (`packages/sdk\Tenancy\`) дают единый middleware-алиас `flex.scope` во всех 5 тенантных клетках (упраздняя `OrgScopeFacility` локально в `apps/crm` и самописные `RequireFilesScope`, `RequireMessengerAccess`, `RequireActiveAuditRole`).
  - **Глобальный рендеринг ошибок:** подключает `ProblemProjector` в `withExceptions()` с `shouldRenderJsonWhen(static fn (): bool => true)`.
  - **Изоляция тестовых гардов:** `TestResourceGuard` / `TestGuardConfig` подключаются строго при `APP_ENV === 'testing'` и `class_exists(...)`.

### 2.3. Унифицированные контракты `packages/kernel`: `DomainProblem`, `TariffGatePort`, `TenantTransactionPort`, `ExternalIoGuard`

#### A. `DomainProblem` + `ProblemDetails` + `ProblemCategory` (`FlexChassis\Kernel\Problem\`)
- Домен оперирует `ProblemCategory` (без утечки `int $status` в конструктор и без перепутывания порядка аргументов за счёт `final protected __construct`). Каждый модуль имеет ровно 1 `final class <Module>Problem extends DomainProblem` со статическими фабриками (ликвидируя 22 существующих разнородных класса ошибок и локальные рендереры `RenderVaultProblem`, `RenderFilesProblem`, `RenderLegalHoldMoveProblem`, `OrgStructureException`, `HttpProblemException`).
- **`ProblemProjector`** (`packages/runtime`) проецирует `DomainProblem` в 3 транспорта:
  1. **HTTP REST:** `application/problem+json` (RFC 9457).
  2. **Wire RPC:** типизированный `WireError` (`error_code`, `category`, `retryable`).
  3. **MCP `tools/call`:** для всех категорий, кроме `InvariantViolation`, возвращает `CallToolResult(isError: true)` со структурированным объектом в `structuredContent` и сериализованным текстом в `content`; только `InvariantViolation` (500) уходит в протокольный JSON-RPC `-32603`.

```php
<?php
declare(strict_types=1);

namespace FlexChassis\Kernel\Problem;

enum ProblemCategory: string {
    case Validation = 'validation';             // HTTP 422, MCP isError: true, retryable: false
    case NotFound = 'not_found';                // HTTP 404, MCP isError: true, retryable: false
    case Conflict = 'conflict';                 // HTTP 409, MCP isError: true, retryable: false
    case PreconditionFailed = 'precondition';   // HTTP 412, MCP isError: true, retryable: false
    case Unauthenticated = 'unauthenticated';   // HTTP 401, MCP isError: true, retryable: false
    case Forbidden = 'forbidden';               // HTTP 403, MCP isError: true, retryable: false
    case EntitlementDenied = 'entitlement';     // HTTP 403, MCP isError: true, retryable: false
    case QuotaExceeded = 'quota_exceeded';      // HTTP 429, MCP isError: true, retryable: false
    case RateLimited = 'rate_limited';          // HTTP 429, MCP isError: true, retryable: true
    case LegalHoldLocked = 'legal_hold';        // HTTP 423, MCP isError: true, retryable: false
    case ExternalUnavailable = 'unavailable';   // HTTP 503, MCP isError: true, retryable: true
    case InvariantViolation = 'invariant';      // HTTP 500, JSON-RPC -32603, retryable: false

    public function httpStatus(): int {
        return match ($this) {
            self::Unauthenticated => 401,
            self::Forbidden, self::EntitlementDenied => 403,
            self::NotFound => 404,
            self::Conflict => 409,
            self::PreconditionFailed => 412,
            self::Validation => 422,
            self::LegalHoldLocked => 423,
            self::QuotaExceeded, self::RateLimited => 429,
            self::ExternalUnavailable => 503,
            self::InvariantViolation => 500,
        };
    }
}

final readonly class InvalidParamViolation {
    public function __construct(public string $pointer, public string $code, public string $reason) {}
}

final readonly class ProblemDetails implements \JsonSerializable {
    /**
     * @param list<InvalidParamViolation> $invalidParams
     * @param array<string, scalar|array<array-key, scalar>|null> $extensions
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public string $detail,
        public string $errorCode,
        public ProblemCategory $category,
        public bool $retryable = false,
        public ?string $instance = null,
        public ?string $traceId = null,
        public array $invalidParams = [],
        public array $extensions = [],
    ) {}

    public function withOccurrence(string $instance, string $traceId): self {
        return clone($this, ['instance' => $instance, 'traceId' => $traceId]);
    }

    #[\Override]
    public function jsonSerialize(): array { /* RFC 9457: type, title, status, detail, error_code, retryable, instance?, trace_id?, invalid_params?, ...extensions */ }
}

abstract class DomainProblem extends \RuntimeException {
    private const string TYPE_NAMESPACE_URI = 'https://problems.flexcrm.io/';

    final protected function __construct(
        public readonly string $errorCode,
        public readonly string $title,
        string $detail,
        public readonly ProblemCategory $category,
        public readonly ?bool $retryableOverride = null,
        public readonly array $invalidParams = [],
        public readonly array $extensions = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct(message: $detail, code: $category->httpStatus(), previous: $previous);
    }

    public function isRetryable(): bool {
        return $this->retryableOverride ?? match ($this->category) {
            ProblemCategory::RateLimited, ProblemCategory::ExternalUnavailable => true,
            default => false,
        };
    }

    #[\NoDiscard]
    public function toProblemDetails(): ProblemDetails {
        return new ProblemDetails(
            type: self::TYPE_NAMESPACE_URI . str_replace('.', '/', $this->errorCode),
            title: $this->title,
            status: $this->category->httpStatus(),
            detail: $this->getMessage(),
            errorCode: $this->errorCode,
            category: $this->category,
            retryable: $this->isRetryable(),
            invalidParams: $this->invalidParams,
            extensions: $this->extensions,
        );
    }
}
```

#### B. Единый `TariffGatePort` (`FlexChassis\Kernel\Entitlements\TariffGatePort`)
Упраздняет дублирующий `FlexChassis\Kernel\Ports\TariffGatePort`; объединяет `minimumEpoch` / `localEntityCap` и проверку пер-пользовательских лицензий `AppSeat`:
```php
<?php
declare(strict_types=1);

namespace FlexChassis\Kernel\Entitlements;

enum EntitlementConsistency: string {
    case CachedSnapshotAllowed = 'cached';
    case WriteFreshRequired = 'write_fresh';
}

final readonly class EntitlementContext {
    public function __construct(
        public EntitlementConsistency $consistency = EntitlementConsistency::CachedSnapshotAllowed,
        public int $minimumEpoch = 1,
        public bool $localEntityCap = false,
    ) {}

    public static function forWrite(int $minimumEpoch = 1, bool $localEntityCap = false): self {
        return new self(EntitlementConsistency::WriteFreshRequired, $minimumEpoch, $localEntityCap);
    }
}

final readonly class EntitlementDecision {
    public function __construct(
        public bool $granted,
        public string $accountId,
        public string $subjectKey,
        public int $snapshotEpoch,
        public ?string $denialErrorCode = null,
    ) {}
}

final readonly class AppSeatDecision {
    /** @param numeric-string $assignedSeats @param numeric-string $purchasedSeats */
    public function __construct(
        public bool $granted,
        public string $accountId,
        public string $actorUserId,
        public string $appSeatKey,
        public int $snapshotEpoch,
        public string $assignedSeats,
        public string $purchasedSeats,
        public ?string $denialErrorCode = null,
    ) {}
}

interface TariffGatePort {
    /** @template T @param \Closure(): T $work @return T */
    public function withinRequest(\Closure $work): mixed;

    public function hasFeature(string $accountId, string $featureKey, EntitlementContext $context = new EntitlementContext()): bool;
    public function requireFeature(string $accountId, string $featureKey, EntitlementContext $context = new EntitlementContext()): EntitlementDecision;

    public function hasAppSeat(string $accountId, string $actorUserId, string $appSeatKey, EntitlementContext $context = new EntitlementContext()): bool;
    public function requireAppSeat(string $accountId, string $actorUserId, string $appSeatKey, EntitlementContext $context = new EntitlementContext()): AppSeatDecision;

    /** @return numeric-string|null */
    public function limitFor(string $accountId, string $quotaKey, EntitlementContext $context = new EntitlementContext()): ?string;
}
```

#### C. Единый `TenantTransactionPort` и `ExternalIoGuard`
Заменяет расщеплённые `TenantSqlTransaction` и `TenantTransactionRunner` (1-RTT CTE `SET LOCAL` + `TRANSACTION READ ONLY`, состояние в `WeakMap<\PDO, ActiveTenantTransaction>`, PID через `\Pdo\Pgsql::getPid()`), а также злоупотребление `LocalPortTransactionGuard` в `DocumentVault`:
```php
<?php
declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

enum TransactionMode: string { case ReadWrite = 'read_write'; case ReadOnly = 'read_only'; }

final readonly class TenantGucContext {
    /** @param array<string, string> $cellGucs */
    public function __construct(
        public string $accountId,
        public string $actorUserId,
        public string $activeRoleId,
        public string $orgLtreePath,
        public array $cellGucs = [],
    ) {}
}

final readonly class ActiveTenantTransaction {
    public function __construct(
        public int $backendPid,
        public int $savepointDepth,
        public TransactionMode $mode,
        public TenantGucContext $gucs,
    ) {}
}

interface TenantTransactionPort {
    /** @template T @param \Closure(ActiveTenantTransaction): T $work @return T */
    public function run(TenantGucContext $gucs, \Closure $work, TransactionMode $mode = TransactionMode::ReadWrite): mixed;
    /** Строго транзакционный pg_try_advisory_xact_lock(key1, key2); сессионные локи запрещены (S09) */
    public function tryAdvisoryXactLock(int $namespaceKey, int $resourceKey): bool;
    public function inTransaction(): bool;
    public function current(): ?ActiveTenantTransaction;
}

namespace FlexChassis\Kernel\Io;

enum ExternalIoChannel: string {
    case HttpEgress = 'http_egress';
    case WireSyncRpc = 'wire_sync_rpc';
    case ObjectStorage = 'object_storage';
    case AntivirusStream = 'antivirus_stream';
    case LlmProvider = 'llm_provider';
    case MailTransport = 'mail_transport';
    case WebsocketBroadcast = 'websocket_broadcast';
}

interface ExternalIoGuard {
    /** Бросает TransactionIoViolationProblem (InvariantViolation), если открыта любая БД-транзакция (S04) */
    public function assertOutsideTransaction(ExternalIoChannel $channel, string $operationName): void;
}
```

#### D. Решения по 4 мёртвым портам и извлечению 5 Core Platform Services
- **Судьба 4 мёртвых портов в `packages/kernel/src/Ports/`:**
  1. `AuditPort` → **оживить** как `FlexChassis\Kernel\Audit\AuditPort::recordInTransaction(AuditEntryDraft $entry): void`, реализация `OutboxAuditAdapter` в `packages/outbox` (пишет в локальный Outbox в активной TX → `FencedConsumer` доставляет в `feed/Audit`).
  2. `Events\EventCodec` → **оживить** и реализовать в `packages/outbox` как `JcsValidatingEventCodec` (`JcsCanonicalizer` + `Opis\JsonSchema\Validator` по `OutboxEventDescriptor`).
  3. `PersonalDataMarker` → **удалить** из `kernel`; заменить в SDK на атрибут свойства `#[PersonalData(category: PiiCategory, strategy: ErasureStrategy)]` + `PersonalDataEraserDescriptor`.
  4. `RetentionPolicy` → **удалить** из `kernel`; заменить в SDK на `RetentionRuleDescriptor` (`\Time\Duration` + координация с `LegalHold`).
- **Декомпозиция 5 платформенных сервисов (без 7-й клетки и без сетевого I/O в TX):**
  1. `WakeupDriver` (из `Tasks`) → движок `FlexChassis\Outbox\Wakeup\` в `packages/outbox` + локальная таблица `<cell_schema>.sys_wakeups` в каждой клетке под ролями `<cell>_runtime`/`<cell>_worker` (обслуживание через PG 19 `REPACK (CONCURRENTLY)`).
  2. `SavedViews` (из `Tasks`) → `[NEW] modules/crm/SavedViews` (`crm_platform.{saved_views,saved_view_scopes,saved_view_commands}`).
  3. `SettingsCascade` (из `OrgStructure`, с удалением дубля `PgOrgSettingsRepository`) → контракты и чистый каскад в `packages/sdk\Settings\` + `[NEW] modules/crm/Settings` (`crm_platform.org_settings` с PG 19 `ON CONFLICT DO SELECT`, read-only `SettingsReaderPort::getEffective()` в `in-tx-allowlist.json`, репликация снапшота `crm.settings.snapshot.v1` через Outbox в `<cell>.settings_replica` для `files`, `messenger`, `feed`, `ai`).
  4. `EntityRegistry` (из 10 модулей) → статический O(1) `CompiledEntityCatalog` в `packages/sdk` + `[NEW] modules/crm/EntityDirectory` (`crm_platform.entity_links` + криптографически подписанный `EntityAttachmentGrant` для внешних клеток).
  5. `SmartProcesses` (из `DynamicProcesses`) → `[NEW] modules/crm/SmartProcesses` (`crm_smart.{object_types,field_defs,records,record_links}` с версионированием `schema_revision`), оставляя `DynamicProcesses` чистым BPM-движком (`crm_workflows`).

### 2.4. Канонический шаблон модуля (`Adaptive Clean Slice`), Deptrac 3.0 и CI-инварианты
- **Раскладка и квоты LOC (Отчёт #1 vs стереотипные папки Отчёта #2):**
  - `composer.json` (`<= 60 LOC`) | `database/migrations/` | `resources/schemas/`
  - `src/<Module>Manifest.php` + `src/Manifest/*` (`ModuleManifestLayer`, `<= 250 LOC`, 0 I/O и состояния; отменяет искусственный лимит `service_provider_max_loc: 80`)
  - `src/Contracts/` (`<= 120 LOC`, виден только модулям **своей** клетки: межмодульные `interface`, `final readonly` DTO, `enum`)
  - `src/Domain/` (`@deptrac-internal`, `<= 300 LOC`: в #1 `Model/`, `ValueObject/`, `Policy/`, `Event/`, `Exception/<Module>Problem.php`, `Repository/*Interface.php`; в #2 множественное число папок `Models/`, `ValueObjects/`, `Enums/`, `Events/`, `Policies/`, `Services/`, `Repositories/`, `Problems/`)
  - `src/Application/` (`@deptrac-internal`, `<= 180 LOC`: в #1 вертикальные слайсы `Application/<Slice>/<Command|Query>Handler` + `CQRS Fast-Track` через `<Slice>ReadQueryInterface`; в #2 стереотипные папки `Application/{Actions,Queries,Dtos,Ports,Listeners,Projectors,Jobs}/`)
  - `src/Infrastructure/` (`@deptrac-internal`, `<= 250 LOC`, `<= 150 LOC` на максимум 1 `<Module>ServiceProvider.php`: только **исходящие (driven)** адаптеры `Persistence/Pg*`, `Outbox/`, `External/`/`Adapters/`, `Wire/`; **запрещены** любые `*Controller`, `*Request`, `*Routes`, `*Mcp*`)
  - `src/Presentation/` (`@deptrac-internal`, `<= 100 LOC`, `<= 60 LOC` на контроллер: только **входящие (driving)** адаптеры `Http/{Controllers,Requests,Resources,Routes}/`, `Wire/`, `Mcp/`, `Broadcast/`, `Console/`; **жёстко запрещён** импорт `Infrastructure\`)
- **Матрица «когда нужен `interface`, а когда прямой `final readonly class`»:**
  - **Обязателен `interface`:** (1) Репозиторий транзакционного агрегата (1 на агрегат, не по методу на поле); (2) Узкий Read-Query интерфейс (CQRS Fast-Track); (3) Межмодульный шов в `src/Contracts/` (с контролем `in-tx-allowlist.json`); (4) Внешний сетевой/файловый I/O шлюз (точка `ExternalIoGuard::assertOutsideTransaction()`); (5) Адаптер к `.private-vendor/*` (`Vaulter*`, `Chatom`, `SocKit`, `Commerz`, `Proxyma`).
  - **Строго `final readonly class` БЕЗ интерфейса:** (1) Доменная политика/калькулятор (`Domain/Policies/`, `Domain/Services/`); (2) Прикладной UseCase (`Action`/`Query`/`Handler` — у него не бывает 2 рантайм-реализаций); (3) Внутренний SQL-гидратор/маппер в `Infrastructure/Persistence/`.
- **Исправление корневой ошибки `tools/deptrac/layers.yaml` (почему 41+ файл попали в `Infrastructure/`):**
  - В старом `layers.yaml` `Presentation` не имел доступа к `ChassisRuntimeWireOutbox` и `VendorDomainPackages`, но имел доступ к `Infrastructure`.
  - В новом `layers.yaml` (покрывающем `packages`, `modules` включая `verticals`, и `apps`): шасси делится на `ChassisTransportRuntime` (`packages/wire` + транспортная часть `packages/runtime`) и `ChassisPersistenceOutbox` (`packages/outbox` + `Database|Outbox` часть `packages/runtime`). `Presentation` получает доступ к `[Application, Domain, Contracts, ChassisKernel, FlexSdk, ChassisTransportRuntime, Framework, AllowedDomainLibraries]`, а связь `Presentation -> Infrastructure` **удалена**. Парный `tools/deptrac/cells.yaml` блокирует кросс-клеточные импорты и ограничивает `modules/verticals/*` зависимостями только на `FlexSdk` и `Contracts` клетки `crm`.
- **12 неигнорируемых (`->nonIgnorable()`) правил CI/PHPStan (`flexcrm.arch.*` в `tools/bin/gate`):**
  1. `noPresentationInInfrastructure` (`NoPresentationArtifactsInInfrastructureRule`: запрет `*(Controller|Request|Resource|Routes|WireEndpoint|McpToolContributor|McpHandler|ChannelAuthorizer)` и папок `Http|Api|Rest|Mcp|Broadcast|Routes` в `src/Infrastructure/`).
  2. `noInfrastructureInPresentation` (Deptrac `--report-uncovered --fail-on-uncovered`).
  3. `crossCellIsolation` (Deptrac `cells.yaml` + `composer-dependency-analyser`).
  4. `intraCellContractsOnly` (`@deptrac-internal` + `in-tx-allowlist.json`).
  5. `domainProblemSingleHierarchy` (все `*Problem`/`*Exception` наследуют `DomainProblem`, закрытый `__construct`, запрет `render()`).
  6. `noManualAutoloadOrNestedVendor` (запрет `spl_autoload_register`, `eval`, классов в `bootstrap/`, папок `*/vendor` вне `apps/*` и корня).
  7. `chassisNeutralityS17` (сканер продуктовых литералов в `packages/{kernel,wire,outbox,runtime,testing}`).
  8. `noFloatInMoneyAndQuotas` (запрет `float` в `Domain/`, `Contracts/`, `Entitlements/`, `Commerce/`, `AiMetering/`).
  9. `noRawTxOrSessionLocks` (запрет `DB::transaction()`, `PDO::beginTransaction()`, `pg_advisory_lock` без `_xact_`).
  10. `noIoInsideTransaction` (PHPStan Call-Graph + рантайм `ExternalIoGuard`).
  11. `manifestCompleteness` (`manifest:compile --verify-clean`, `<= 1` ServiceProvider `<= 150 LOC`, `bootstrap/app.php <= 25 LOC`, 0 git diff в `architecture/manifests/*.json`).
  12. `dbSecurityAndPdoGuard` (`bin/db migration:audit`: `auto_load_migrations === false`, `\Pdo\Pgsql::ATTR_DISABLE_PREPARES`, `SET LOCAL lock_timeout`, `ENABLE + FORCE RLS` + InitPlan `(SELECT current_setting(...))`).

---

## 3. Канонический словарь нейминга и стратегия миграции (Отчёт #2)

### 3.1. Полная таблица топологии: пакеты, 6 клеток, модули и вертикали («Было → Стало»)
Канонический regex ФС модулей (`NL-FS-001` и `CallEdgeCollector`):
`^modules/(?P<group>central|crm|files|messenger|feed|ai|verticals)/(?P<module>[A-Z][a-zA-Z0-9]+)/src/`

| Группа | Было (Путь) | Стало (Путь) | Composer (Стало) | Корневой PHP Namespace (в #2) | `<domain_slug>` | Действие |
|---|---|---|---|---|---|---|
| **Chassis** | `packages/{kernel,runtime,wire,outbox,testing}` | без изменений | `axiomasoft/flex-{kernel,runtime,wire,outbox,testing}` | `FlexChassis\{Kernel,Runtime,Wire,Outbox,Testing}\` | `kernel`, `wire` | Сохранить |
| **Cells (6)** | `apps/{central,crm,files,messenger,feed,ai}` | без изменений (`apps/comms` удалить!) | `flexcrm/app-{central,crm,files,messenger,feed,ai}` | `App\` (изолированно внутри клетки) | `central..ai` | Убрать дубль `flexcrm/messenger`; DB коннект `'central'` |
| **central** | `modules/central/Provisioning` | `modules/central/Provisioning` | `flexcrm/mod-provisioning` | `FlexCrm\Modules\Provisioning\` | `provisioning` | Пакет |
| **central** | `modules/central/GlobalIdentity` | `modules/central/Identity` | `flexcrm/mod-identity` | `FlexCrm\Modules\Identity\` | `identity` | Переименовать (без `Global`) |
| **central** | `modules/central/Entitlements` | `modules/central/Entitlements` | `flexcrm/mod-entitlements` | `FlexCrm\Modules\Entitlements\` | `entitlements` | Пакет |
| **central** | *(план)* `AiMetering` / `SaasBilling` | `modules/central/{AiMetering,Billing}` | `flexcrm/mod-{ai-metering,billing}` | `FlexCrm\Modules\{AiMetering,Billing}\` | `ai_metering`, `billing` | Планируемые (без `Saas`) |
| **crm** | `modules/crm/OrgStructure` | `modules/crm/Organization` | `flexcrm/mod-organization` | `FlexCrm\Modules\Organization\` | `org` | Переименовать |
| **crm** | `modules/crm/AccessControl` | `modules/crm/AccessControl` | `flexcrm/mod-access-control` | `FlexCrm\Modules\AccessControl\` | `access` | Пакет |
| **crm** | `modules/crm/Crm` | `modules/crm/Sales` | `flexcrm/mod-sales` | `FlexCrm\Modules\Sales\` | `sales` | **Ликвидация тавтологии `crm.crm.*`** |
| **crm** | `modules/crm/DynamicProcesses` | `modules/crm/SmartProcesses` + `modules/crm/Workflows` | `flexcrm/mod-smart-processes`, `flexcrm/mod-workflows` | `FlexCrm\Modules\{SmartProcesses,Workflows}\` | `smart_process`, `workflows` | **Сплит: кастом-сущности vs BPM** |
| **crm** | `modules/crm/{Tasks,Calendar}` | `modules/crm/{Tasks,Calendar}` | `flexcrm/mod-{tasks,calendar}` | `FlexCrm\Modules\{Tasks,Calendar}\` | `tasks`, `calendar` | Пакет |
| **crm** | `modules/crm/TenantCommerce` | `modules/crm/Commerce` | `flexcrm/mod-commerce` | `FlexCrm\Modules\Commerce\` | `commerce` | Переименовать (без `Tenant`) |
| **crm** | *(план/резерв)* | `modules/crm/{Attendance,VerticalHost,Marketing}` | `flexcrm/mod-{attendance,vertical-host,marketing}` | `FlexCrm\Modules\{Attendance,VerticalHost,Marketing}\` | `attendance`, `vertical_host`, `marketing` | Замена `att.*`, `mkg.*` |
| **files** | `modules/files/DocumentVault` | `modules/files/DocumentVault` | `flexcrm/mod-document-vault` | `FlexCrm\Modules\DocumentVault\` | `files` | Починить PSR-4 у 2 классов `Vaulter` |
| **files** | `modules/files/OfficeCollab` | `modules/files/Collab` | `flexcrm/mod-collab` | `FlexCrm\Modules\Collab\` | `collab` | Переименовать (без `Office`) |
| **files** | `modules/files/{Spreadsheets,DocumentTemplates}` | без изменений | `flexcrm/mod-{spreadsheets,document-templates}` | `FlexCrm\Modules\{Spreadsheets,DocumentTemplates}\` | `sheets`, `templates` | Пакет |
| **messenger** | `modules/messenger` *(плоский)* | `modules/messenger/Messenger` | `flexcrm/mod-messenger` | `FlexCrm\Modules\Messenger\` | `messenger` | **На 2-й уровень + вернуть `Webhooks`** |
| **messenger** | `modules/notifications` *(плоский)* | `modules/messenger/Notifications` | `flexcrm/mod-notifications` | `FlexCrm\Modules\Notifications\` | `notifications` | **На 2-й уровень** |
| **feed** | `modules/feed` *(плоский)* | `modules/feed/Feed` | `flexcrm/mod-feed` | `FlexCrm\Modules\Feed\` | `feed` | **На 2-й уровень** (вместо `company-feed`) |
| **feed** | `modules/audit` *(плоский)* | `modules/feed/Audit` | `flexcrm/mod-audit` | `FlexCrm\Modules\Audit\` | `audit` | **На 2-й уровень** (`Erasure` мессенджера вернуть в `Messenger`) |
| **ai** | `modules/ai/{AgentRuntime,ExternalEgress}` + план `{McpHub,KnowledgeRag,OfficeAiBridge}` | `modules/ai/...` | `flexcrm/mod-{agent-runtime,external-egress,mcp-hub,knowledge-rag,office-ai-bridge}` | `FlexCrm\Modules\{AgentRuntime,ExternalEgress,McpHub,KnowledgeRag,OfficeAiBridge}\` | `agents`, `egress`, `mcp`, `knowledge`, `office_ai` | Пакеты + планируемые |
| **verticals** | `modules/verticals/` *(пусто)* | `modules/verticals/{Construction,Hospitality,Accounting,Clinics,Logistics}` | `flexcrm/vertical-{construction,hospitality,accounting,clinics,logistics}` | `FlexCrm\Verticals\{Construction,Hospitality,Accounting,Clinics,Logistics}\` | `construction`, `hospitality`, `accounting`, `clinics`, `logistics` | Подключаемые вертикали (единый `Hospitality`, замена `cns.*`) |

### 3.2. Словарь 19 архетипов PHP-классов, методов и запрет `*Port` / `*Interface` (Отчёт #2)
- **Дерево `src/` в #2 (`NL-PHP-004`):** `Domain/{Models,ValueObjects,Enums,Events,Policies,Services,Repositories,Problems}/`, `Application/{Actions,Queries,Dtos,Ports,Listeners,Projectors,Jobs}/` (при >25 сценариях допускается подпапка агрегата в ед.ч. `Actions/Deal/`), `Infrastructure/{Persistence,Wire,Adapters,Mappers,Providers}/` (`Infrastructure/Repositories/` и парные `Wakeup`+`Wakeups` запрещены), `Presentation/{Http,Wire,Mcp,Console}/` (`Http/{Controllers,Requests,Resources}/`).
- **19 архетипов классов:**
  1. **Aggregate/Entity** (`Domain/Models/`): сущ. ед.ч., `final class` (`Deal`, не `DealEntity`).
  2. **Value Object** (`Domain/ValueObjects/`): сущ. ед.ч., `final readonly class`, `clone($this, [...])` (`Money`, `QuietHours`, без суффикса `VO`).
  3. **Domain Enum** (`Domain/Enums/`): без суффикса `Enum`, кейсы PascalCase (`enum DealStatus: string { case Won = 'won'; }`).
  4. **Domain Event** (`Domain/Events/`): `<Entity><PastParticiple>` (`DealStageChanged`, без `Event` и `On*`).
  5. **Domain Policy** (`Domain/Policies/`): `<Concept>Policy`, методы `can*`/`assert*` (`StageTransitionPolicy`).
  6. **Domain Stateless Service** (`Domain/Services/`): `<Concept>{Calculator,Matcher,Evaluator}` (`SeatProrationCalculator`).
  7. **Repository Contract** (`Domain/Repositories/`): `interface <Aggregate>Repository` **БЕЗ `Port`/`Interface`** (`DealRepository`).
  8. **Domain Problem** (`Domain/Problems/`): `final class <Module>Problem extends DomainProblem` со статическими фабриками.
  9. **Write Use-Case** (`Application/Actions/`): `final readonly class <Verb><Noun>Action` с единственным `public function execute(<Input> $input): <Output>`.
  10. **Read Use-Case** (`Application/Queries/`): `final readonly class <Verb><Noun>Query` с `#[\NoDiscard] public function execute(...): <Output>`.
  11. **Use-Case DTO** (`Application/Dtos/`): `final readonly class <UseCase>{Input,Output,Item}` (PHP 8.6 readonly defaults, `\Time\Duration`, `\SortDirection`).
  12. **Outbound Port Contract** (`Application/Ports/`): `interface <Noun>{Gateway,Gate,Mailer,Store,Seeder,Acceptor,Clock}` **БЕЗ `Port`/`Interface` и БЕЗ вендорных имён** (`EgressGateway`, `TariffGate`, `UploadSessionStore` вместо `ProxymaEgress`, `UploadSessions`, `DigestMailerPort`).
  13. **Event Listener** (`Application/Listeners/`): `<Verb><Noun>On<Event>Listener::handle()`.
  14. **Read-Model Projector** (`Application/Projectors/`): `<ReadModel>Projector::on<Event>()`.
  15. **Async Queue Job** (`Application/Jobs/`): `<Verb><Noun>Job` с атрибутами Laravel 13 `#[Queue]`, `#[Tries]`, `#[Timeout]`.
  16. **Persistence Adapter & Record** (`Infrastructure/Persistence/`): `Pg<Aggregate>Repository` + `Eloquent/<Entity>Record` с `#[Table('sales.deals', key: 'id', keyType: 'string', incrementing: false)]`.
  17. **Vendor/Tech/Wire Adapter** (`Infrastructure/{Adapters,Wire}/`): `<TechOrVendor><PortName>` (`ProxymaEgressGateway`, `VaulterUploadSessionStore`, `WireTariffGate`).
  18. **HTTP Controller/Request/Resource** (`Presentation/Http/...`): single-action `<Verb><Noun>Controller::__invoke(<Verb><Noun>Request $request)`.
  19. **Wire Endpoint & MCP Tool** (`Presentation/{Wire,Mcp}/`): `<Verb><Noun>WireEndpoint`, `<Verb><Noun>McpTool`.
- **Абсолютные запреты (`NL-PHP-005`, `NL-PHP-006`):** суффиксы `*Manager`, `*Helper`, `*Util`, `*Utils`, `*Common`, `*Base`, `*Handler` (в `Application/`), `*Interface`, `*Port`, `*Trait` (трейты только `Has*`/`Can*`/`InteractsWith*`), `*Enum`, `*VO`; префиксы `Manage*`, `Handle*`, `Do*`, `Perform*`; вендорные подстроки (`Vaulter`, `Chatom`, `Sockit`, `Proxyma`, `Tariffler`, `Azguard`) в `Domain\` и `Application\`; акронимы в капсе (PER-CS 3.1: `McpTool`, `HttpEgressGateway`, `RlsScope`, `Uuid`).

### 3.3. Стандарт PostgreSQL 19: схемы, таблицы, функции, GUC и роли
- **Схемы и таблицы (`NL-PG-008`, Вариант C):**
  - `REVOKE CREATE ON SCHEMA public FROM PUBLIC`; у всех `*_runtime` и `*_worker` ролей жёстко `search_path = pg_catalog` (неквалифицированный SQL без `<schema>.<table>` падает мгновенно).
  - Карта схем: `central` → `provisioning, identity, entitlements, ai_metering, billing`; `crm` → `org, access, sales, smart_process, workflows, tasks, calendar, attendance, marketing, commerce, vertical_host, vert_<slug>` (`office_ops` упраздняется); `files` → `files`; `messenger` → `messenger, notifications` (таблицы `audit.ntf_*` переносятся из чужой схемы `audit` в `notifications.*`!); `feed` → `feed, audit` (`social` переименовывается в `feed`, `comms` в `messenger`); `ai` → `ai_mcp, ai_agents, ai_knowledge, ai_egress, ai_bridge` (вместо `ai, ai_agt, ai_knk, ai_pxm`).
  - **Host-таблицы:** чистые существительные во мн.ч. `<= 32` байта без повтора схемы (`sales.deals`, `sales.quote_snapshots`, `tasks.tasks`, `tasks.wakeups`, `org.companies`, `messenger.channels`, `notifications.deliveries`); префиксы `crm_`, `tsk_`, `org_`, `ntf_` запрещены.
  - **Вендорные таблицы:** сохраняют вендорный префикс внутри схемы модуля-владельца (`entitlements.trf_*`, `access.azg_*`, `files.v_*`, `commerce`/`messenger` `cmz_*`, `feed.sck_*`, `ai_agents.cllm_*`, `ai_egress.pxm_*`) с меткой `"ownership": "vendor"` в `data-ownership.json`.
  - **Колонки:** PK `id` (`uuid`, `DEFAULT uuidv7()`), FK `<singular>_id`, bool `is_*|has_*|can_*`, время `<past_participle>_at` (`timestamptz`), дата `<noun>_on` (`date`), деньги `<noun>_minor` (`bigint`) + `<noun>_currency` (`char(3)`), полиморфная привязка `subject_type` (`text` в формате `<module_slug>.<singular_entity>`, без `\`) + `subject_id` (`uuid`).
  - **Вторичные объекты (`<= 63` байт `NAMEDATALEN - 1`):** `<table>_pkey`, `<table>_<cols>_uk`, `<table>_<col>_fk`, `<table>_<rule>_chk`, `<table>_<cols>_idx` (`*_gin_idx`, `*_gist_idx`, `*_hnsw_idx`; для `inet`/`cidr` в PG 19 запрещён `btree_gist`, только `GiST`), `<table>_<verb>_<noun>_trg`, `<table>_<scope>_<cmd>_rls` с обязательным `ENABLE + FORCE ROW LEVEL SECURITY`.
- **SQL-функции, GUC и роли (`NL-PG-010`):**
  - Функции: строго `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*_v[1-9][0-9]*$` (`SECURITY INVOKER` по умолчанию; если `SECURITY DEFINER` — обязателен `SET search_path = pg_catalog`). Функции `packages/outbox` `appendevt`, `ackdelivery`, `releasedelivery`, `faildelivery` переименовываются в `<schema>.{append_event,ack_delivery,release_delivery,fail_delivery}_v1`.
  - GUC-переменные: `^flexcrm\.[a-z][a-z0-9_]*$` (`flexcrm.account_id`, `flexcrm.actor_user_id`, `flexcrm.active_company_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`, `flexcrm.correlation_id`), только через `SET LOCAL`.
  - Пятёрка ролей на клетку: `^(central|crm|files|messenger|feed|ai)_(owner|migrator|maintenance|runtime|worker)$` (все `NOINHERIT NOBYPASSRLS`, SCRAM-SHA-256; в `audit` для WORM-таблиц у `feed_runtime` только `SELECT, INSERT`).

### 3.4. Сквозная грамматика ключей, REST, Wire и MCP
- **G1. Capabilities (`NL-KEY-011`):** `<domain_slug>.<singular_resource>.<action>` (`^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`). Миграция сокращений: `wsp.member.remove → org.member.remove`, `tsk.task.* → tasks.task.*`, `mkg.campaign.launch → marketing.campaign.launch`, `att.timesheet.export → attendance.timesheet.export`, `cns.object.view → construction.site.view`, `soc.post.* → feed.post.*`, `sp.entity.create → smart_process.record.create`, `office_files.company_drive.read → files.drive.view`. Инфраструктурные: `wire.<domain_slug>.<op>` и `webhooks.<domain_slug>.(inbound|outbound)`.
- **G2. Tariff Slots & Items (`NL-KEY-012`):**
  - Слоты калькулятора: `^(plan|app|addon|pack):[a-z][a-z0-9_]*$` (`plan:business`, `app:construction`, `app:accounting`, `app:hospitality`, `addon:collab`, `addon:sheets`, `pack:ai_tokens_10m`).
  - Фичи и квоты (строго 3 сегмента с типизированным терминалом!): `<domain_slug>.<item>.(enabled|limit|days)`. Базовый флаг модуля — `<slug>.core.enabled`. Ликвидация дублей: `vaulter.collab` + `vaulter.collab.enabled` → `collab.core.enabled`; `vaulter.sheets` + `vaulter.sheets.enabled` → `sheets.core.enabled`; `attendance.enabled` + `attendance.core.enabled` → `attendance.core.enabled`.
- **G3. Settings (`NL-KEY-011`):** `<domain_slug>.<group>.<key>` (`sales.pipeline.auto_archive_days`, `messenger.notifications.quiet_hours`).
- **G4. Outbox Events (`NL-EVT-013`):** `<domain_slug>.<entity>.<past_participle>.v<N>` (`sales.deal.stage_changed.v1`; CloudEvents `type = "io.flexcrm." + event_type_key`).
- **G5. Error Codes (`NL-PHP-007`, AIP-193):** `<domain_slug>.<snake_reason>` (`feed.poll_anonymity_minimum_invalid`, `entitlements.snapshot_stale`, `kernel.tenant_context_denied`; проверка 403 AzGuard/Tariffler всегда строго **до** 404 поиска записи).
- **G6. Сквозная формула API (Operation ID ↔ REST ↔ Wire ↔ MCP ↔ `contracts/`):**
  - **Operation ID:** `<module_slug>.<plural_resource>.<snake_action>` (`sales.deals.move_stage`). При совпадении имени ресурса со слагом модуля (`tasks`, `notifications`) по AIP-122 ресурс ставится в ед.ч.: `tasks.task.assign`.
  - **REST OpenAPI 3.1:** `/api/v1/<kebab-module>/<kebab-plural-resource>` (`PATCH` вместо `PUT` для частичных обновлений; для одноимённых модулей `/api/v1/tasks/{taskId}/assign`; для вертикалей `/api/v1/verticals/construction/sites/{siteId}/inspect`; кастомные действия по AIP-136 + Stripe — `POST .../{id}/<kebab-action>`).
  - **Wire HTTP RPC (`NL-WIRE-014`):** `POST /internal/v1/<kebab-module>/<kebab-resource>/<kebab-action>` (без тавтологий `crm.crm.*` и `comms.comms.*`). Заголовки **строго `FlexCrm-*` без `X-` (RFC 6648)**: `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest` (вместо `X-FlexCrm-Content-Digest`), `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed` (вместо `X-FlexCrm-Replayed`), `FlexCrm-Trace-Id`.
  - **MCP Tool Name (`NL-MCP-015`):** протокольное поле `name` строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` — `<module_slug>_<verb>_<noun>` (`sales_move_deal_stage`, `<= 64` симв., **ноль точек `.` и слэшей `/`**, так как Claude Messages API отвергает точки ошибкой 400, а OpenAI Codex запрещает `mcp__`); логическое имя хранится в `x-flexcrm-logical-tool` (`sales.move_deal_stage`). Чтения поддерживают `response_format: "concise" | "detailed"`.
  - **Структура `contracts/` (`NL-CONT-016`):** `contracts/_shared/{problem-details,pagination,wire-headers,cloudevents-envelope,mcp-tool-descriptor.v2}.schema.json`, `contracts/{central,crm,files,messenger,feed,ai}/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json,schemas/}` и `contracts/verticals/<slug>/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json,schemas/}`.

### 3.5. Стратегия zero-downtime миграции (Rector + PG 19 `security_invoker = true` Views)
Пятиэтапный конвейер **Expand → Alias → Migrate → Contract**:
1. **Этап 1 (Baseline & Санитария):** запуск `tools/bin/naming-lint` с `architecture/naming-baseline.json` (16 правил `NL-FS-001..NL-CONT-016`); удаление `apps/comms/`, дубля `PgOrgSettingsRepository`, слияние `Wakeup/`+`Wakeups/`, починка PSR-4 в `DocumentVault`.
2. **Этап 2 (ФС + Composer + Rector AST по 6 клеткам):** `git mv` плоских модулей на 2-й уровень, сплит `SmartProcesses`/`Workflows`, запуск Rector (`RenameClassRector` + `RenameStringRector`), верификация `composer validate --strict`, `phpstan`, `deptrac --no-cache`.
3. **Этап 3 (PG 19 Transactional DDL + Updatable `security_invoker = true` Views):** метаданный перенос в `pg_class` (сохраняет `relfilenode`/OID за ~2.6 мс без перезаписи диска) строго в одной транзакции с коротким `lock_timeout` и явным списком колонок (без `SELECT *`):
   ```sql
   BEGIN;
   SET LOCAL lock_timeout = '2s';
   SET LOCAL statement_timeout = '10s';
   CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_owner;
   ALTER TABLE crm.crm_deals SET SCHEMA sales;
   ALTER TABLE sales.crm_deals RENAME TO deals;
   ALTER INDEX sales.crm_deals_pkey RENAME TO deals_pkey;
   CREATE VIEW crm.crm_deals WITH (security_invoker = true) AS
       SELECT id, company_id, department_path, pipeline_id, stage_id, title,
              amount_minor, amount_currency, created_at, updated_at, closed_at
       FROM sales.deals
       WITH CASCADED CHECK OPTION;
   -- Перенос ALTER VIEW ... ALTER COLUMN ... SET DEFAULT при необходимости
   GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_deals TO crm_runtime, crm_worker;
   COMMIT;
   ```
   *(Примечание: `security_invoker = true` гарантирует расчёт политик RLS от имени вызывающей роли `crm_runtime`, а не владельца view `crm_owner`; старые функции `appendevt`/`ackdelivery` оставляются тонкими SQL-обёртками вокруг `*_v1`).*
4. **Этап 4 (Dual-Alias окно):** в `WireHeaderConfig` чтение `FlexCrm-* ?? X-FlexCrm-*`, проксирование старых Wire-путей с метрикой `flexcrm_legacy_wire_calls_total`, в REST `deprecated: true` + `x-sunset` + CI-гейт `oasdiff breaking --fail-on ERR`, в `McpHub` алиасы старых имён в `tools/call` (но не в `tools/list`), в правах/тарифах `LegacyKeyAliasMap`.
5. **Этап 5 (Contract при `flexcrm_legacy_*_total == 0` 14 суток):** `DROP VIEW IF EXISTS ...`, удаление обёрток `appendevt`, удаление `LegacyKeyAliasMap` и `naming-baseline.json`, включение `tools/bin/naming-lint --strict`.

---

## 4. Архитектура единого `OperationDefinition` / `OperationSDK` (Отчёт #3)

### 4.1. PHP 8.6 атрибуты, `InputDTO` / `OutputDTO` и `JsonSchemaValueObject`
Единственный источник истины операции — класс `OperationHandler` с декларативными атрибутами и парой `final readonly class` `InputDTO` / `OutputDTO` (используются промоутированные `public` параметры конструктора, чтобы не нарушать правило однократной инициализации `readonly` свойств с дефолтами в PHP 8.6).

- **Классовые атрибуты (`FlexChassis\CoreSdk\Operations\Attributes\` в #3):**
  - `#[Operation(id: string, risk: RiskClass, title: string, description: string, module: string, ownerCell: CellId, input: class-string, output: class-string, idempotent: bool = true)]`
    - `enum RiskClass: string`: `'read' | 'mutate_reversible' | 'mutate_financial' | 'mutate_external' | 'mutate_privileged' | 'destructive'`.
  - `#[ExposeRest(method: 'GET'|'POST'|'PUT'|'PATCH'|'DELETE', path: string, successStatus: int = 200, tag: ?string = null)]`
  - `#[ExposeWire(operation: string, deadlineClass: WireDeadlineClass = WireDeadlineClass::Standard)]`
    - `WireDeadlineClass::defaultBudget(): \Time\Duration`: `FastRead = 1500ms`, `Standard = 5000ms`, `HeavyMutation = 15000ms`.
  - `#[ExposeMcp(name: string, pinned: bool = false, deferred: bool = true, cacheScope: CacheScope = CacheScope::Principal, piiMode: PiiMode = PiiMode::Mask, confirmation: ConfirmationPolicy = ConfirmationPolicy::None, confirmationTtlSeconds: ?int = null, openWorld: bool = false)]`
    - `ConfirmationPolicy`: `'none' | 'required'` (2-Phase HITL для `ai_agent`, прямой проход для `human_direct`) `| 'always_two_phase'` (принцип 4 глаз `approverActorId !== actorId` и в REST, и в MCP).
    - `CacheScope`: `'none' | 'principal' | 'role' | 'company' | 'tenant' | 'public'`.
    - `PiiMode`: `'none' | 'mask_152fz' | 'tokenize_reversible' | 'strip_strict'`.
  - `#[RequiresEntitlement(slot: string, feature: ?string = null, requiresAppSeat: bool = false)]`
  - `#[RequiresPermission(string ...$permissions)]` (`IS_REPEATABLE`)
  - `#[AcceptPreviousContractHash(string ...$hashes)]` (окно совместимости N-1 при rolling deploy)
- **Атрибуты свойств/параметров DTO и решение REST Path/Query vs плоского JSON MCP:**
  - `#[FromRoute(string $paramName)]` и `#[FromQuery(?string $queryName = null)]`: в MCP и Wire все поля `InputDTO` компилируются в единый плоский `input_schema` верхнего уровня; для OpenAPI 3.1 поля с `#[FromRoute]`/`#[FromQuery]` выносятся в `parameters` (`in: path`, `in: query`) и исключаются из `requestBody`. При коллизии имён каналов `ops-compile` падает при сборке, а передача в REST JSON body ключа, помеченного `#[FromRoute]`/`#[FromQuery]`, отвергается в рантайме с `400 AMBIGUOUS_CHANNEL_PARAMETER` (защита от HTTP Parameter Pollution).
  - Схемные ограничения: `#[Description(string $text, ?string $serializedName = null, bool $containsPii = false)]`, `#[MinLength(int)]`, `#[MaxLength(int)]`, `#[Pattern(string)]`, `#[Format(string)]`, `#[IntRange(?int $min = null, ?int $max = null)]`, `#[MaxItems(int $value, int $minItems = 0, bool $uniqueItems = false)]`, `#[ArrayOf(string $itemType)]`.
- **Контракты исполнения и Value Objects:**
  ```php
  interface JsonSchemaValueObject {
      /** @return array<string, mixed> JSON Schema Draft 2020-12 (без float/number) */
      public static function jsonSchema(): array;
      public static function fromValidatedPrimitive(string|int|bool|array $value): static;
      public function toPrimitive(): string|int|bool|array;
  }

  /** @template TInput of object @template TOutput of object */
  interface OperationHandler {
      /** Исполняется в открытой Tx1 с FORCE RLS; 0 сетевого/файлового I/O (S04) */
      public function handle(ScopeContext $scope, object $input): object;
  }

  /** @template TInput of object */
  interface SupportsConfirmationPreview {
      /** Read-only превью в Tx0 перед выдачей токена 2-Phase HITL */
      public function buildConfirmationPreview(ScopeContext $scope, object $input): array;
  }
  ```
  - Базовые `JsonSchemaValueObject`: `UuidV7` (`format: 'uuid-v7'`, strict v7 regex), `MoneyString` (`format: 'decimal-money'`, regex `^-?(0|[1-9][0-9]{0,15})(\.[0-9]{1,4})?$`, `BigDecimal::parse($raw, allowedSyntax: NumberSyntax::DECIMAL, maxDigits: 20)` — отсекает `1e2` и float), `DateRange` (`from_iso <= to_iso`).

### 4.2. CLI-компилятор `tools/bin/ops-compile` и `McpOperationParityTest`
- **`SchemaCompiler`** конвертирует camelCase свойства DTO в `snake_case`, разворачивает `BackedEnum` и `JsonSchemaValueObject::jsonSchema()`, выносит вложенные DTO в корневой `$defs` (MCP 2020-12) и `components/schemas` (OpenAPI 3.1), кодирует nullable как `type: ["string", "null"]` или `oneOf` (без устаревшего `nullable: true`), аварийно прерывает сборку при встрече типа `float` и генерирует статические замыкания `Closure(\stdClass): object $inputHydrator` и `Closure(object): array $outputNormalizer`.
- **`tools/bin/ops-compile`** (обёртка `php artisan ops:export-contracts`) сортирует операции лексикографически и детерминированно генерирует **4 артефакта на каждую клетку**:
  1. `apps/<cell>/bootstrap/cache/operations.php` (`OperationDefinition[]` в OPcache SHM, 0 runtime Reflection);
  2. `contracts/<cell>/openapi.yaml` (OpenAPI 3.1.0, диалект 2020-12);
  3. `contracts/<cell>/wire.json`;
  4. `contracts/<cell>/mcp-tools.json` (подписанный `jcs-sha256-v1:<64hex>` по `mcp-tool-descriptor.v2.schema.json`).
- **CI-гейт `McpOperationParityTest`** блокирует PR при: (1) ненулевом `git diff` после `tools/bin/ops-compile --verify`; (2) невалидности против `mcp-tool-descriptor.v2.schema.json` или несовпадении `jcs-sha256-v1:`; (3) отсутствии живого `OperationHandler`; (4) ручной регистрации контроллера в `routes/*.php` в обход `OperationRouter`; (5) добавлении мутирующей MCP-операции или понижении `ConfirmationPolicy` без метки `sec-mcp-approved`. Утилита полностью заменяет `FlexChassis\Kernel\Ports\McpToolPort`, локальный `McpPollApproval` и все 6 статических читателей `*McpToolContributor`.

### 4.3. Тройной эшелон защиты границ W9/S11 и запрета float (`RecursiveBoundarySchemaValidator` + `StrictJsonLexicalGuard`)
1. **Мета-схема `contracts/_shared/mcp-tool-descriptor.v2.schema.json` (Draft 2020-12):**
   - 25 обязательных полей дескриптора (`schema_version: 2`, `operation_id`, `name`, `wire_name`, `module`, `owner_cell`, `wire_route`, `title`, `description`, `annotations: {read_only, destructive, idempotent, open_world}`, `risk_class`, `requires_confirmation`, `confirmation_ttl_seconds`, `idempotency_required`, `pinned`, `deferred`, `cache_scope`, `tariff_slot`, `requires_app_seat`, `tariff_feature`, `required_permissions` с запретом `^ai\.`, `pii_redaction_mode`, `input_schema`, `output_schema`, `contract_hash`).
   - Рекурсивные узлы `#/$defs/ZeroFloatNode` и `#/$defs/BoundaryFreeNode` (через локальные `#/$defs/...` без сетевых `$ref`, без `definitions`/`$recursiveRef`/`$dynamicRef`), требующие `additionalProperties: false` на всех уровнях объектов (единственное исключение — карта кастомных полей с `propertyNames.pattern == "^cf_[a-z0-9_]{1,60}$"`).
2. **`RecursiveBoundarySchemaValidator` (build-time + boot-time):**
   - Обходит граф схемы до `MAX_SCHEMA_DEPTH = 12` с детекцией циклов `$ref` и блокировкой внешних `$ref` (SSRF guard).
   - Разрешает только типы `['object', 'array', 'string', 'integer', 'boolean', 'null']` (тип `'number'` и `is_float` в `const`/`default`/`enum` запрещены).
   - Рекурсивно запрещает во всех `properties`, `required`, `dependentSchemas`, `items`, `prefixItems`, `oneOf`/`anyOf`/`allOf`, `$defs` список граничных ключей:
     `['tenant_id', 'account_id', 'company_id', 'actor_id', 'active_role_id', 'scope', 'grants', 'host_scope_hash', 'policy_epoch', 'incarnation']` *(при синтезе с #1/#2 обязательно расширить список ключом `'actor_user_id'`)*.
3. **`JcsContractHasher` (RFC 8785):** канонизирует дескриптор без `contract_hash` с сортировкой ключей по кодовым единицам `UTF-16BE`, запрещает `float`, вычисляет `'jcs-sha256-v1:' . ($canonical |> hash('sha256', ?))` (PHP 8.6 pipe + PFA).
4. **`StrictJsonLexicalGuard` (runtime Tx0 побайтовый сканер ДО `json_decode`):**
   - За 1 линейный проход O(N) до глубины `maxDepth = 16` блокирует: любые дробные и экспоненциальные числа (`19.99`, `19.0`, `1e2` → `FLOAT_OR_EXPONENT_FORBIDDEN`), переполнение `int64`, дубликаты ключей в объектах (включая Unicode-экранированные `"comp\u0061ny_id"` → `DUPLICATE_JSON_KEY`) и все boundary-ключи для канала MCP (`BOUNDARY_KEY_FORBIDDEN`).

### 4.4. Семистадийный конвейер `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`, целевой p95 SLO 18–30 мс)
1. **Stage 1 — Transport Adapter (Tx0):** Fail-closed извлечение `ScopeContext` (`actor_type = human_direct` через Session/Passkey + Laravel 13 `PreventRequestForgery` Origin/CSRF либо `actor_type = ai_agent` через подпись Wire / `McpScopeAuthenticator`) **до** чтения аргументов. Извлечение `\Time\Duration $deadlineBudget`, `IdempotencyKey`, W3C `traceparent`/`tracestate` (из HTTP заголовков или `params._meta.traceparent`). Проверка `expectedContractHash` против `contractHash` и `acceptedPreviousHashes` (иначе `409 CONTRACT_HASH_MISMATCH`).
2. **Stage 2 — Lexical Guard, Schema Validation & Hydration (Tx0):** `StrictJsonLexicalGuard::assertCleanJson()`, проверка отсутствия коллизий `routeParams`/`queryParams` с JSON body, валидация `Opis\JsonSchema\CompliantValidator` (форматы `uuid-v7`, `decimal-money`), сборка `InputDTO` через `$inputHydrator`.
3. **Stage 3 — Entitlement & Per-User AppSeat Gate (Tx0):** `TariffGatePort` проверяет тариф аккаунта (`tariffSlot`, `tariffFeature`) и при `requiresAppSeat === true` — персональное назначенное место `AppSeat` для `(account_id, actor, slot)`.
4. **Stage 4 — Authorization (`AzGuard`) & Rate Limit Gate (Tx0):** проверка всех `requiredPermissions` строго у единственной активной роли `active_role_id` в L2-скоупе (любые гранты `ai.*` отвергаются); дифференцированный `OperationRateLimiter` по `(tenant_id, actor_id, risk_class, channel)`.
5. **Stage 5 — Idempotency (`at1:`) & Stateless 2-Phase HITL `ConfirmationGate` (Tx0):**
   - Для мутаций вычисляется ключ `at1:` от JCS `{tenant_id, company_id, actor_id, active_role_id, operation_id, contract_hash, input_jcs}` с дедупликацией 24 ч в `IdempotencyCoordinator`.
   - Если требуется HITL (`Required` для `ai_agent` или `AlwaysTwoPhase` для всех) и нет `ConfirmationProof`: вызывается read-only `buildConfirmationPreview()`, выпускается `confirmation_token` через `ConfirmationService` и воркер PHP-FPM мгновенно освобождается со статусом `CONFIRMATION_REQUIRED` (0 блокировки воркеров на время ожидания клика человека!).
   - На фазе 2 (`commit`): верифицируется подпись `ConfirmationProof`, TTL, совпадение `payloadJcsHash` и `contractHash`, атомарно гасится токен (`pending -> consumed`) и повторно проверяются целевые доменные `requiredPermissions` у апрувера в его `approverActiveRoleId` (без `ai.*`; при `AlwaysTwoPhase` также `approverActorId !== actorId`).
6. **Stage 6 — Domain Execution (Tx1):** открытие `TenantTransactionPort` (`READ ONLY` для `RiskClass::Read`, `READ WRITE` для мутаций), `SET LOCAL` RLS GUCs + `SET LOCAL statement_timeout` (`clamp($remainingMs, 100, 14_500)`), вызов `Handler::handle($scope, $input)` с проверкой OCC `expected_version`, запись событий и аудита (`actor` + `approver`) в Outbox и фиксация `at1:`. **0 внешнего I/O внутри Tx1.**
7. **Stage 7 — Output Projection, PII Redaction & Error Normalization (Tx0 post-commit):** `$outputNormalizer`, фильтрация недоступных полей по FLS, маскировка `PiiRedactor` (`mask_152fz` для MCP/AI), проверка `outputSchema`, нормализация ошибок в RFC 9457 / `WireError` / MCP `CallToolResult(isError: true)`.

### 4.5. Федеративный `McpHub` (`apps/ai`), покрытие 293 тулов и совместимость версий MCP
- **Федеративная агрегация без кросс-клеточных PHP-импортов:** `apps/ai` (`knowkit/mcp-bridge` `StatelessMcpServer`) монтирует read-only манифесты `contracts/<cell>/mcp-tools.json` в OPcache `CanonicalToolRegistry`, фильтрует каталог под `ScopeContext` (`Tariff + AppSeat + AzGuard active_role_id`) в `McpToolCatalogLayer` и публикует `/mcp` и `/mcp/readonly`.
- **Progressive Discovery (экономия >90% стартовых токенов):** вместо выдачи всех 293 дескрипторов (~95K токенов) выдаются 16 базовых `pinned: true` тулов + 3 мета-тула (`flex.discover_tools`, `flex.describe_tool`, `flex.invoke_tool` — ~4.2K токенов) + поддержка `deferred: true` (`defer_loading`) и курсорной пагинации `nextCursor` (по 50 тулов). Маршрутизация вызовов в соседние клетки идёт через `WireMcpDispatcher` (вычитает 150 мс резерва из дедлайна, проверяет `contract_hash`).
- **Покрытие 100% доменов (293 тула в 23 модулях/вертикалях):** 141 `Read` + 76 `Mutate Auto` (черновики, внутренние задачи, безопасные предложения `vaulter-ai` `office.propose_*_patch`) + 76 `Mutate HITL` (переходы стадий, внешние отправки клиентам, права, настройки, назначение `AppSeat`, списание/проводки). Строгие красные линии: 0 мутирующих тулов в WORM `Audit`, запрет `merge_records` без HITL, запрет base64-инлайнинга бинарных файлов (только `resource_link`), запрет само-эскалации прав.
- **5 правил MCP Ergonomics:** (1) `clamp($limit, 1, 25)` + потолок ответа `24 KiB` + HMAC-SHA256 `next_cursor` `{ts, id, filter_jcs_hash}`; (2) компактные проекции в списках; (3) выгрузки >25 строк только через асинхронный `files.create_export_job` с HITL; (4) `Read` строго в `READ ONLY` TX, все мутации с `at1:` + OCC; (5) промпт-инженерные `description` с явными антикейсами.
- **Матрица совместимости ревизий MCP (`2025-11-25` ↔ `2026-03-26` ↔ `2026-07-28`):**
  - `2025-11-25`: JSON Schema Draft 2020-12 по умолчанию, корневой `"type": "object"` + `"additionalProperties": false` для `inputSchema` и `outputSchema`, двойная отдача результата в `structuredContent` + сериализованный JSON в `TextContent`, ошибки валидации и домена через `isError: true`.
  - `2026-03-26` (целевой stateless-профиль `knowkit/mcp-bridge`): явные `ToolAnnotations` (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`), `resource_link` URI (`flex://{cell}/{entity}/{id}`), отсутствие in-memory сессий в воркерах PHP-FPM.
  - `2026-07-28` (финальный stateless-релиз): работа без `initialize` и без `Mcp-Session-Id`, маршрутизация заголовков `Mcp-Method` / `Mcp-Name` без Base64 (благодаря ASCII-именам тулов, SEP-2243), сквозная трассировка `params._meta.traceparent` (SEP-414), кеширование `tools/list` через `{"ttlMs": 60000, "cacheScope": "private"}` в лексикографическом порядке (SEP-2549) и поток `subscriptions/listen` (`toolsListChanged`) при смене `policy_epoch` в Redis.

---

## 5. CONFLICTS & OPEN DECISIONS (Противоречия между отчётами #1, #2 и #3)

Ниже сведены все 14 выявленных архитектурных конфликтов между тремя отчётами, которые необходимо утвердить единым решением при компиляции целевой спецификации:

1. **Имя, неймспейс и границы пакета Core SDK (`packages/sdk` vs `packages/core-sdk` vs S17):**
   - **Конфликт:** #1 вводит stateless zero-I/O пакет `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\`), строго соблюдая S17. #2 вообще не вводит SDK-пакет в `packages/`. #3 вводит `packages/core-sdk` с неймспейсом `FlexChassis\CoreSdk\Operations\`, помещая туда одновременно и декларативные атрибуты/DTO, и рантайм-конвейер `OperationPipeline`, и продуктовый `enum CellId` (`central|crm|files|messenger|feed|ai`) + `cf_*` правила — что **нарушает инвариант S17** (запрет продуктовых литералов в `FlexChassis\`) и тянет инфраструктурные зависимости в слой атрибутов.
   - **Рекомендуемое решение:** разделить ответственность по кольцам #1: все декларативные контракты, манифесты (`ModuleManifest`), атрибуты операций (`#[Operation]`, `#[Expose*]`) и чистые `JsonSchemaValueObject` разместить в без-I/O `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\`), а рантайм-движок `OperationPipeline`, `SchemaCompiler`, `StrictJsonLexicalGuard` и `ManifestCompiler` — в `packages/runtime` (`FlexChassis\Runtime\Operations\`).

2. **Корневой PHP-неймспейс модулей и клеток (`FlexCrm\<Cell>\<Module>\` vs `FlexCrm\Modules\<Module>\`):**
   - **Конфликт:** #1 зашивает имя клетки в неймспейс модуля (`FlexCrm\Crm\Tasks\`) и приложения (`FlexCrm\App\Crm\`). #2 и #3 используют cell-agnostic неймспейс `FlexCrm\Modules\<Module>\` (`FlexCrm\Verticals\<Vertical>\`) и `App\` внутри клетки.
   - **Рекомендуемое решение:** принять стандарт **#2 (`FlexCrm\Modules\<Module>\` + `FlexCrm\Verticals\<Vertical>\` + `App\`)** — он уже используется во всех 20 модулях репозитория и позволяет переносить модуль в выделенную клетку через `git mv` без переписывания `namespace`/`use`.

3. **Конвенция имён Composer-пакетов (`cell-*` vs `app-*`, `<cell>-<mod>` vs `mod-<slug>`):**
   - **Конфликт:** #1 именует клетки `flexcrm/cell-crm` и модули `flexcrm/crm-tasks` / `flexcrm/crm-core`. #2 (`NL-COMP-002`) требует `flexcrm/app-crm`, `flexcrm/mod-sales`, `flexcrm/mod-tasks`, `flexcrm/vertical-construction`.
   - **Рекомендуемое решение:** принять стандарт **#2 (`flexcrm/app-<cell>`, `flexcrm/mod-<slug>`, `flexcrm/vertical-<slug>`)** — он не привязывает имя пакета модуля к текущей клетке и исключает любые коллизии.

4. **Переименование доменных модулей и выделение 5 Core Platform модулей:**
   - **Конфликт:** #1 сохраняет старые имена (`Crm`, `OrgStructure`, `DynamicProcesses`, `TenantCommerce`, `OfficeCollab`, `GlobalIdentity`) и выделяет новые модули `modules/crm/{Settings,SavedViews,EntityDirectory,SmartProcesses,VerticalHost}`. #2 переименовывает `Crm → Sales`, `OrgStructure → Organization`, `DynamicProcesses → SmartProcesses + Workflows`, `TenantCommerce → Commerce`, `OfficeCollab → Collab`, `GlobalIdentity → Identity`, `SaasBilling → Billing`, но не учитывает выделение `Settings`, `SavedViews` и `EntityDirectory`. #3 использует `Sales` в коде, но `Hotel` вместо `Hospitality` в вертикалях.
   - **Рекомендуемое решение:** объединить оба решения — применить чистые имена модулей из **#2** (`Sales`, `Organization`, `Workflows`, `Commerce`, `Collab`, `Identity`, `Billing`, `Hospitality`) **плюс** выделить платформенные модули из **#1** (`Settings`, `SavedViews`, `EntityDirectory`, `SmartProcesses`, `VerticalHost`) с добавлением их слагов (`settings`, `views`, `entities`) в закрытый реестр `domain_slug`.

5. **Суффиксы PHP-интерфейсов (`*Port` / `*Interface` vs чистые ролевые контракты):**
   - **Конфликт:** #1 требует суффикс `*Interface` в модулях (`DealRepositoryInterface`, `*GatewayInterface`) и `*Port` в `kernel` (`TariffGatePort`, `TenantTransactionPort`). #3 использует `*Port` везде (`DealRepositoryPort`, `PipelineStageReaderPort`). #2 (`NL-PHP-006`) **жёстко запрещает** суффиксы `Port` и `Interface` в модулях (`DealRepository`, `EgressGateway`, `TariffGate`).
   - **Открытое решение для фиксации:** либо (А) распространить запрет `NL-PHP-006` на все модули (`DealRepository`, `EgressGateway`), оставив `*Port` только в низкоуровневом `FlexChassis\Kernel\*` для обратной совместимости с 56 карточками, либо (Б) убрать `*Port` и в шасси через `@deprecated` алиасы. Нельзя оставлять смесь `DealRepository` vs `DealRepositoryInterface` vs `DealRepositoryPort`.

6. **Архетипы и структура `Application/` и `Presentation/` (`*Action`/`*Query` vs `*CommandHandler` vs `*Operation`):**
   - **Конфликт:** #1 строит вертикальные слайсы `Application/<Slice>/<Command|Query>Handler` + тонкие контроллеры в `Presentation/`. #2 (`NL-PHP-004/005`) требует стереотипные папки `Application/{Actions,Queries,Dtos,Ports,...}/`, классы `*Action`/`*Query` с `execute()`, запрещает суффикс `*Handler` и требует отдельные классы `MoveDealStageController`, `MoveDealStageWireEndpoint`, `MoveDealStageMcpTool` в `Presentation/`. #3 помещает `MoveDealStageOperation implements OperationHandler` (`handle()`) с транспортными атрибутами `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` прямо в `Application/Operations/MoveDealStage/`, полностью упраздняя ручные контроллеры и `*McpTool` в `Presentation/`!
   - **Рекомендуемое решение:** для 95% стандартных операций принять zero-boilerplate модель **#3** (1 операция с `Input`/`Output` DTO генерирует REST + Wire + MCP через `OperationRouter` без троекратного дублирования классов в `Presentation/`), оставив `Presentation/{Http,Broadcast,Wire}/` только для нестандартных потоковых протоколов (TUS upload, Yjs/Hocuspocus, Reverb `ChannelAuthorizer`), и унифицировать суффикс/метод класса операции между #2 и #3 (`*Action`/`*Query` или `*Operation`).

7. **Источник истины операций: `ModuleManifest::operations()` (пути к JSON) vs атрибуты `#[Operation]` + `ops-compile`:**
   - **Конфликт:** в #1 `OperationContributor::operations()` вручную перечисляет `OperationDescriptor` со строковыми путями `inputSchemaPath`/`outputSchemaPath`. В #3 схемы компилируются автоматически из `InputDTO`/`OutputDTO` утилитой `ops-compile`.
   - **Рекомендуемое решение:** в `ModuleManifest` / `OperationContributor` регистрировать только `list<class-string<OperationHandler>>`, а `ManifestCompiler` объединить с `ops-compile` в единый build-time компилятор метаданных и JSON Schema 2020-12.

8. **Детали контракта `DomainProblem` (RFC 9457):**
   - **Конфликт:**
     - Namespace: `FlexChassis\Kernel\Problem\DomainProblem` (#1) vs `FlexChassis\Kernel\Problems\DomainProblem` (#2).
     - Конструктор: `ProblemCategory $category` без HTTP-кода (#1) vs `int $httpStatus` (#2).
     - Base URI: `https://problems.flexcrm.io/` (#1) vs `https://errors.flexcrm.io/<kebab-domain>/<kebab-reason>` (#2).
     - Грамматика `error_code`: 3 сегмента `<cell>.<module>.<reason>` (`crm.core.*`, #1) vs 2 сегмента `<domain_slug>.<snake_reason>` (`sales.deal_not_found`, #2).
     - Поля расширений JSON: `trace_id` + `invalid_params: [{pointer, code, reason}]` (#1) vs `correlation_id` + `validation_errors: [{pointer, detail}]` (#2) vs `errors` (#3).
   - **Рекомендуемое решение:** взять сигнатуру PHP-класса с `ProblemCategory` из **#1** (не тащит HTTP в `Domain`), а сериализацию и 2-сегментный `error_code` `<domain_slug>.<snake_reason>` стандартизировать единообразно по **#2/#1** в одном файле `contracts/_shared/problem-details.schema.json`.

9. **Схемы PostgreSQL 19 для Core Platform и префикс `sys_`:**
   - **Конфликт:** #1 вводит сборную схему `crm_platform` (`crm_platform.saved_views`, `crm_platform.org_settings`, `crm_platform.entity_links`), `crm_smart`, `crm_workflows` и локальные таблицы `<cell_schema>.sys_wakeups`. #2 (`NL-PG-008`) запрещает `crm_*` и `sys_*` префиксы и требует чистые доменные схемы `sales`, `org`, `tasks` (`tasks.wakeups`), `smart_process`, `workflows`. Также `EntityRef` в #1 назван `type`/`id`, а колонки БД в #2 — `subject_type`/`subject_id`.
   - **Рекомендуемое решение:** использовать чистые имена схем без `crm_` и без `sys_` по стандарту **#2** (`platform` или `settings`/`views`/`entities`, `smart_process`, `workflows`, `<cell>.wakeups`) и синхронизировать `EntityRef` со столбцами `subject_type` (`<module_slug>.<singular_entity>`) / `subject_id`.

10. **Префикс PostgreSQL GUC-переменных (`flexcrm.*` vs `app.*`):**
    - **Конфликт:** #2 (`NL-PG-010`) жёстко фиксирует `flexcrm.<concept>` (`flexcrm.account_id`, `flexcrm.actor_user_id`, `flexcrm.active_company_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`). #3 в `OperationPipeline` пишет `SET LOCAL app.tenant_id`, `app.company_id`, `app.actor_id`, `app.active_role_id`.
    - **Рекомендуемое решение:** строго `flexcrm.*` во всех миграциях RLS и в `PgTenantTransactionPort` (отказаться от `app.*` из #3).

11. **Формат имени MCP-инструментов (`sales_move_deal_stage` vs `sales.move_deal_stage`) и устаревшие префиксы в матрице #3:**
    - **Конфликт:** #2 доказывает, что Claude Messages API отклоняет любые `name` с точкой `.` ошибкой HTTP 400, поэтому `name` в MCP обязан быть `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`sales_move_deal_stage`, `<= 64` симв. без точек). В #3 `mcp-tool-descriptor.v2.schema.json` требует точку в `name` (`maxLength: 128`), хранит underscore-имя отдельно в `wire_name`, а в таблице 293 тулов использует запрещённые стандартом #2 криптичные/устаревшие префиксы `comms.*`, `soc.*`, `notify.*`, `crm.*` и `hotel.*`.
    - **Рекомендуемое решение:** привести `mcp-tool-descriptor.v2.schema.json` и матрицу 293 тулов #3 к стандарту **#2**: каноническое MCP-имя `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain_slug>_<verb>_<noun>`) с заменой `comms_ → messenger_`, `soc_ → feed_`, `notify_ → notifications_`, `crm_ → sales_`, `hotel_ → hospitality_` и `flex_ → mcp_` (или добавлением `flex` в резерв мета-тулов).

12. **HTTP-заголовки и URL-маршрутизация межклеточного Wire RPC (`FlexCrm-*` vs `X-Flex-Wire-*`, per-op URL vs `/operations/invoke`):**
    - **Конфликт:** #2 по RFC 6648 запрещает `X-` (`NL-WIRE-014`: строго `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Trace-Id` + стандартный W3C `traceparent`) и задаёт пооперационные маршруты `POST /internal/v1/<module>/<resource>/<action>`. #3 вводит заголовки **с запрещённым `X-`** (`X-Flex-Wire-Caller-Cell`, `X-Flex-Wire-Signature`, `X-Flex-Wire-Deadline-Ms`, `X-Flex-Wire-Contract-Hash`) и единый роут `POST /internal/v1/<cell>/operations/invoke` (а в REST пишет `/deals/{dealId}/stage` вместо `/deals/{dealId}/move-stage`).
    - **Рекомендуемое решение:** категорически убрать `X-Flex-Wire-*` в пользу существующего семейства `FlexCrm-*` без `X-` (добавив `FlexCrm-Contract-Hash` и `FlexCrm-Caller-Cell`), в REST использовать глагольный сегмент `/move-stage` по #2, и зафиксировать единый стандарт Wire-роутинга (либо единый `/internal/v1/<cell>/operations/invoke` с `FlexCrm-Operation-Id`, либо пооперационные пути `/internal/v1/<module>/<resource>/<action>`, но не оба одновременно).

13. **Грамматика тарифных слотов и фич (`NL-KEY-012` vs #1 и #3):**
    - **Конфликт:** #2 фиксирует закрытую грамматику слотов `(plan|app|addon|pack):<slug>` и 3-сегментных фич `<domain_slug>.<item>.(enabled|limit|days)`. #3 использует `core`, `plan`, `base:plan`, `addon` (без `:slug`), а #1 использует `vertical.construction.seats` (без терминала `.limit`).
    - **Рекомендуемое решение:** выровнять `RequiresEntitlement` и `mcp-tool-descriptor.v2.schema.json` под грамматику **#2** (напр. `slot: 'plan:base'` или отдельный флаг `tariff_tier: 'core_free'`, квота мест `construction.seats.limit`, слот вертикали `app:construction`).

14. **Расхождение имени поля субъекта в boundary-защите (`actor_id` vs `actor_user_id`):**
    - **Конфликт:** #1 и #2 используют `actor_user_id` (`$actorUserId`, `flexcrm.actor_user_id`), тогда как #3 в `ScopeContext` и `RecursiveBoundarySchemaValidator::FORBIDDEN_BOUNDARY_KEYS` блокирует только `actor_id` (пропуская `actor_user_id` и `active_company_id`!).
    - **Рекомендуемое решение:** унифицировать имя поля в `ScopeContext`, а в `FORBIDDEN_BOUNDARY_KEYS` и `mcp-tool-descriptor.v2.schema.json` заблокировать **объединение обоих списков**: `tenant_id`, `account_id`, `company_id`, `active_company_id`, `actor_id`, `actor_user_id`, `actor_type`, `active_role_id`, `scope`, `grants`, `host_scope_hash`, `policy_epoch`, `incarnation`.
