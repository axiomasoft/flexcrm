# 04. Плагинная ролевая система, Модульные тарифы (Per-Seat), Калькулятор и Отраслевая платформа + iFina (`plan-new/04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md`)

> **Статус:** Канонический корневой документ Wave 2 · **100% соответствие конституции [`plan-new/DECISIONS.md`](DECISIONS.md)** (`ADR-N01..N04`, `ADR-N07..N09`, `ADR-N16..N24`, `ADR-N31`, `ADR-N34`, `ADR-N35`; закрытие конфликтов `CF-01..CF-12`, `CF-19`, `CF-22`).
> **Инварианты:** `S00–S18`, `S21` (0 вендорных миграций), **0 `float`** в деньгах/количествах, **0 runtime DDL**, **0 cross-schema FK**, строго префикс GUC **`flexcrm.*`**, строго **4 раздельные `InitPlan` RLS-политики** на таблицу, строго **`FlexCrm-*`** Wire-заголовки без `X-`, строго MCP-имена **`^(?!mcp__)[a-z][a-z0-9_]{2,63}$`** без точек.

---

## Оглавление

1. [Плагинная система прав доступа как ключевая фишка FlexCRM](#1-плагинная-система-прав-доступа-как-ключевая-фишка-flexcrm)
2. [Двухплоскостная модульная тарификация и Per-Seat лицензирование](#2-двухплоскостная-модульная-тарификация-и-per-seat-лицензирование)
3. [Точный математический дизайн `TariffPriceCalculator` и оркестрация биллинга](#3-точный-математический-дизайн-tariffpricecalculator-и-оркестрация-биллинга)
4. [Трёхуровневая расширяемость `VerticalHost SDK` и бесшовное встраивание `iFina` (`aifina`)](#4-трёхуровневая-расширяемость-verticalhost-sdk-и-бесшовное-встраивание-ifina-aifina)
5. [Сводная матрица верификации, инвариантов и закрытых дефектов `HEAD`](#5-сводная-матрица-верификации-инвариантов-и-закрытых-дефектов-head)

---

## 1. Плагинная система прав доступа как ключевая фишка FlexCRM

Модель доступа FlexCRM строится как **декларативный плагинный конвейер** поверх реального движка `axiomasoft/azguard` (`.private-vendor/azguard`), полностью избавленный от монолитных каталогов ролей и захардкоженных проверок `'company_owner'` / `'company_admin'`. Любой доменный модуль (`modules/<cell>/<Module>`) и любая вертикаль (`modules/verticals/<Vertical>`) подключает собственные права, области видимости, поля FLS и пресеты ролей через чистый без-I/O контракт **`FlexCrm\Sdk\Access\PermissionCatalogContributor`**, не меняя ни одной строки кода ядра `Access`.

### 1.1. Семиконтурная формула эффективного доступа (`Tx0 -> Tx1`)

Каждый запрос (REST, Wire RPC, MCP-инструмент, UI Placement, Realtime-подписка) проходит fail-closed пересечение семи независимых контуров:

$$\text{EffectiveAccess} = \text{Identity} \cap \text{AccountTariff} \cap \text{UserAppSeat} \cap \text{OrgMembership} \cap \text{SingleActiveRole} \cap \text{ResourceACL} \cap \text{FLS}$$

Согласно правилу **S04** (никакого внешнего I/O и криптографических резолюций внутри открытой транзакции БД), вычисление жёстко делится на фазы **`Tx0`** (вне транзакции БД; вызов при открытой транзакции немедленно бросает `AuthorityInOpenTransactionException`) и **`Tx1`** (внутри транзакции `acc_<hex>` с привязкой к эпохам и `FORCE RLS`):

```mermaid
flowchart LR
    subgraph Tx0["Фаза Tx0 (вне транзакции БД — fail-closed)"]
        S1["1. Identity Proof<br/>Ed25519 / PAT / Session<br/>rev_epoch"] --> S2["2. Account Tariff<br/>Ed25519 Snapshot v2<br/>policy_epoch"]
        S2 --> S3["3. User AppSeat Gate<br/>custody_proof + ordinal<br/>app_seat_epoch<br/>exemptsSuperAdmin=false"]
        S3 --> S4["4. Org Membership<br/>company_id + ltree<br/>visible_company_ids"]
        S4 --> S5["5. Single Active Role<br/>|active_roles| = 1<br/>role_epoch"]
        S5 --> S6["6. AzGuard Evaluation<br/>GrantCondition + Restriction<br/>Scope + Stage + ABAC"]
    end

    subgraph Tx1["Фаза Tx1 (PG 19 acc_<hex> — атомарный забор)"]
        T1["SET LOCAL flexcrm.*<br/>account_id, active_company_id,<br/>visible_company_ids, actor_user_id,<br/>active_role_id, org_scope_ltree,<br/>licensed_slots, read/write_verticals"] --> T2["SELECT * FROM<br/>access.verify_epoch_fence_v1(...)<br/>(8 аргументов, 4 эпохи)"]
        T2 --> T3["7. LeakproofQueryCompiler<br/>+ FORCE RLS (4 политики InitPlan)<br/>+ FieldPolicyEnforcer (4-контурный FLS)"]
    end

    S6 --> T1
```

| Контур | Фаза | Источник истины / Забор | Отказ (`DomainProblem` — RFC 9457 / Wire / MCP) |
|---|---|---|---|
| **1. Identity** | `Tx0` | Ed25519 Assertion / PAT / Session + `rev_epoch` | `401` · `identity.revoked` · `urn:flexcrm:error:identity:revoked` |
| **2. AccountTariff** | `Tx0` | Ed25519 `EntitlementSnapshot v2` (`billing_state`, `slots`, `features`, `policy_epoch`) | `403` · `entitlements.tariff_slot_required` · `urn:flexcrm:error:entitlements:tariff-slot-required` |
| **3. UserAppSeat** | `Tx0` | `access.acc_app_seat_assignments` + `custody_proof` + `app_seat_epoch` (**без обхода для владельца**) | `403` · `entitlements.app_seat_required` (с метаданными `slot_key`, `used_seats`, `purchased_seats`, `can_manage_seats`) |
| **4. OrgMembership** | `Tx0` | Активное членство в `company_id`, расчёт `visible_company_ids` и `org_scope_ltree` | `403` · `organization.company_membership_required` |
| **5. SingleActiveRole** | `Tx0` | Единственная `active_role_id` в `access.acc_active_role_sessions` на `role_epoch` | `403` · `access.active_role_seat_revoked` / `access.active_role_not_bound` |
| **6. ResourceACL** | `Tx0`/`Tx1` | `AzGuard` (`GrantCondition` + `Restriction` + `ResourceScopeResolver`) + `access.acc_entity_shares` | `403` · `access.permission_denied` (или `404` при анти-оракуле существования) |
| **7. FLS & RLS** | `Tx1` | `access.verify_epoch_fence_v1` + `LeakproofQueryCompiler` + 4-политичный `FORCE RLS` + `FieldPolicyEnforcer` | `403` · `access.fls_field_write_denied` / `access.fls_oracle_blocked` / `409` `access.epoch_fence_stale` |

---

### 1.2. Интеграция с реальными SPI `AzGuard\*` (`.private-vendor/azguard`)

Модуль `modules/crm/Access` (`FlexCrm\Modules\Access\`) опирается исключительно на подтверждённые живые интерфейсы из `axiomasoft/azguard` и `axiomasoft/azguard-scopes` без модификации вендорного кода и без загрузки вендорных миграций (**S21**):

| Реальный вендорный SPI (`AzGuard\*`) | Реализация в `modules/crm/Access` | Роль в 7-контурном конвейере |
|---|---|---|
| `AzGuard\Contracts\Sources\ProvidesPermissions` | `CompiledPermissionCatalogSource` | Подключает AOT-скомпилированный `bootstrap/cache/access_catalog.php`, собранный из всех `PermissionCatalogContributor` |
| `AzGuard\Contracts\Sources\DynamicRoleSource` | `DatabaseDynamicRoleSource` | Загружает пользовательские динамические роли аккаунта из `access.acc_roles` без деплоя и без `SystemRoleCatalogDefinition` |
| `AzGuard\Contracts\Sources\ProvidesRoles` / `ProvidesRoleGrants` / `ProvidesGrants` | `TenantRoleAndGrantSource` | Отдаёт гранты ролей и точечные ресурсные гранты, фильтруя по `account_id` и текущему `company_id` |
| `AzGuard\Contracts\Authorization\GrantCondition` | `ActiveRoleGrantCondition` | Отсекает любые гранты ролей, у которых `role_id !== $ctx->activeRoleId` — гарантирует инвариант `|active_roles| = 1` на уровне ядра AzGuard |
| `AzGuard\Contracts\Authorization\Restriction` | `TariffEntitlementRestriction` и `AppSeatEntitlementRestriction` | Встраивает проверку `EntitlementSnapshot v2` и `UserAppSeat` как непреодолимое ограничение (`Restriction`), не поддающееся снятию атрибутом `#[SuperAdmin]` |
| `AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition` + `QueryableAssignmentScopeEvaluator` | `OrgLtreeAssignmentScopeEvaluator` | Вычисляет привязку пользовательской роли к узлу оргструктуры (`company_id`, `org_scope_ltree` отдела/филиала/поддерева) и генерирует SQL-предикаты для фильтрации списков |
| `AzGuard\Contracts\Scopes\ResourceScopeResolver` | `EntityResourceScopeResolver` | Разрешает привязку роли или гранта к конкретному ресурсу (`EntityRef`, напр., `construction.site:<uuid>`, `projects.project:<uuid>`, `sales.pipeline:<uuid>`) |
| `AzGuard\Contracts\Sources\FencesReads` | `EpochFenceReadGuard` | Интегрирует проверку 4 эпох (`rev_epoch`, `policy_epoch`, `role_epoch`, `app_seat_epoch`) через `access.verify_epoch_fence_v1` перед авторитетным чтением |
| `AzGuard\Contracts\Sources\FiltersQueries` + `AzGuard\Contracts\Authorization\FiltersAccessQueries` | `AccessScopeQueryFilter` | Подключает `LeakproofQueryCompiler` для трансляции `DataScope` + `ResourceScope` в leakproof SQL-предикаты |
| `AzGuard\Contracts\CacheKeySaltProvider` | `FourEpochCacheKeySaltProvider` | Включает `account_id:company_id:active_role_id:rev_epoch:policy_epoch:role_epoch:app_seat_epoch` в соль кэша AzGuard для мгновенной инвалидации без scan/del |
| `AzGuard\Contracts\Storage\TransactionContextInitializer` | `FlexCrmGucTransactionInitializer` | Инициализирует `SET LOCAL flexcrm.*` при открытии транзакции хранилища AzGuard |
| `AzGuard\Contracts\Authorization\BeforeHook` / `AfterHook` | `Tx0GuardBeforeHook` / `ExplainTraceAfterHook` | `BeforeHook` гарантирует отсутствие открытой транзакции в `Tx0` (S04); `AfterHook` собирает структурированную трассу для `access_explain_decision` |
| `AzGuard\Contracts\Changes\GrantManager` / `PermissionManager` / `ChangeParticipant` | `AntiEscalationChangeParticipant` | Перехватывает все мутации ролей и грантов, применяя poset-проверку `AntiEscalationPolicyGuard` и запрет правки собственной `active_role_id` |
| `AzGuard\Contracts\Subjects\AzGuardSubject` / `SubjectResolver` | `FlexCrmActorSubject` / `ActorSubjectResolver` | Адаптирует `SecurityActor` к субъекту AzGuard с разделением штатных сотрудников и внешних участников (`per_seat_standalone`) |

> **Запрет на `#[SuperAdmin]` bypass:** в FlexCRM атрибут `AzGuard\Roles\Attributes\SuperAdmin` **не используется** ни для одной роли. Владелец аккаунта — это обычная роль с архетипом `SystemRoleArchetype::AccountOwner` и полным набором системных capability (`org.account.manage_ownership`, `org.seats.manage`, `entitlements.apps.manage`, `access.roles.manage`), но проходящая через `AppSeatEntitlementRestriction` наравне со всеми.

---

### 1.3. Плагинный каталог прав (`PermissionCatalogContributor`) и AOT-компиляция

Монолитный класс `SystemRoleCatalogDefinition` (включая захардкоженный `CnsSubcontractorViewer` и enum `SystemRoleCode`) **полностью упраздняется** (`ADR-N17`). Вместо него каждый модуль и каждая вертикаль реализуют чистый без-I/O контракт в Ring 1 (`packages/sdk`, PSR-4 `FlexCrm\Sdk\Access\*`):

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

/**
 * Частично упорядоченное множество (poset) областей видимости данных.
 * КРИТИЧНО: Department и Coassignee НЕСРАВНИМЫ (ni Department >= Coassignee, ni Coassignee >= Department).
 */
enum DataScope: string
{
    case None = 'none';
    case Own = 'own';
    case Coassignee = 'coassignee';
    case Department = 'department';
    case DepartmentTree = 'department_tree';
    case Company = 'company';
    case HoldingSubtree = 'holding_subtree';
    case HoldingAll = 'holding_all';
    case AssignedObject = 'assigned_object'; // Точечный ресурс (напр. стройобъект для субподрядчика)

    public function covers(self $requested): bool
    {
        if ($this === $requested || $requested === self::None) {
            return true;
        }

        return match ($this) {
            self::HoldingAll => true,
            self::HoldingSubtree => in_array($requested, [
                self::Company, self::DepartmentTree, self::Department,
                self::Coassignee, self::Own, self::AssignedObject,
            ], true),
            self::Company => in_array($requested, [
                self::DepartmentTree, self::Department,
                self::Coassignee, self::Own, self::AssignedObject,
            ], true),
            self::DepartmentTree => in_array($requested, [self::Department, self::Own], true),
            self::Department, self::Coassignee => $requested === self::Own,
            self::AssignedObject, self::Own, self::None => false,
        };
    }
}

enum FieldPolicyMode: string
{
    case Hidden = 'hidden';       // ранг 0
    case Masked = 'masked';       // ранг 1
    case ReadOnly = 'read_only';  // ранг 2
    case ReadWrite = 'read_write'; // ранг 3

    public function rank(): int
    {
        return match ($this) {
            self::Hidden => 0,
            self::Masked => 1,
            self::ReadOnly => 2,
            self::ReadWrite => 3,
        };
    }

    public function covers(self $requested): bool
    {
        return $this->rank() >= $requested->rank();
    }
}

enum FlsStorageKind: string
{
    case SqlColumn = 'sql_column';
    case JsonbPath = 'jsonb_path';
    case ProjectedSlot = 'projected_slot';
}

enum RiskClass: string
{
    case Low = 'low';
    case Standard = 'standard';
    case Elevated = 'elevated';
    case Critical = 'critical';
}

enum SystemRoleArchetype: string
{
    case AccountOwner = 'account_owner';
    case CompanyAdmin = 'company_admin';
    case DepartmentHead = 'department_head';
    case StandardEmployee = 'employee';
    case ExternalCollaborator = 'external_collaborator';
}

final readonly class FlsFieldDefinition
{
    /** @param non-empty-list<FieldPolicyMode> $allowedModes */
    public function __construct(
        public string $fieldKey,
        public FlsStorageKind $storageKind,
        public string $sqlTarget,
        public string $valueType,
        public array $allowedModes = [
            FieldPolicyMode::Hidden,
            FieldPolicyMode::Masked,
            FieldPolicyMode::ReadOnly,
            FieldPolicyMode::ReadWrite,
        ],
        public FieldPolicyMode $defaultMode = FieldPolicyMode::ReadWrite,
        public bool $isMandatorySystemVisible = false,
        public ?string $maskPattern = null,
    ) {}
}

final readonly class PermissionDescriptor
{
    /**
     * Ключ строго формата `<module>.<resource>.<action>` (3 сегмента, ASCII snake_case).
     *
     * @param non-empty-list<DataScope> $allowedScopes
     * @param list<FlsFieldDefinition> $flsFields
     * @param array<string, mixed>|null $conditionSchema JSON Schema 2020-12 для ABAC caveats
     * @param list<string> $legacyAliases N-1 алиасы на период миграции
     */
    public function __construct(
        public string $key,
        public string $module,
        public string $resource,
        public string $action,
        public array $allowedScopes,
        public bool $supportsStageScoping,
        public array $flsFields,
        public ?array $conditionSchema,
        public string $tariffSlot,      // 'plan:base' | 'app:<slug>' | 'addon:<slug>'
        public bool $requiresAppSeat,
        public RiskClass $riskClass = RiskClass::Standard,
        public array $legacyAliases = [],
        public bool $isSystemCapability = false,
    ) {}
}

final readonly class RolePresetContribution
{
    /**
     * @param array<string, DataScope> $permissionScopes
     * @param array<string, array<string, FieldPolicyMode>> $flsPolicies permission_key => [field_key => mode]
     */
    public function __construct(
        public string $presetKey,
        public string $module,
        public ?SystemRoleArchetype $targetArchetype,
        public ?string $displayNameKey,
        public string $tariffSlot,
        public bool $requiresAppSeat,
        public array $permissionScopes,
        public array $flsPolicies = [],
        public int $schemaVersion = 1,
    ) {}
}

interface PermissionCatalogContributor
{
    public function contributorId(): string;

    /** @return list<PermissionDescriptor> */
    public function permissions(): array;

    /** @return list<RolePresetContribution> */
    public function rolePresets(): array;
}
```

#### Компиляция каталога (Build-Time) и Three-Way Diff сидинг

1. **AOT-компиляция (`ManifestCompiler` / `artisan access:catalog:compile`):**
   - Собирает все `PermissionCatalogContributor` модулей и вертикалей клетки, проверяет синтаксис ключей `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`, валидирует отсутствие коллизий ключей и `legacyAliases`, проверяет инвариант `requiresAppSeat === true => str_starts_with($tariffSlot, 'app:')`.
   - Записывает иммутабельный PHP-массив в `bootstrap/cache/access_catalog.php` (читается за `~0.1 мс` из OPcache, 0 I/O в рантайме) и канонический RFC 8785 JCS дамп в `architecture/manifests/access-catalog.json`.
2. **Three-Way Diff синхронизация в тенантах (`TenantPermissionCatalogSynchronizer`):**
   - Отслеживает происхождение пресетных ролей в таблице `access.acc_role_preset_lineage (account_id, role_id, preset_key, last_synced_hash, customized_keys jsonb)`.
   - При обновлении модуля: если клиент не менял право (`key ∉ customized_keys`), оно обновляется автоматически; если клиент кастомизировал право — клиентское переопределение сохраняется неприкосновенным.
   - **Защита от тихой эскалации:** новые права класса `RiskClass::Critical` **никогда не добавляются автоматически** в существующие роли при апгрейде (исключение — архетип `AccountOwner`).

---

### 1.4. Пользовательские динамические роли с привязкой к оргструктуре (`ltree`) и ресурсам

Администратор тенанта (обладатель `access.roles.manage`) может создавать произвольное число пользовательских ролей без кода и без деплоя:
- **Привязка к узлам оргструктуры (`ltree`):** назначение роли (`access.acc_role_assignments`) может быть ограничено:
  - конкретной компанией холдинга (`scope_kind = 'company'`, `scope_company_id`);
  - веткой холдинга (`scope_kind = 'holding_subtree'`, `scope_ltree`);
  - конкретным отделом или деревом отделов (`scope_kind = 'department' | 'department_tree'`, `scope_ltree`).
  Пример: один сотрудник в одной компании холдинга имеет роль *«Руководитель отдела продаж Юг»* (`scope_ltree = 'root.comp_a.sales.south'`), а в дочерней компании — *«Наблюдатель финансов»* (`scope_company_id = comp_b`).
- **Привязка к конкретным ресурсам (`ResourceScopeResolver`):** назначение роли может быть привязано к конкретным сущностям через `scope_kind = 'resource'` и `resource_ref = '<domain>.<entity>:<uuidv7>'` (например, внешний инженер технадзора с ролью `construction.subcontractor_viewer` и местом `app:construction_external` привязан строго к объекту `construction.site:0196...` — доступ к любым другим объектам невозможен ни через UI, ни через API/MCP, ни через SQL).
- **Стадийные политики (Stage Scoping):** право может быть ограничено массивом `allowed_stage_ids uuid[]` конкретной доски `Boards` (например, менеджер видит и редактирует сделки только на стадиях «Новая» и «Квалификация», а перевод на «Оплачено» доступен только финансовому контролёру).

#### Сессионное переключение единственной активной роли (`|active_roles| = 1`)

Пользователь может владеть несколькими ролями, но в каждый момент сессии в рамках `(account_id, company_id, session_id)` активна **строго одна роль** (`access.acc_active_role_sessions`). Это устраняет непредсказуемое «суммирование прав» (privilege creep) и делает каждую операцию и запись аудита атрибутированной конкретной должностной шляпе.

```mermaid
stateDiagram-v2
    [*] --> BoundActiveRole: Login / SelectCompany<br/>(проверка membership + required_app_slot)
    BoundActiveRole --> BoundActiveRole: SwitchActiveRoleAction<br/>(проверка AppSeat новой роли,<br/>role_epoch++, инвалидация Redis/Reverb)
    BoundActiveRole --> FallbackRole: ReleaseAppSeatAction<br/>(отозван required_app_slot текущей роли,<br/>есть валидная fallback_role_id)
    BoundActiveRole --> UnboundDenied: ReleaseAppSeatAction<br/>(отозван required_app_slot,<br/>нет fallback_role_id -> active_role_id=NULL)
    FallbackRole --> BoundActiveRole: Пользователь выбрал новую роль
    UnboundDenied --> BoundActiveRole: SwitchActiveRoleAction на роль<br/>без отозванного слота (403 до выбора)
```

Правила переключения и реакции на отзыв `AppSeat`:
1. **`SwitchActiveRoleAction`:** если целевая роль требует `required_app_slot` (напр., `app:construction`), а у актора нет действующего `AppSeat` этого слота → немедленный отказ `403 entitlements.app_seat_required`. При успехе транзакционно обновляет `access.acc_active_role_sessions`, инкрементирует `role_epoch`, публикует Outbox-событие `access.active_role.switched.v1` (мессенджер `apps/messenger` переводит недоступные новой роли подписки в `suspended_by_role`, **сохраняя** `last_read_message_id`, без вечного `is_revoked`).
2. **`ReleaseAppSeatAction` / отзыв места:** инкрементирует `app_seat_epoch`. Если текущая `active_role_id` привязана к отозванному `required_app_slot`, сервер переводит сессию на `fallback_role_id` (если она не требует отозванного слота) либо сбрасывает `active_role_id = NULL` (`403 access.active_role_seat_revoked` до выбора разрешённой роли).
3. **Сквозная роль (`required_app_slot IS NULL`):** при отзыве `app:construction` сама сессионная роль не сбрасывается, но все входящие в неё права с `requiresAppSeat = true` по слоту `app:construction` немедленно отсекаются на Контуре 3 (`UserAppSeat`) и Контуре 6 (`AppSeatEntitlementRestriction`).

---

### 1.5. Anti-Lockout последнего владельца и Anti-Escalation по решётке Poset

#### Ликвидация хардкода `'company_owner'` / `'company_admin'`
Все проверки ролей-строк заменены 4 системными capabilities (`isSystemCapability = true`, `tariffSlot = 'plan:base'`, `requiresAppSeat = false`):
- `org.account.manage_ownership` — управление правом владения аккаунтом (единственный субъект защиты Anti-Lockout);
- `org.seats.manage` (N−1 алиас `org.seat.manage`) — управление пулами и назначением мест `plan:base` и `app:*` (работает даже при отсутствии собственного `AppSeat` вертикали!);
- `entitlements.apps.manage` — подключение/настройка тарифов, приложений и вертикалей;
- `access.roles.manage` — создание и редактирование ролей, грантов и FLS-политик.

Межклеточный пуш снапшотов из `apps/central` выполняется системным `WireServicePrincipal('central.tariffler')`, без привязки к пользовательской роли.

#### `AntiEscalationPolicyGuard`
При создании/изменении роли или выдаче назначения:
1. Ни один актор **не может редактировать собственную `active_role_id`** (`403 access.self_role_mutation_forbidden`).
2. Для каждого права в целевой роли должно выполняться доминирование по решётке:
   - $\text{actor.scope}(p) \sqsupseteq \text{target.scope}(p)$ через `DataScope::covers()` (попытка обладателя `Department` выдать `Coassignee` или `Company` → `403 access.privilege_escalation_denied`);
   - $\forall f:\ \text{actor.fls}(p, f) \sqsupseteq \text{target.fls}(p, f)$ через `FieldPolicyMode::covers()`.

#### DB-уровневый Anti-Lockout (PG 19 `CONSTRAINT TRIGGER` + `pg_advisory_xact_lock`)
Защита от конкурентного удаления/понижения последних двух владельцев двумя параллельными транзакциями обеспечивается не в PHP, а атомарным триггером в PG 19 (без запрещённого сессионного `pg_advisory_lock` — только транзакционный `pg_advisory_xact_lock` по правилу **S09**):

```sql
CREATE OR REPLACE FUNCTION access.assert_account_ownership_not_locked_out()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, access, org, pg_temp
AS $$
DECLARE
    v_account_id uuid;
    v_owner_count integer;
BEGIN
    v_account_id := COALESCE(NEW.account_id, OLD.account_id);

    -- Сериализация всех конкурентных мутаций ownership в рамках транзакции (S09: xact lock only)
    PERFORM pg_advisory_xact_lock(
        hashtextextended('flexcrm.access.anti_lockout_owner:' || v_account_id::text, 0)
    );

    SELECT COUNT(DISTINCT m.actor_id)
      INTO v_owner_count
      FROM access.acc_role_assignments ra
      JOIN access.acc_roles r
        ON r.account_id = ra.account_id AND r.id = ra.role_id AND r.is_active = true
      JOIN access.acc_role_permissions rp
        ON rp.account_id = r.account_id AND rp.role_id = r.id
      JOIN org.org_memberships m
        ON m.account_id = ra.account_id AND m.actor_id = ra.actor_id
     WHERE ra.account_id = v_account_id
       AND ra.status = 'active'
       AND rp.permission_key = 'org.account.manage_ownership'
       AND m.status = 'active'
       AND m.is_root_company = true;

    IF v_owner_count < 1 THEN
        RAISE EXCEPTION 'access.last_account_owner_lockout: account % must retain at least 1 active owner',
            v_account_id
            USING ERRCODE = 'P0001';
    END IF;

    RETURN NULL;
END;
$$;

-- 4 DEFERRABLE CONSTRAINT TRIGGER (на acc_role_assignments, acc_role_permissions, acc_roles, org.org_memberships)
CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_assignments
    AFTER UPDATE OR DELETE ON access.acc_role_assignments
    DEFERRABLE INITIALLY IMMEDIATE
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out();

CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_permissions
    AFTER UPDATE OR DELETE ON access.acc_role_permissions
    DEFERRABLE INITIALLY IMMEDIATE
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out();

CREATE CONSTRAINT TRIGGER trg_anti_lockout_roles
    AFTER UPDATE OR DELETE ON access.acc_roles
    DEFERRABLE INITIALLY IMMEDIATE
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out();

CREATE CONSTRAINT TRIGGER trg_anti_lockout_org_memberships
    AFTER UPDATE OR DELETE ON org.org_memberships
    DEFERRABLE INITIALLY IMMEDIATE
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out();
```

---

### 1.6. 4-контурный Field-Level Security (FLS), Leakproof-компиляция и InitPlan RLS

FLS защищает поля не только на уровне JSON-ответа, но и против **боковых каналов (oracle attacks)** через сортировку, диапазонные фильтры, агрегации, сохранённые представления и полнотекстовый поиск (`ADR-N19`):

| Контур FLS | Механизм исполнения | Поведение при `Hidden` / `Masked` / `ReadOnly` |
|---|---|---|
| **1. Read Projection** | `LeakproofQueryCompiler` + `FieldPolicyEnforcer::sanitizeRecord()` | `Hidden` исключается из `SELECT` (для JSONB SmartProcesses — оператор `custom_fields - $hidden_keys::text[]`) и обнуляет агрегаты колонок Канбана (`SUM/AVG = null`). `Masked` необратимо маскируется на сервере по `maskPattern`, `SUM/AVG = null`. |
| **2. Write Validation** | `FieldPolicyEnforcer::assertWritableOrFail()` до мутации | Любая попытка записи (`CREATE` или `PATCH`) в поле `ReadOnly`, `Masked` или `Hidden` → `403 access.fls_field_write_denied`. Если поле одновременно обязательно на стадии (`required_on_stage`) и `Hidden`/`ReadOnly` для актора → `422 access.restricted_required_field`. |
| **3. Query Anti-Oracle** | `LeakproofQueryCompiler::compile()` | Попытка использовать `Hidden` или `Masked` поле в `filter`, `sort`, `groupBy`, `sum` → немедленный отказ `403 access.fls_oracle_blocked`. В чужом расшаренном `SavedView`: скрытая колонка/сортировка молча удаляется (`droppedRestrictedViewColumns`), но скрытый фильтр → `403 access.saved_view_filter_restricted`. |
| **4. Export / Print / MCP / RAG** | Постраничный курсорный пайплайн + `FieldPolicyEnforcer(..., isExportContext: true)` | Перед **каждой страницей** экспорта/печати перепроверяется `access.verify_epoch_fence_v1`; `Hidden` полностью вырезается, `Masked` маскируется. В `KnowKit` RAG индексируются и возвращаются только поля с режимом `>= ReadOnly` для актора. |

#### Специфика PG 19 для SmartProcesses, FTS и `DepartmentTree`
1. **Leakproof-слоты для SmartProcesses (`smart_process.sp_items`):** операторы PostgreSQL `jsonb ->` / `->>` имеют `proleakproof = false`, поэтому планировщик PG 19 запрещает их выталкивание в индексные сканы поверх RLS-барьера. Таблица `sp_items` содержит пул типизированных нативных колонок `slot_num_1..10 numeric(18,4)`, `slot_str_1..10 text`, `slot_ts_1..10 timestamptz`, `slot_uuid_1..10 uuid`, синхронизируемых `BEFORE INSERT OR UPDATE` триггером (сверх пула — таблица `sp_field_eav_index`). Индексные фильтры и сортировки по разрешённым полям исполняются по нативным leakproof-колонкам с **0 runtime DDL**.
2. **Анти-оракульный FTS:** `access.entity_field_search_index (account_id, company_id, entity_type, entity_id, field_key, search_tsv)` с составным `btree_gin`-индексом. Поиск всегда добавляет обязательный предикат `AND field_key = ANY($unmaskedReadableFields::text[])`, что исключает утечку скрытых полей (например, маржи или ИНН) через выдачу глобального поиска.
3. **Адаптивный `DepartmentTree`:** при `count($visibleDeptIds) <= 128` компилятор генерирует `department_id = ANY($visible_dept_ids::uuid[])` (B-tree Bitmap Index Scan); при `> 128` — `dept_path <@ $actor_ltree` по индексу `USING GIST (company_id, dept_path gist_ltree_ops(siglen=128))`.

#### Канонический 8-аргументный `access.verify_epoch_fence_v1` и 4-политичный InitPlan RLS (PG 19)

```sql
-- Канонические GUC-хелперы (строго префикс flexcrm.*, STABLE PARALLEL SAFE для InitPlan)
CREATE OR REPLACE FUNCTION access.ctx_account_id()
RETURNS uuid LANGUAGE sql STABLE PARALLEL SAFE AS $$
    SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
$$;

CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids()
RETURNS uuid[] LANGUAGE sql STABLE PARALLEL SAFE AS $$
    SELECT COALESCE(
        string_to_array(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), ',')::uuid[],
        ARRAY[]::uuid[]
    );
$$;

CREATE OR REPLACE FUNCTION access.ctx_licensed_slots()
RETURNS text[] LANGUAGE sql STABLE PARALLEL SAFE AS $$
    SELECT COALESCE(
        string_to_array(NULLIF(current_setting('flexcrm.licensed_slots', true), ''), ','),
        ARRAY[]::text[]
    );
$$;

-- 8-аргументный epoch fence (проверяет все 4 измерения в Tx1)
CREATE OR REPLACE FUNCTION access.verify_epoch_fence_v1(
    p_account_id              uuid,
    p_company_id              uuid,
    p_actor_id                uuid,
    p_active_role_id          uuid,
    p_expected_rev_epoch      bigint,
    p_expected_policy_epoch   bigint,
    p_expected_role_epoch     bigint,
    p_expected_app_seat_epoch bigint
)
RETURNS TABLE (
    fence_ok              boolean,
    stale_dimension       varchar(32),
    actual_rev_epoch      bigint,
    actual_policy_epoch   bigint,
    actual_role_epoch     bigint,
    actual_app_seat_epoch bigint
)
LANGUAGE plpgsql
STABLE PARALLEL SAFE
SECURITY DEFINER
SET search_path = pg_catalog, access, pg_temp
AS $$
DECLARE
    v_pol  bigint;
    v_rev  bigint;
    v_rol  bigint;
    v_seat bigint;
    v_bound_role uuid;
BEGIN
    SELECT policy_epoch INTO v_pol
      FROM access.acc_account_epochs
     WHERE account_id = p_account_id;

    SELECT rev_epoch, role_epoch, app_seat_epoch
      INTO v_rev, v_rol, v_seat
      FROM access.acc_subject_epochs
     WHERE account_id = p_account_id AND actor_id = p_actor_id;

    SELECT active_role_id INTO v_bound_role
      FROM access.acc_active_role_sessions
     WHERE account_id = p_account_id
       AND company_id = p_company_id
       AND actor_id   = p_actor_id;

    v_pol  := COALESCE(v_pol, 0);
    v_rev  := COALESCE(v_rev, 0);
    v_rol  := COALESCE(v_rol, 0);
    v_seat := COALESCE(v_seat, 0);

    IF v_rev <> p_expected_rev_epoch THEN
        RETURN QUERY SELECT false, 'rev_epoch'::varchar(32), v_rev, v_pol, v_rol, v_seat;
    ELSIF v_pol <> p_expected_policy_epoch THEN
        RETURN QUERY SELECT false, 'policy_epoch'::varchar(32), v_rev, v_pol, v_rol, v_seat;
    ELSIF v_rol <> p_expected_role_epoch OR v_bound_role IS DISTINCT FROM p_active_role_id THEN
        RETURN QUERY SELECT false, 'role_epoch'::varchar(32), v_rev, v_pol, v_rol, v_seat;
    ELSIF v_seat <> p_expected_app_seat_epoch THEN
        RETURN QUERY SELECT false, 'app_seat_epoch'::varchar(32), v_rev, v_pol, v_rol, v_seat;
    ELSE
        RETURN QUERY SELECT true, NULL::varchar(32), v_rev, v_pol, v_rol, v_seat;
    END IF;
END;
$$;
```

#### Кросс-клеточный Redis-кэш 4 эпох (без `CROSSSLOT`)
Все ключи авторизации одного аккаунта используют Redis Cluster hash-tag **`{authz:<account_id>}`** для атомарного `EVALSHA_RO` / `MGET` в одном слоте:
- `{authz:<acc>}:epochs` — Redis Hash с полями `pol`, `rev:<actor>`, `rol:<actor>`, `seat:<actor>`;
- `{authz:<acc>}:ctx:<company_id>:<actor_id>:<active_role_id>:<rev>:<pol>:<rol>:<seat>` — сжатый `zlib + base64url + Ed25519` токен `AuthzContextToken` (`~950 B`). При промахе (Redis `NIL`) соседние клетки выполняют fail-closed Wire RPC `POST /internal/v1/crm/access/evaluate-batch` (заголовки `FlexCrm-*`, бюджет `>= 201ms` caller).

#### 9 канонических MCP-инструментов управления доступом (0 точек, `<= 64` симв.)

| MCP-инструмент | Право AzGuard | `RO / Destr / Idemp` | HITL (`ConfirmationGate`) | Назначение |
|---|---|---|---|---|
| `access_list_permission_catalog` | `access.catalog.view` | `true / false / true` | Нет | Каталог прав, областей `DataScope` и FLS-полей всех модулей и вертикалей |
| `access_list_roles` | `access.roles.view` | `true / false / true` | Нет | Список системных пресетных и пользовательских ролей аккаунта |
| `access_get_role_permissions` | `access.roles.view` | `true / false / true` | Нет | Детальная матрица прав, стадий и FLS конкретной роли |
| `access_list_user_assignments` | `access.assignments.view` | `true / false / true` | Нет | Назначения ролей с `ltree`-узлами оргструктуры и `resource_ref` |
| `access_explain_decision` | `access.audit.explain` | `true / false / true` | Нет | 7-ступенчатая трасса решения (`blocking_stage`, `inactive_roles_with_permission`, `remediation_hint`) |
| `access_create_role` | `access.roles.manage` | `false / false / true` | **Обязателен** (`at1:` + Poset) | Создание пользовательской динамической роли с проверкой `AntiEscalationPolicyGuard` |
| `access_update_role` | `access.roles.manage` | `false / true / true` | **Обязателен** (`at1:` + Anti-Lockout) | Редактирование роли (запрет правки собственной `active_role_id`) |
| `access_assign_role` | `access.assignments.manage` | `false / false / true` | **Обязателен** (`at1:` + Poset) | Назначение роли сотруднику с привязкой к компании/отделу/`EntityRef` |
| `access_revoke_role` | `access.assignments.manage` | `false / true / true` | **Обязателен** (`at1:` + Anti-Lockout) | Снятие роли с защитой последнего владельца в БД |

---

## 2. Двухплоскостная модульная тарификация и Per-Seat лицензирование

FlexCRM полностью отказывается от монолитных фиксированных пакетов (`TIERS = ['solo', 'smb_pro', 'enterprise']`) и от «включения отраслевого модуля на весь аккаунт». Клиент со штатом **100 человек** оплачивает базовый пул `plan:base = 100` и докупает ровно столько отраслевых мест, сколько нужно профильным специалистам: например, **`app:construction = 10`** (прорабы и ПТО), **`app:accounting = 2`** (главбух и бухгалтер в `iFina`/Бухгалтерии), **`app:hospitality = 15`** (ресепшн и бронирование) и **`app:construction_external = 35`** (внешние субподрядчики без расхода `plan:base`).

### 2.1. Архитектура двух плоскостей, канонические слоты и граница UX-тарификации

```mermaid
flowchart TB
    subgraph CP["Плоскость 1: Control Plane (apps/central, DB: flexcrm_control, conn: control_plane)"]
        CAT["entitlements.cp_catalog_*<br/>GitOps tariff-catalog.v2.json"]
        POOLS["entitlements.cp_account_seat_pools<br/>entitlements.cp_seat_allocations<br/>(сериализация FOR UPDATE + Ed25519 custody_proof)"]
        QUOTES["entitlements.cp_pricing_quotes<br/>(15-мин lock, quote_jcs_hash)"]
        ENG["Tariffler + Commerz + Billium + ControLLM"]
        SNAP["Подписанный Ed25519 EntitlementSnapshot v2<br/>(< 16 KiB, только агрегаты пулов)"]
    end

    subgraph TP["Плоскость 2: Tenant Data Plane (apps/crm, DB: acc_<hex>, schema: access)"]
        CAPS["access.acc_seat_pool_caps<br/>(ENABLE + FORCE RLS, 4 политики InitPlan)"]
        SEATS["access.acc_app_seat_assignments<br/>(ЕДИНСТВЕННАЯ tenant-таблица мест,<br/>custody_proof + seat_ordinal + is_pinned)"]
        OUTBOX["access.acc_seat_mutation_outbox"]
        REDIS["Redis Cluster {ent:<acc>}:seats:<app_seat_epoch><br/>O(1) lookup + проверка Ed25519"]
    end

    POOLS -- "Wire RPC (FlexCrm-* headers)<br/>30s reserved_lease + custody_proof" --> SEATS
    SNAP -- "Push / Pull + TTL 5m / stale 15m" --> CAPS
    SEATS --> OUTBOX
    OUTBOX -- "confirmSeatLease(allocationId)" --> POOLS
    SEATS --> REDIS
```

#### Каноническая таксономия слотов (`CF-12`) и 4 класса квот
Формат ключа слота в `DECISIONS.md`: **`^(plan:base|app:[a-z0-9_]+|addon:[a-z0-9_]+|pack:[a-z0-9_]+)$`** (плоский формат без двойных двоеточий):
- **`plan:base`** — базовый пул активных сотрудников аккаунта (прогрессивная шкала) + всё горизонтальное ядро CRM и Цифрового офиса (контакты, компании, сделки, задачи, проекты, доски, оргструктура, мессенджер Chatom, диск Vaulter, лента SocKit, универсальные связи).
- **`app:<slug>`** — отраслевые и специализированные приложения:
  - `app:construction` — Строительство и СМР (внутренние места `per_seat_subset`);
  - `app:construction_external` — внешний портал субподрядчика/технадзора (`per_seat_standalone`, не расходует `plan:base`);
  - `app:accounting` — Бухгалтерия CRM + интеграция `iFina` (`hybrid_base_plus_seats`, напр. 2 бухгалтера из 100);
  - `app:hospitality` — Отели / PMS (`per_seat_subset`, напр. 15 мест);
  - `app:clinic`, `app:logistics` и др.
- **`addon:<slug>`** — ресурсные и функциональные аддоны уровня аккаунта (`addon:storage_10gb`, `addon:extra_company`, `addon:compliance_archive`).
- **`pack:<slug>`** — расходуемые пакеты (`pack:ai_credits_1m` в `ControLLM`, признание выручки `upon_consumption`, без прорации).

#### Граница тарификации UX (защита от «ловушки скрытых доплат»)
- **Включено в `plan:base`:** чтение универсальных карточек-превью (`RedactedEntityBadge` / `EntitySummary`), упоминания и общие чаты/задачи/файлы по ACL доступны всем сотрудникам без покупки отраслевого места.
- **Лицензируется слотом `app:<slug>`:** вход в специализированное рабочее место вертикали/приложения (шахматка отеля, сметный редактор 421/пр, бухгалтерские регистры `iFina`), доменные мутации, запуск отраслевых MCP-тулов и просмотр специализированных UI-вкладок (`AppPlacements`).

#### 4 режима лицензирования и 4 класса квот
1. **`per_seat_subset`** (`seat_dependency = 'requires_base_seat'`): инвариант в состоянии `active` — $0 \le \text{assigned\_seats} \le \text{purchased\_seats} \le \text{base\_purchased\_seats}$.
2. **`per_seat_standalone`** (`seat_dependency = 'standalone_external_allowed'`): внешние участники (субподрядчики, аудиторы, технадзор) без расхода `plan:base`; `purchased_seats` может превышать `base_purchased_seats`.
3. **`account_flat`** (`seat_dependency = 'none'`): на весь аккаунт без пофамильных мест.
4. **`hybrid_base_plus_seats`** (`requires_base_seat` | `standalone_external_allowed`): фиксированная база модуля `flat_fee_minor` + плата за каждое место (эталон для `app:accounting` / `iFina`).

- **Class A** — булевы флаги фич `<domain>.<item>.enabled` в снапшоте.
- **Class B** — пользовательские места (строгая сериализация в `apps/central`).
- **Class C** — лимиты записей в tenant-БД под `pg_try_advisory_xact_lock` (отвязаны от количества сотрудников).
- **Class D** — объёмные/расходуемые квоты (байты `Vaulter`, AI-кредиты `ControLLM`).

---

### 2.2. Точная JSON-структура Ed25519 `EntitlementSnapshot v2`

Снапшот содержит **исключительно компактные агрегаты пулов** (`~8 KiB` в RFC 8785 JCS / `~1.1 KiB` gzip при 25 слотах, 85 фичах и 32 лимитах; жёсткий потолок **`< 16 KiB`**) — матрица пофамильных назначений на 5 000 пользователей **никогда** не включается в снапшот (`ADR-N20`). TTL свежести — `5 мин`, окно автономной работы при недоступности `apps/central` (`stale_until`) — `15 мин`.

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://schemas.flex1.ru/entitlements/entitlement-snapshot.v2.schema.json",
  "title": "FlexCRM Ed25519 EntitlementSnapshot v2",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "schema_version", "snapshot_id", "account_id", "space_id",
    "issued_at", "expires_at", "stale_until", "policy_epoch", "app_seat_epoch",
    "funding_mode", "billing_state", "grace_state", "base_plan",
    "slots", "features", "limits", "signature"
  ],
  "properties": {
    "schema_version": { "const": "2.0" },
    "snapshot_id": { "type": "string", "format": "uuid" },
    "account_id": { "type": "string", "format": "uuid" },
    "space_id": { "type": "string", "format": "uuid" },
    "issued_at": { "type": "string", "format": "date-time" },
    "expires_at": { "type": "string", "format": "date-time" },
    "stale_until": { "type": "string", "format": "date-time" },
    "policy_epoch": { "type": "integer", "minimum": 1 },
    "app_seat_epoch": { "type": "integer", "minimum": 1 },
    "funding_mode": {
      "type": "string",
      "enum": ["trial_sponsored", "billium_ar", "billium_b2b_net_terms", "internal_comp"]
    },
    "billing_state": {
      "type": "string",
      "enum": [
        "trial", "provisional_b2b", "active", "past_due",
        "grace_over_quota", "read_only_over_quota", "suspended", "cancelled"
      ]
    },
    "grace_state": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mode", "ends_at", "over_quota_slots"],
      "properties": {
        "mode": { "type": "string", "enum": ["none", "payment_dunning", "seat_over_quota", "read_only_enforced"] },
        "ends_at": { "type": ["string", "null"], "format": "date-time" },
        "over_quota_slots": {
          "type": "array",
          "items": { "type": "string", "pattern": "^(plan:base|app:[a-z0-9_]+)$" },
          "uniqueItems": true
        }
      }
    },
    "base_plan": {
      "type": "object",
      "additionalProperties": false,
      "required": [
        "slot_key", "edition_code", "catalog_version", "billing_cycle",
        "anchor_at", "current_period_end", "purchased_seats",
        "grace_excess_seats", "min_committed_seats"
      ],
      "properties": {
        "slot_key": { "const": "plan:base" },
        "edition_code": { "type": "string" },
        "catalog_version": { "type": "integer", "minimum": 1 },
        "billing_cycle": { "type": "string", "enum": ["monthly", "quarterly", "annual"] },
        "anchor_at": { "type": "string", "format": "date-time" },
        "current_period_end": { "type": "string", "format": "date-time" },
        "purchased_seats": { "type": "integer", "minimum": 0 },
        "grace_excess_seats": { "type": "integer", "minimum": 0 },
        "min_committed_seats": { "type": "integer", "minimum": 0 }
      }
    },
    "slots": {
      "type": "object",
      "propertyNames": { "pattern": "^(app|addon|pack):[a-z0-9_]+$" },
      "additionalProperties": {
        "type": "object",
        "additionalProperties": false,
        "required": ["kind", "edition", "state", "licensing_mode", "seat_dependency"],
        "properties": {
          "kind": { "type": "string", "enum": ["app", "addon", "pack"] },
          "edition": { "type": "string" },
          "state": {
            "type": "string",
            "enum": ["active", "grace_over_quota", "read_only_over_quota", "suspended"]
          },
          "licensing_mode": {
            "type": "string",
            "enum": ["per_seat_subset", "per_seat_standalone", "account_flat", "hybrid_base_plus_seats"]
          },
          "seat_dependency": {
            "type": "string",
            "enum": ["requires_base_seat", "standalone_external_allowed", "none"]
          },
          "purchased_seats": { "type": "integer", "minimum": 0 },
          "grace_excess_seats": { "type": "integer", "minimum": 0 },
          "quantity": { "type": "integer", "minimum": 1 }
        }
      }
    },
    "features": {
      "type": "object",
      "propertyNames": { "pattern": "^[a-z0-9_]+(\\.[a-z0-9_]+)+\\.(enabled|limit|days)$" },
      "additionalProperties": { "type": ["boolean", "integer"] }
    },
    "limits": {
      "type": "object",
      "propertyNames": { "pattern": "^[a-z0-9_]+(\\.[a-z0-9_]+)+\\.(limit|days)$" },
      "additionalProperties": { "type": "string", "pattern": "^[0-9]{1,38}$" }
    },
    "signature": {
      "type": "object",
      "additionalProperties": false,
      "required": ["alg", "kid", "canonicalization", "sig"],
      "properties": {
        "alg": { "const": "Ed25519" },
        "kid": { "type": "string", "minLength": 4 },
        "canonicalization": { "const": "RFC8785-JCS" },
        "sig": { "type": "string", "pattern": "^[A-Za-z0-9_-]{86}$" }
      }
    }
  }
}
```

#### Пример подписанного экземпляра (100 сотрудников + 10 Строительство + 2 Бухгалтерия/iFina + 15 Отели + 20 Субподрядчики)
```json
{
  "schema_version": "2.0",
  "snapshot_id": "0196f821-7a40-7b12-9e10-811402a90011",
  "account_id": "01960000-0000-7000-8000-000000000042",
  "space_id": "01960000-0000-7000-8000-000000000101",
  "issued_at": "2026-12-01T12:00:00Z",
  "expires_at": "2026-12-01T12:05:00Z",
  "stale_until": "2026-12-01T12:15:00Z",
  "policy_epoch": 17,
  "app_seat_epoch": 64,
  "funding_mode": "billium_ar",
  "billing_state": "active",
  "grace_state": { "mode": "none", "ends_at": null, "over_quota_slots": [] },
  "base_plan": {
    "slot_key": "plan:base",
    "edition_code": "business",
    "catalog_version": 4,
    "billing_cycle": "annual",
    "anchor_at": "2026-01-01T00:00:00Z",
    "current_period_end": "2027-01-01T00:00:00Z",
    "purchased_seats": 100,
    "grace_excess_seats": 0,
    "min_committed_seats": 5
  },
  "slots": {
    "app:construction": {
      "kind": "app", "edition": "pro", "state": "active",
      "licensing_mode": "per_seat_subset", "seat_dependency": "requires_base_seat",
      "purchased_seats": 10, "grace_excess_seats": 0
    },
    "app:construction_external": {
      "kind": "app", "edition": "standard", "state": "active",
      "licensing_mode": "per_seat_standalone", "seat_dependency": "standalone_external_allowed",
      "purchased_seats": 20, "grace_excess_seats": 0
    },
    "app:accounting": {
      "kind": "app", "edition": "pro", "state": "active",
      "licensing_mode": "hybrid_base_plus_seats", "seat_dependency": "requires_base_seat",
      "purchased_seats": 2, "grace_excess_seats": 0
    },
    "app:hospitality": {
      "kind": "app", "edition": "pro", "state": "active",
      "licensing_mode": "per_seat_subset", "seat_dependency": "requires_base_seat",
      "purchased_seats": 15, "grace_excess_seats": 0
    },
    "addon:storage_10gb": {
      "kind": "addon", "edition": "standard", "state": "active",
      "licensing_mode": "account_flat", "seat_dependency": "none",
      "quantity": 5
    },
    "pack:ai_credits_1m": {
      "kind": "pack", "edition": "standard", "state": "active",
      "licensing_mode": "account_flat", "seat_dependency": "none",
      "quantity": 2
    }
  },
  "features": {
    "crm.core.enabled": true,
    "vaulter.collab.enabled": true,
    "vaulter.sheets.enabled": true,
    "attendance.core.enabled": true,
    "ai.mcp.enabled": true,
    "mcp.write.enabled": true,
    "construction.ks2_ks3.enabled": true,
    "accounting.aifina_federation.enabled": true,
    "hospitality.pms_chessboard.enabled": true
  },
  "limits": {
    "crm.contacts.limit": "250000",
    "vaulter.storage_bytes.limit": "161061273600",
    "org.companies.limit": "3",
    "audit.retention.days": "1825"
  },
  "signature": {
    "alg": "Ed25519",
    "kid": "cp-ent-2026-q4",
    "canonicalization": "RFC8785-JCS",
    "sig": "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"
  }
}
```

#### Шестишаговая криптографическая проверка `TariffGate::requireAppSeat()`
1. Проверка подписи Ed25519 над RFC 8785 JCS снапшота (без объекта `signature`, с отклонением дубликатов ключей JSON по **S02**) и `now < stale_until`.
2. Проверка `billing_state` и наличия `appSlot` в `snapshot.slots` (состояние не `suspended`).
3. Для per-seat режимов — загрузка строки из `{ent:<acc>}:seats:<app_seat_epoch>` (fallback на `access.acc_app_seat_assignments`) и проверка подписи Ed25519 **`custody_proof`** открытым ключом Control Plane над канонической строкой:
   `"seat_v2|" . $accountId . "|" . $userId . "|" . $slotKey . "|" . $cpAllocationId . "|" . $seatOrdinal`
4. При `seat_dependency === 'requires_base_seat'` — проверка валидного `custody_proof` слота `plan:base` у того же актора.
5. Проверка `seat.status === 'blocked_over_quota' || slot.state === 'read_only_over_quota'`: для `AccessIntent::Mutate` → `403 entitlements.over_quota_read_only`, для `AccessIntent::Read` → `AppSeatAccessDecision(allowed: true, isReadOnlyDegraded: true)`.
6. **Анти-подделка tenant-БД:** проверка `seat_ordinal <= slot.purchased_seats + slot.grace_excess_seats`. Даже при полной компрометации tenant-БД злоумышленник не сможет активировать 11-е место при купленной квоте 10 без приватного ключа Control Plane.

---

### 2.3. Полная схема PG 19: Control Plane (`entitlements.*`) и единственная tenant-таблица (`access.*`)

> По решению **`CF-11`** единственными таблицами мест в tenant-БД `acc_<hex>` являются **`access.acc_seat_pool_caps`** и **`access.acc_app_seat_assignments`** (+ `access.acc_seat_mutation_outbox`). Любые дубли (`org.mod_vertical_seat_assignments`, `mod.app_seat_assignments`) **упразднены и запрещены**. Все RLS-политики строго 4-командные (`SELECT`/`INSERT`/`UPDATE`/`DELETE`) с `(SELECT ...)` InitPlan на GUC `flexcrm.account_id` и ролью `crm_core_runtime`.

```sql
-- =============================================================================
-- PLANE 1: CONTROL PLANE (DB: flexcrm_control, connection: 'control_plane', role: cp_runtime)
-- =============================================================================
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE SCHEMA IF NOT EXISTS entitlements;

CREATE TABLE entitlements.cp_catalog_versions (
    id              uuid PRIMARY KEY DEFAULT uuidv7(),
    version_number  integer NOT NULL UNIQUE CHECK (version_number > 0),
    schema_version  text NOT NULL DEFAULT '2.0' CHECK (schema_version = '2.0'),
    manifest_sha256 char(64) NOT NULL UNIQUE,
    status          text NOT NULL CHECK (status IN ('draft', 'published', 'archived')),
    published_at    timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX uq_cp_catalog_versions_single_published
    ON entitlements.cp_catalog_versions ((status))
    WHERE status = 'published';

CREATE TABLE entitlements.cp_catalog_components (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id  uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
    slot_key            text COLLATE "C" NOT NULL
        CHECK (slot_key ~ '^(plan:base|app:[a-z0-9_]+|addon:[a-z0-9_]+|pack:[a-z0-9_]+)$'),
    component_kind      text COLLATE "C" NOT NULL
        CHECK (component_kind IN ('base_plan', 'app_module', 'resource_addon', 'usage_pack')),
    title_ru            text NOT NULL,
    licensing_mode      text COLLATE "C" NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
    )),
    seat_dependency     text COLLATE "C" NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed', 'none'
    )),
    tax_category        text COLLATE "C" NOT NULL DEFAULT 'ru_registry_software_license' CHECK (tax_category IN (
        'ru_registry_software_license', 'taxable_standard_service', 'usage_metered_pack'
    )),
    revenue_recognition text COLLATE "C" NOT NULL DEFAULT 'ratable_over_period' CHECK (revenue_recognition IN (
        'ratable_over_period', 'upon_consumption'
    )),
    UNIQUE (catalog_version_id, slot_key),
    CONSTRAINT chk_component_licensing_dependency CHECK (
        (licensing_mode = 'per_seat_subset' AND seat_dependency = 'requires_base_seat') OR
        (licensing_mode = 'per_seat_standalone' AND seat_dependency = 'standalone_external_allowed') OR
        (licensing_mode = 'account_flat' AND seat_dependency = 'none') OR
        (licensing_mode = 'hybrid_base_plus_seats' AND seat_dependency IN ('requires_base_seat', 'standalone_external_allowed'))
    )
);

CREATE TABLE entitlements.cp_component_editions (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    component_id        uuid NOT NULL REFERENCES entitlements.cp_catalog_components(id) ON DELETE RESTRICT,
    edition_code        text COLLATE "C" NOT NULL CHECK (edition_code ~ '^[a-z0-9_]+$'),
    currency            char(3) NOT NULL DEFAULT 'RUB',
    billing_cycles      text[] NOT NULL DEFAULT ARRAY['monthly', 'quarterly', 'annual'],
    flat_fee_minor      bigint NOT NULL DEFAULT 0 CHECK (flat_fee_minor >= 0),
    tier_mode           text COLLATE "C" NOT NULL CHECK (tier_mode IN ('flat_unit', 'graduated', 'volume', 'none')),
    min_qty             integer NOT NULL DEFAULT 1 CHECK (min_qty >= 0),
    max_qty             integer CHECK (max_qty IS NULL OR max_qty >= min_qty),
    unit_step           integer NOT NULL DEFAULT 1 CHECK (unit_step >= 1),
    features_json       jsonb NOT NULL DEFAULT '{}'::jsonb,
    limits_json         jsonb NOT NULL DEFAULT '{}'::jsonb,
    trf_plan_version_id uuid,
    cmz_sku_id          uuid,
    UNIQUE (component_id, edition_code)
);

CREATE TABLE entitlements.cp_price_bands (
    id               uuid PRIMARY KEY DEFAULT uuidv7(),
    edition_id       uuid NOT NULL REFERENCES entitlements.cp_component_editions(id) ON DELETE CASCADE,
    qty_range        int4range NOT NULL,
    unit_price_minor bigint NOT NULL CHECK (unit_price_minor >= 0),
    CONSTRAINT chk_qty_range_lower_positive CHECK (lower(qty_range) >= 1),
    EXCLUDE USING gist (edition_id WITH =, qty_range WITH &&)
);

CREATE TABLE entitlements.cp_cycle_discounts (
    id                 uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    billing_cycle      text COLLATE "C" NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    months_multiplier  integer NOT NULL CHECK (months_multiplier IN (1, 3, 12)),
    discount_bps       integer NOT NULL DEFAULT 0 CHECK (discount_bps BETWEEN 0 AND 10000),
    UNIQUE (catalog_version_id, billing_cycle)
);

CREATE TABLE entitlements.cp_bundle_discounts (
    id                    uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id    uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    bundle_code           text COLLATE "C" NOT NULL,
    min_distinct_apps     integer NOT NULL CHECK (min_distinct_apps >= 2),
    eligible_slot_pattern text NOT NULL DEFAULT '^app:',
    discount_bps          integer NOT NULL CHECK (discount_bps BETWEEN 1 AND 5000),
    priority              integer NOT NULL DEFAULT 100,
    UNIQUE (catalog_version_id, bundle_code)
);

CREATE TABLE entitlements.cp_feature_key_aliases (
    legacy_key    text PRIMARY KEY,
    canonical_key text NOT NULL CHECK (canonical_key ~ '^[a-z0-9_]+(\.[a-z0-9_]+)+\.(enabled|limit|days)$'),
    deprecated_in text NOT NULL DEFAULT '2.0'
);

CREATE TABLE entitlements.cp_account_seat_pools (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id          uuid NOT NULL,
    trf_space_id        uuid NOT NULL,
    slot_key            text COLLATE "C" NOT NULL
        CHECK (slot_key ~ '^(plan:base|app:[a-z0-9_]+)$'),
    edition_code        text COLLATE "C" NOT NULL,
    licensing_mode      text COLLATE "C" NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'hybrid_base_plus_seats'
    )),
    seat_dependency     text COLLATE "C" NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed'
    )),
    pool_state          text COLLATE "C" NOT NULL DEFAULT 'active' CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended'
    )),
    purchased_seats     integer NOT NULL CHECK (purchased_seats >= 0),
    min_committed_seats integer NOT NULL DEFAULT 0 CHECK (min_committed_seats >= 0),
    grace_excess_seats  integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats      integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    app_seat_epoch      bigint NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
    grace_started_at    timestamptz,
    grace_ends_at       timestamptz,
    updated_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, slot_key),
    CONSTRAINT chk_pool_capacity_invariant CHECK (
        assigned_seats <= purchased_seats + grace_excess_seats
    ),
    CONSTRAINT chk_grace_excess_only_in_over_quota CHECK (
        (grace_excess_seats = 0) OR (pool_state IN ('grace_over_quota', 'read_only_over_quota'))
    )
);

CREATE OR REPLACE FUNCTION entitlements.enforce_subset_base_seat_cap()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, entitlements, pg_temp
AS $$
DECLARE
    v_base_purchased integer;
    v_max_app_subset integer;
BEGIN
    IF NEW.slot_key = 'plan:base' THEN
        SELECT COALESCE(MAX(purchased_seats), 0)
          INTO v_max_app_subset
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key <> 'plan:base'
           AND seat_dependency = 'requires_base_seat'
           AND pool_state = 'active';

        IF NEW.pool_state = 'active' AND NEW.purchased_seats < v_max_app_subset THEN
            RAISE EXCEPTION 'entitlements.base_seats_below_subset_app_pool: base=% < max_subset_app=%',
                NEW.purchased_seats, v_max_app_subset
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.seat_dependency = 'requires_base_seat' AND NEW.pool_state = 'active' THEN
        SELECT purchased_seats
          INTO v_base_purchased
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key = 'plan:base';

        IF v_base_purchased IS NULL OR NEW.purchased_seats > v_base_purchased THEN
            RAISE EXCEPTION 'entitlements.subset_app_exceeds_base_seats: slot=% app=% > base=%',
                NEW.slot_key, NEW.purchased_seats, COALESCE(v_base_purchased, 0)
                USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_enforce_subset_base_seat_cap
    BEFORE INSERT OR UPDATE ON entitlements.cp_account_seat_pools
    FOR EACH ROW EXECUTE FUNCTION entitlements.enforce_subset_base_seat_cap();

CREATE TABLE entitlements.cp_seat_allocations (
    id                uuid PRIMARY KEY DEFAULT uuidv7(),
    pool_id           uuid NOT NULL REFERENCES entitlements.cp_account_seat_pools(id) ON DELETE RESTRICT,
    account_id        uuid NOT NULL,
    slot_key          text COLLATE "C" NOT NULL,
    user_id           uuid NOT NULL,
    trf_allocation_id uuid,
    seat_ordinal      integer NOT NULL CHECK (seat_ordinal >= 1),
    state             text COLLATE "C" NOT NULL CHECK (state IN (
        'reserved_lease', 'active', 'blocked_over_quota', 'released'
    )),
    is_pinned         boolean NOT NULL DEFAULT false,
    custody_proof     bytea NOT NULL,
    signing_kid       text COLLATE "C" NOT NULL,
    idempotency_key   text COLLATE "C" NOT NULL,
    lease_expires_at  timestamptz,
    assigned_by       uuid NOT NULL,
    assigned_at       timestamptz NOT NULL DEFAULT now(),
    released_at       timestamptz,
    release_reason    text COLLATE "C",
    UNIQUE (account_id, idempotency_key)
);

CREATE UNIQUE INDEX uq_cp_seat_active_user_slot
    ON entitlements.cp_seat_allocations (account_id, slot_key, user_id)
    WHERE state IN ('reserved_lease', 'active', 'blocked_over_quota');

CREATE INDEX idx_cp_seat_lease_sweeper
    ON entitlements.cp_seat_allocations (lease_expires_at)
    WHERE state = 'reserved_lease';

CREATE TABLE entitlements.cp_pricing_quotes (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id          uuid,
    catalog_version_id  uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id),
    base_revision_id    uuid,
    quote_jcs_hash      char(64) NOT NULL,
    currency            char(3) NOT NULL DEFAULT 'RUB',
    billing_cycle       text COLLATE "C" NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    tax_regime          text COLLATE "C" NOT NULL CHECK (tax_regime IN (
        'vat_exempt_149_2_26', 'vat_22', 'vat_0', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7'
    )),
    proration_anchor_at timestamptz,
    effective_at        timestamptz NOT NULL,
    subtotal_net_minor  bigint NOT NULL,
    discount_minor      bigint NOT NULL DEFAULT 0,
    proration_net_minor bigint NOT NULL DEFAULT 0,
    vat_minor           bigint NOT NULL DEFAULT 0,
    total_payable_minor bigint NOT NULL,
    request_payload     jsonb NOT NULL,
    breakdown_payload   jsonb NOT NULL,
    status              text COLLATE "C" NOT NULL DEFAULT 'locked'
        CHECK (status IN ('locked', 'consumed', 'expired')),
    expires_at          timestamptz NOT NULL,
    consumed_invoice_id uuid,
    created_at          timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX idx_cp_pricing_quotes_account_active
    ON entitlements.cp_pricing_quotes (account_id, status, expires_at);

-- =============================================================================
-- PLANE 2: TENANT DATA PLANE (DB: acc_<hex>, schema: access, role: crm_core_runtime)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS access;

CREATE TABLE access.acc_seat_pool_caps (
    account_id         uuid NOT NULL,
    slot_key           text COLLATE "C" NOT NULL
        CHECK (slot_key ~ '^(plan:base|app:[a-z0-9_]+)$'),
    edition_code       text COLLATE "C" NOT NULL,
    seat_dependency    text COLLATE "C" NOT NULL
        CHECK (seat_dependency IN ('requires_base_seat', 'standalone_external_allowed')),
    pool_state         text COLLATE "C" NOT NULL CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended'
    )),
    purchased_seats    integer NOT NULL CHECK (purchased_seats >= 0),
    grace_excess_seats integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats     integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    app_seat_epoch     bigint NOT NULL CHECK (app_seat_epoch >= 1),
    grace_ends_at      timestamptz,
    synced_at          timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, slot_key),
    CONSTRAINT chk_tenant_pool_cap CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
);

ALTER TABLE access.acc_seat_pool_caps ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_seat_pool_caps FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_seat_pool_caps_sel ON access.acc_seat_pool_caps AS PERMISSIVE FOR SELECT TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_pool_caps_ins ON access.acc_seat_pool_caps AS PERMISSIVE FOR INSERT TO crm_core_runtime
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_pool_caps_upd ON access.acc_seat_pool_caps AS PERMISSIVE FOR UPDATE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_pool_caps_del ON access.acc_seat_pool_caps AS PERMISSIVE FOR DELETE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));

CREATE TABLE access.acc_app_seat_assignments (
    id               uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id       uuid NOT NULL,
    user_id          uuid NOT NULL,
    slot_key         text COLLATE "C" NOT NULL,
    cp_allocation_id uuid NOT NULL UNIQUE,
    seat_ordinal     integer NOT NULL CHECK (seat_ordinal >= 1),
    is_pinned        boolean NOT NULL DEFAULT false,
    status           text COLLATE "C" NOT NULL DEFAULT 'active'
        CHECK (status IN ('active', 'blocked_over_quota')),
    custody_proof    bytea NOT NULL,
    signing_kid      text COLLATE "C" NOT NULL,
    assigned_epoch   bigint NOT NULL CHECK (assigned_epoch >= 1),
    assigned_by      uuid NOT NULL,
    assigned_at      timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, slot_key, user_id),
    FOREIGN KEY (account_id, slot_key)
        REFERENCES access.acc_seat_pool_caps (account_id, slot_key)
        ON DELETE RESTRICT
);

CREATE INDEX idx_acc_app_seats_user_lookup
    ON access.acc_app_seat_assignments (account_id, user_id)
    INCLUDE (slot_key, status, seat_ordinal, custody_proof, signing_kid, assigned_epoch);

CREATE INDEX idx_acc_app_seats_slot_priority
    ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC);

ALTER TABLE access.acc_app_seat_assignments ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_app_seat_assignments FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_app_seats_sel ON access.acc_app_seat_assignments AS PERMISSIVE FOR SELECT TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_app_seats_ins ON access.acc_app_seat_assignments AS PERMISSIVE FOR INSERT TO crm_core_runtime
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_app_seats_upd ON access.acc_app_seat_assignments AS PERMISSIVE FOR UPDATE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_app_seats_del ON access.acc_app_seat_assignments AS PERMISSIVE FOR DELETE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));

CREATE TABLE access.acc_seat_mutation_outbox (
    id             uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id     uuid NOT NULL,
    event_type     text COLLATE "C" NOT NULL CHECK (event_type IN (
        'seat.custody.confirmed', 'seat.custody.released', 'seat.custody.transferred'
    )),
    app_seat_epoch bigint NOT NULL,
    payload        jsonb NOT NULL,
    created_at     timestamptz NOT NULL DEFAULT now(),
    dispatched_at  timestamptz
);

ALTER TABLE access.acc_seat_mutation_outbox ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_seat_mutation_outbox FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_seat_outbox_sel ON access.acc_seat_mutation_outbox AS PERMISSIVE FOR SELECT TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_outbox_ins ON access.acc_seat_mutation_outbox AS PERMISSIVE FOR INSERT TO crm_core_runtime
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_outbox_upd ON access.acc_seat_mutation_outbox AS PERMISSIVE FOR UPDATE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY p_acc_seat_outbox_del ON access.acc_seat_mutation_outbox AS PERMISSIVE FOR DELETE TO crm_core_runtime
    USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));

REVOKE ALL ON access.acc_seat_pool_caps, access.acc_app_seat_assignments, access.acc_seat_mutation_outbox FROM PUBLIC;
GRANT SELECT, INSERT, UPDATE, DELETE ON
    access.acc_seat_pool_caps, access.acc_app_seat_assignments, access.acc_seat_mutation_outbox
TO crm_core_runtime;
GRANT SELECT, UPDATE ON access.acc_seat_mutation_outbox TO crm_core_worker;
```

---

### 2.4. Атомарный резерв, `transferAppSeat` при 10/10 и 14-дневный грейс без удаления данных

#### Сериализация и защита от взаимоблокировок (`40P01`)
Во всех операциях Control Plane пулы захватываются в едином каноническом порядке — **`plan:base` всегда первый**, затем лексикографически `COLLATE "C"`:

```sql
SELECT * FROM entitlements.cp_account_seat_pools
 WHERE account_id = $1 AND slot_key = ANY($2)
 ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
 FOR UPDATE;
```

Идемпотентность без холостой перезаписи и сжигания XID опирается на нативный PG 19 `ON CONFLICT DO SELECT`:

```sql
INSERT INTO entitlements.cp_seat_allocations (...)
VALUES (...)
ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE
RETURNING *;
```

#### Протокол без распределённого 2PC (S04 / S05)
1. **Резерв (`Tx0` Wire RPC `POST /internal/v1/central/seats/assign`):** `apps/central` под `FOR UPDATE` проверяет `pool_state = 'active' AND assigned_seats < purchased_seats`, выдаёт 30-секундный лиз `state = 'reserved_lease'`, `seat_ordinal`, Ed25519 `custody_proof` и `app_seat_epoch + 1`.
2. **Локальная запись (`Tx1` в `acc_<hex>`):** `apps/crm` в одной транзакции вставляет строку в `access.acc_app_seat_assignments`, обновляет `access.acc_seat_pool_caps` и кладёт событие `seat.custody.confirmed` в `access.acc_seat_mutation_outbox`.
3. **Подтверждение и реконсиляция:** пост-коммитно обновляется Redis `{ent:<acc>}:seats:<epoch>` и вызывается `confirmSeatLease(allocationId)` (`reserved_lease -> active`). Воркер `reconcileSeatCustody` каждые 5 мин подчищает протухшие `reserved_lease` (возвращая `assigned_seats - 1`) и подтверждает закоммиченные в `acc_<hex>` гранты при сетевых разрывах.

#### Атомарная пересадка `transferAppSeat` при заполненном пуле `10/10`
В одной транзакции Control Plane:
1. Блокирует `plan:base` и `appSlot` (`ORDER BY ... FOR UPDATE`).
2. При `seat_dependency = 'requires_base_seat'` проверяет, что у `toUserId` есть активный `plan:base`.
3. Переводит запись `fromUserId` в `state = 'released'` (`release_reason = 'transferred_to_peer'`).
4. Вставляет запись для `toUserId` с **тем же `seat_ordinal`**, новым Ed25519 `custody_proof` и `app_seat_epoch + 1`.
5. `assigned_seats` остаётся `10/10` (0 мс окна `9/10`, конкурентный запрос не может перехватить место, 0 ложных `402`).

#### Деактивация сотрудника vs Заморозка
- **`org.user.suspended`:** блокирует вход (`rev_epoch++`), но **сохраняет** выданные места (отпуск, больничный, временный блок).
- **`org.user.deactivated`:** запускает сагу `releaseAllUserSeats`, атомарно освобождая `plan:base` и все `app:*` (сжимая `grace_excess_seats` при нахождении пула в грейсе). Попытка одиночно снять `plan:base` при живых `requires_base_seat` модулях отклоняется с `409 entitlements.active_subset_app_seats_attached`.

#### Даунгрейд и храповик вместимости: 14д `grace_over_quota` → Excess-Only Read-Only (0 удалённых данных)
Пример: клиент снижает `app:construction` с `10` до `5` мест при 10 работающих прорабах (`ADR-N23`):
1. **День 0:** в `cp_account_seat_pools` выставляется `purchased_seats = 5`, `grace_excess_seats = 5` (`GREATEST(0, assigned_seats - 5)`), `pool_state = 'grace_over_quota'`, `grace_ends_at = now() + interval '14 days'`. Все 10 прорабов продолжают штатно работать; закрыта только выдача 11-го места.
2. **Самоисцеление (храповик):** при каждом откреплении любого сотрудника `grace_excess_seats` уменьшается на 1; как только `grace_excess_seats = 0`, пул автоматически возвращается в `pool_state = 'active'`.
3. **День 14 (`grace_ends_at` истёк):** если администратор не освободил 5 мест через мастер, воркер сортирует назначения по **`is_pinned DESC, seat_ordinal ASC`**:
   - первые `5` сотрудников (закреплённые + самые ранние ординалы) сохраняют `status = 'active'` и полную запись;
   - **ровно 5 избыточных** переводятся в `status = 'blocked_over_quota'` (`200 OK` на чтение данных, `403 entitlements.over_quota_read_only` на мутации);
   - **удаляется 0 байт данных**. Полный `suspended_readonly` включается только при `purchased_seats = 0` или полной неоплате аккаунта.

#### Контракты Ring 1 (`FlexCrm\Sdk\Entitlements\*`) и N−1 алиас в Ring 0 (`packages/kernel`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entitlements;

use Brick\Math\BigInteger;

enum AccessIntent: string
{
    case Read = 'read';
    case Mutate = 'mutate';
}

enum SeatReleaseReason: string
{
    case AdminManualRevoke = 'admin_manual_revoke';
    case TransferredToPeer = 'transferred_to_peer';
    case UserDeactivated = 'user_deactivated';
    case OverQuotaCleanup = 'over_quota_cleanup';
    case LeaseExpired = 'lease_expired';
}

enum SeatPoolState: string
{
    case Active = 'active';
    case GraceOverQuota = 'grace_over_quota';
    case ReadOnlyOverQuota = 'read_only_over_quota';
    case Suspended = 'suspended';
}

final readonly class AppSeatAccessDecision
{
    public function __construct(
        public bool $allowed,
        public string $slotKey,
        public string $edition,
        public bool $isOverQuotaGrace = false,
        public bool $isReadOnlyDegraded = false,
        public ?string $denialCode = null,
    ) {}
}

final readonly class SeatCustodyGrant
{
    public function __construct(
        public string $allocationId,
        public string $accountId,
        public string $slotKey,
        public string $userId,
        public int $seatOrdinal,
        public int $appSeatEpoch,
        public string $custodyProofBase64Url,
        public string $signingKid,
        public SeatPoolState $poolState = SeatPoolState::Active,
        public int $leaseTtlSeconds = 30,
    ) {}
}

/** Чистое ролевое имя в packages/sdk; в packages/kernel сохраняется N-1 алиас TariffGatePort (ADR-N09). */
interface TariffGate
{
    public function snapshot(string $accountId): VerifiedEntitlementSnapshotV2;
    public function hasFeature(string $accountId, string $canonicalFeatureKey): bool;
    public function requireFeature(string $accountId, string $canonicalFeatureKey): void;
    public function limitValue(string $accountId, string $limitKey): BigInteger;
    public function requireBaseSeat(string $accountId, string $actorId, AccessIntent $intent = AccessIntent::Mutate): void;
    public function requireAppSeat(string $accountId, string $actorId, string $appSlot, AccessIntent $intent = AccessIntent::Mutate): AppSeatAccessDecision;
    public function evaluateAppSeat(string $accountId, string $actorId, string $appSlot, AccessIntent $intent = AccessIntent::Mutate): AppSeatAccessDecision;
}

interface SeatAllocator
{
    #[\NoDiscard('SeatCustodyGrant must be persisted to tenant projection and confirmed')]
    public function assignBaseSeat(string $accountId, string $userId, string $actorId, string $idempotencyKey): SeatCustodyGrant;

    public function releaseBaseSeat(string $accountId, string $userId, string $actorId, SeatReleaseReason $reason, string $idempotencyKey): int;

    #[\NoDiscard('SeatCustodyGrant must be persisted to tenant projection and confirmed')]
    public function assignAppSeat(string $accountId, string $userId, string $appSlot, string $actorId, string $idempotencyKey): SeatCustodyGrant;

    public function releaseAppSeat(string $accountId, string $userId, string $appSlot, string $actorId, SeatReleaseReason $reason, string $idempotencyKey): int;

    #[\NoDiscard('Transferred SeatCustodyGrant must update tenant projection')]
    public function transferAppSeat(string $accountId, string $fromUserId, string $toUserId, string $appSlot, string $actorId, string $idempotencyKey): SeatCustodyGrant;

    public function releaseAllUserSeats(string $accountId, string $userId, string $actorId, string $idempotencyKey): UserDeactivationReleaseSummary;
    public function confirmSeatLease(string $accountId, string $allocationId): void;
    public function reconcileSeatCustody(string $accountId): ReconcileSeatReport;
}
```

#### 10 канонических MCP-инструментов тарифов и биллинга (0 точек, запрет автосписания ИИ-агентом)

| MCP-инструмент | Плоскость | `RO / Destr / Idemp` | Гейт / HITL | Назначение |
|---|---|---|---|---|
| `tariffs_get_catalog` | Central | `true / false / true` | `ai.mcp.enabled` | Каталог `plan:base`, `app:*`, `addon:*`, `pack:*`, `price_bands` и скидок |
| `tariffs_get_subscription_usage` | Central+Tenant | `true / false / true` | `entitlements.subscription.read` | План, цикл, `grace_state`, `purchased/assigned/grace_excess_seats`, остатки |
| `tariffs_calculate_quote` | Central | `true / false / true` | Pure-расчёт | Копеечная смета с co-terming, прорацией и НДС (`TariffQuoteBreakdown`) |
| `tariffs_list_app_seat_assignments` | Tenant | `true / false / true` | `org.seats.read` | Реестр назначений по `slot_key`, `status`, `is_pinned`, `user_id` |
| `tariffs_assign_app_seat` | Tenant↔Central | `false / false / true` | **HITL** (`ConfirmationGate`) | Выдача места `plan:base` / `app:<slug>`, возврат `app_seat_epoch` |
| `tariffs_revoke_app_seat` | Tenant↔Central | `false / true / true` | **HITL** (`ConfirmationGate`) | Снятие лицензии (сжимает `grace_excess_seats`) |
| `tariffs_transfer_app_seat` | Tenant↔Central | `false / false / true` | **HITL** (`ConfirmationGate`) | Атомарный перенос `from_user_id -> to_user_id` (вкл. `10/10`) |
| `tariffs_resolve_over_quota_seats` | Tenant↔Central | `false / true / true` | **HITL** (`ConfirmationGate`) | Массовое открепление выбранных excess-мест для вывода из over-quota |
| `billing_create_amendment_draft` | Central | `false / false / true` | **HITL + No Auto-Charge** | Фиксирует котировку на 15 мин, создаёт черновик счёта и возвращает `checkout_url` |
| `billing_list_invoices` | Central | `true / false / true` | `billing.invoices.read` | Реестр счетов `Billium`, чеков 54-ФЗ, УПД 5.03 и УКД 5.02 |

---

## 3. Точный математический дизайн `TariffPriceCalculator` и оркестрация биллинга

### 3.1. Точная арифметика на `brick/math` (0 `float`, Co-Terming, посекундная прорация)

Все вычисления в `FlexCrm\Modules\Billing` выполняются строго в точных рациональных числах **`Brick\Math\BigRational`** с финальным округлением до целых минорных единиц (копеек, **`Brick\Math\BigInteger`**). Использование `float` / `double` запрещено статическим правилом PHPStan.

#### Шаг 1. Базовая месячная стоимость компонента $M_i(q_i) \in \mathbb{Z}_{\ge 0}$ (копейки без НДС)
Для количества $q_i \in [q_{\min}, q_{\max}]$, абонентской базы $F_i = \text{flat\_fee\_minor}$ и непересекающихся ступеней `cp_price_bands` $[a_b, b_b]$ со ставкой $u_b$:
- **`graduated` (прогрессивная шкала):**
  $$M_{\text{graduated}}(q) = F + \sum_{b:\, a_b \le q} \left(\min(q, b_b) - a_b + 1\right) \cdot u_b$$
- **`flat_unit`:** $M_{\text{flat}}(q) = F + q \cdot u_1$
- **`volume`:** $M_{\text{volume}}(q) = F + q \cdot u_b$ при $q \in [a_b, b_b]$
- **`none`:** $M_{\text{none}} = F$

#### Шаг 2. Дисконтированная стоимость полного цикла $P_{\text{cycle}}(i) \in \mathbb{Q}$ (`BigRational`)
При множителе расчётного цикла $m \in \{1, 3, 12\}$, скидке за бандл вертикалей $d_{\text{bundle}}(i) \in [0, 5000]$ б.п. (на `app:*`: 500 б.п. от 2 вертикалей, 1000 б.п. от 3+) и скидке цикла $d_{\text{cycle}} \in \{0, 500, 1500\}$ б.п.:
$$P_{\text{cycle}}(i) = M_i(q_i) \cdot m \cdot \frac{10000 - d_{\text{bundle}}(i)}{10000} \cdot \frac{10000 - d_{\text{cycle}}}{10000}$$

#### Шаг 3. Co-Terming и посекундная прорация
Все подписки аккаунта выравниваются на единую дату цикла `anchor_at` (`[T_start, T_end)`). При изменении конфигурации в момент $t_{\text{eff}} \in [T_{\text{start}}, T_{\text{end}})$:
$$f_{\text{rem}} = \frac{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(t_{\text{eff}})}{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(T_{\text{start}})} \in \mathbb{Q} \cap (0, 1]$$

- Для компонентов **`ratable_over_period`** формируются прорационные строки с `discountable = false` (исключая двойное применение промо-купонов):
  - **Кредит неиспользованного времени:** $x_i^{\text{credit}} = - D_{\text{billed}, i} \cdot f_{\text{rem}}$, строго от фактически оплаченного/выставленного дебета (если предыдущий счёт не оплачен — он аннулируется `void`, без кредитования неоплаченного периода).
  - **Новый дебет:** $x_i^{\text{debit}} = + P_{\text{cycle}}^{\text{new}}(i) \cdot f_{\text{rem}}$.
- Для расходуемых пакетов **`upon_consumption`** (`pack:ai_credits_1m`) прорация **не применяется**: $x_i = + P_{\text{cycle}}^{\text{new}}(i)$.

#### Шаг 4. Знаковое распределение копеек методом наибольших остатков Гамильтона (`0` копеек дрейфа)
Для вектора рациональных строк $x_i = n_i / d_i \in \mathbb{Q}$ ($d_i > 0$, $i = 1 \dots m$):
1. Вычисляется точный итог нетто:
   $$T_{\text{net}} = \operatorname{round\_half\_up}\left(\sum_{i=1}^m x_i\right) \in \mathbb{Z}$$
2. Поскольку `BigInteger::quotientAndRemainder($n, $d)` усекает частное к нулю (а не к $-\infty$), для каждой строки вычисляется точный **математический пол к $-\infty$**:
   - $[q_i, r_i] = \text{quotientAndRemainder}(n_i, d_i)$;
   - если $n_i < 0$ и $r_i \neq 0$, то $\lfloor x_i \rfloor = q_i - 1$ и неотрицательный дробный остаток $\rho_i = \frac{r_i + d_i}{d_i} \in (0, 1)$;
   - иначе $\lfloor x_i \rfloor = q_i$ и $\rho_i = \frac{r_i}{d_i} \in [0, 1)$.
3. Дефицит $K = T_{\text{net}} - \sum_{i=1}^m \lfloor x_i \rfloor \in \{0 \dots m\}$ распределяется по **$+1$ копейке** первым $K$ строкам, отсортированным по убыванию детерминированного ключа **`(\rho_i, |x_i|, lineKey)`**.
4. **НДС 22% (ОСНО с 01.01.2026 по 425-ФЗ, а также УСН 5% / 7%):** вычисляется итоговый налог $T_{\text{vat}} = \operatorname{round\_half\_up}\left(T_{\text{net}}^{\text{taxable}} \cdot \frac{\text{rate}}{100}\right)$ и распределяется по облагаемым строкам тем же методом Гамильтона от рациональных значений $v_i = \text{net}_i \cdot \frac{\text{rate}}{100}$.

Гарантируемые бухгалтерские инварианты для ФЛК XML **УПД 5.03** и чеков **54-ФЗ**:
$$\sum_{i=1}^m \text{net}_i = T_{\text{net}}, \qquad \sum_{i=1}^m \text{vat}_i = T_{\text{vat}}, \qquad \forall i:\ \text{gross}_i = \text{net}_i + \text{vat}_i$$

#### Контрольный вектор верификации (эталонный unit-тест `TariffPriceCalculator`)
**Сценарий:** mid-cycle апгрейд на 15-й день расчётного периода, $f_{\text{rem}} = \frac{3331}{6480}$, режим `vat_22` (22%), 5 прорационных строк (кредит прежних позиций + дебет новых позиций):
- При наивном построчном `ROUND_HALF_UP` сумма 5 строк нетто даёт **`1 855 697` коп.** (**+1 коп. дрейфа** относительно точной суммы $\sum x_i$).
- При методе Гамильтона `MoneyAmount::allocateSignedRationals`:
  - $\sum \lfloor x_i \rfloor = 1\,855\,693$ коп., точный итог $T_{\text{net}} = 1\,855\,696$ коп. $\Rightarrow K = 3$.
  - Топ-3 дробных остатка $\rho_i$ среди 5 строк: **`79/81`**, **`68/81`**, **`50/81`** — именно этим 3 строкам добавляется по `+1` коп.
  - Итог нетто: **`1 855 696` коп.** (0 коп. дрейфа).
  - НДС 22%: $\operatorname{round\_half\_up}(1\,855\,696 \times 22 / 100) = \operatorname{round\_half\_up}(408\,253{,}12) =$ **`408 253` коп.**, распределяется по 5 строкам методом Гамильтона так, что $\sum \text{vat}_i = 408\,253$.
  - Итог брутто к оплате: **`2 263 949` коп.** (`22 639,49 ₽`).

#### Фиксация котировки (15-минутный `quote_jcs_hash`)
Вызов `calculate($request)` с `lockQuote: true` записывает строку в `entitlements.cp_pricing_quotes` с `expires_at = now() + 15 minutes`, `base_revision_id` текущей ревизии подписки и **`quote_jcs_hash = SHA-256(RFC8785-JCS(canonicalQuotePayload))`**. При оформлении заказа `consumeLockedQuote($quoteId, $accountId, $expectedJcsHash)` атомарно (`UPDATE ... WHERE status = 'locked' AND expires_at > now() AND quote_jcs_hash = $hash AND base_revision_id = $currentRev`) переводит котировку в `consumed` либо бросает `409 billing.pricing_quote_expired_or_stale`.

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Contracts;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use DateTimeImmutable;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
}

enum TaxRegime: string
{
    case VatExempt149_2_26 = 'vat_exempt_149_2_26'; // Без НДС (Реестр ПО РФ, пп. 26 п. 2 ст. 149 НК РФ)
    case Vat22 = 'vat_22';                         // ОСНО 22% (с 01.01.2026, 425-ФЗ)
    case Vat0 = 'vat_0';                           // Экспорт 0%
    case UsnNoVat = 'usn_no_vat';                  // УСН освобождение
    case UsnVat5 = 'usn_vat_5';                    // УСН 5%
    case UsnVat7 = 'usn_vat_7';                    // УСН 7%
}

final readonly class MoneyAmount
{
    public function __construct(
        public BigInteger $minor,
        public string $currency = 'RUB',
    ) {}

    /**
     * Знаковое распределение рациональных сумм методом наибольших остатков Гамильтона.
     *
     * @param array<string, BigRational> $signedRationalMinorByKey
     * @return array<string, self>
     */
    #[\NoDiscard]
    public static function allocateSignedRationals(
        array $signedRationalMinorByKey,
        string $currency = 'RUB',
    ): array {
        if ($signedRationalMinorByKey === []) {
            return [];
        }
        $sum = BigRational::zero();
        $floors = [];
        $remainders = [];
        foreach ($signedRationalMinorByKey as $key => $value) {
            $sum = $sum->plus($value);
            $floor = $value->toBigInteger(RoundingMode::Floor);
            $floors[$key] = $floor;
            $remainders[$key] = $value->minus(BigRational::of($floor));
        }
        $targetTotal = $sum->toBigInteger(RoundingMode::HalfEven);
        $floorSum = BigInteger::zero();
        foreach ($floors as $floor) {
            $floorSum = $floorSum->plus($floor);
        }
        $shortfall = $targetTotal->minus($floorSum)->toInt();
        $keys = array_keys($signedRationalMinorByKey);
        usort($keys, static function (string $a, string $b) use ($remainders): int {
            $cmp = $remainders[$b]->compareTo($remainders[$a]);
            return $cmp !== 0 ? $cmp : ($a <=> $b);
        });
        for ($i = 0; $i < $shortfall; $i++) {
            $k = $keys[$i];
            $floors[$k] = $floors[$k]->plus(1);
        }
        $result = [];
        foreach ($signedRationalMinorByKey as $key => $_) {
            $result[$key] = new self($floors[$key], $currency);
        }
        return $result;
    }
}

interface TariffPriceCalculator
{
    #[\NoDiscard]
    public function calculate(TariffQuoteRequest $request): TariffQuoteBreakdown;

    #[\NoDiscard]
    public function consumeLockedQuote(
        string $quoteId,
        string $accountId,
        string $expectedJcsHash,
    ): TariffQuoteBreakdown;
}
```

---

### 3.2. Оркестрация `Tariffler` + `Commerz` + `Billium` + `ControLLM` (реальные SPI)

Модуль **`modules/central/Billing`** (`FlexCrm\Modules\Billing\`, заменяющий `SaasBilling` по `ADR-N08`) снимает заглушку `funding_mode === 'pre_billing_stub'` и связывает четыре частных вендорных движка через их реальные SPI без загрузки вендорных миграций (**S21**):

```mermaid
flowchart LR
    CALC["TariffPriceCalculator<br/>(brick/math, Гамильтон,<br/>15-мин quote_jcs_hash)"] --> CMZ["Commerz<br/>Каталог SKU, B2B Quotes,<br/>Multi-Seller order_groups<br/>(без commerz-subscriptions)"]
    CMZ --> BLM["Billium<br/>AR-инвойсы, Dunning,<br/>УПД 5.03 / УКД 5.02, 54-ФЗ"]
    BLM -- "payment.settled /<br/>net_terms.authorized" --> TRF["Tariffler<br/>trf_grants, revisions,<br/>EntitlementSnapshot v2"]
    BLM -- "pack:ai_credits_1m<br/>(upon_consumption)" --> CLLM["ControLLM<br/>AI-кредиты и rate cards"]
    BLM -- "Outbox:<br/>SubledgerJournalReadyV1" --> IFINA["iFina (aifina)<br/>Главная книга и сверки"]
```

| Вендорный пакет | Реальные используемые SPI (из `01-live-private-vendor-spi-catalog.md`) | Ответственность в `modules/central/Billing` |
|---|---|---|
| **`axiomasoft/tariffler` + `tariffler-quotas` + `tariffler-sponsorship`** | `Tariffler\Core\Contracts\AuthorityVerifier`, `CoverageContributor`, `FeatureEvaluator`; `Tariffler\Quotas\Contracts\BillableFeed`, `BillingRouteSupport`, `DeliveryEvidence`, `MeterDefinition` | Владение подписками, грантами (`trf_grants`), ревизиями (`trf_assignment_revisions`), 14-дневным триалом (`funding_mode = 'trial_sponsored'`), заморозкой гранта (`trf_grant_freezes`) и генерацией подписанного Ed25519 `EntitlementSnapshot v2`. Коннект строго `'control_plane'` (исправлен баг `'central'`). |
| **`axiomasoft/commerz` + `catalog`, `pricing`, `promotions`, `sales`, `b2b`** *(БЕЗ `commerz-subscriptions`!)* | `Commerz\Catalog\Products\Contracts\Products`, `Variants`, `StorefrontProjection`; `Commerz\Ports\Prices\Contracts\PriceResolver`, `DigitalDeliveryPort`; `Commerz\B2b\Quotes\Contracts\B2bQuotes`, `OrderPlacementPort`, `CreditAccounts`, `CreditLimitValidator`; `Commerz\Outbox\Contracts\Outbox` | Витрина SKU, корзина апгрейда, промо-коды (строго `discountable = true` — не применяются к прорационным строкам), B2B-согласования и Multi-Seller расщепление (`OrderGroup #1`: FlexCRM + 1st-party вертикали + `iFina`; `OrderGroup #2..N`: партнёры с комиссией `PlatformFeeMinor = round(LineNetMinor * RevenueShareBps / 10000)`, `PartnerNetMinor = LineNetMinor - PlatformFeeMinor`). |
| **`axiomasoft/billium-core` + `ledger`, `rating`, `schedule`, `documents`, `execution`, `collection`** | `Billium\Contracts\Contracts\MoneyMath`; `Billium\Core\Contracts\Runner\OperationRunner`; `Billium\Documents\Contracts\DocumentFinalizationService`, `DocumentCorrectionService`, `DocumentTaxArithmetic`, `DocumentTaxSnapshotPort`, `LegalDocumentIssuer`; `Billium\Collection\Contracts\DunningCaseService`, `DunningPolicyService`, `ConsentBindingService`; `Billium\Execution\Contracts\AuthorizationCommands`, `DispatchEgress`, `CallbackCustody` | AR-биллинг (`billium_ar` и `billium_b2b_net_terms`), платежи и dunning. При просрочке B2B-счёта за mid-cycle аддон откатывается **только ревизия этого аддона** в `trf_assignment_revisions`, базовые 100 мест не страдают. Все таблицы `billium_*` защищены `FORCE RLS` без `SUPERUSER`/`BYPASSRLS` у роли `cp_runtime`. |
| **`axiomasoft/controllm` + `controllm-tariffler`** | `ControLLM\Contracts\Contracts\IssuerSignatureVerifier`, `QuotaDebitPort`, `RateCardRepository`, `ReceiptPolicy`, `UsageNormalizer`; `ControLLM\Tariffler\TarifflerScopeResolver` | Начисление и 2-фазное списание расходуемых пакетов `pack:ai_credits_1m` (`upon_consumption`), сверка остатка перед возвратом средств. |

#### Налоговые, фискальные (54-ФЗ) и ЭДО требования РФ (2026)
- **Реестр ПО РФ (пп. 26 п. 2 ст. 149 НК РФ):** лицензии `plan:base`, `app:*`, `addon:*` идут со ставкой **«Без НДС»** (`vat_exempt_149_2_26`); в предмете SKU запрещены формулировки «техническая поддержка» / «внедрение» (они выделяются отдельной строкой с **`vat_22`** по 425-ФЗ).
- **ККТ 54-ФЗ (ФФД 1.2):** B2B-безнал по счёту юрлица/ИП освобождён от ККТ (п. 9 ст. 2 54-ФЗ). Карта/СБП формируют чек `Предоплата 100%` при оплате $\to$ закрывающий чек `Полный расчёт` (тег 1215) в конце периода. При прорационном кредите на внутренний баланс чек не бьётся; `Возврат прихода` выполняется строго после заморозки гранта `trf_grant_freezes` и сверки остатка кредитов `ControLLM`.
- **ЭДО:** формализованные **УПД 5.03** (приказ ФНС № ЕД-7-26/970@ со строкой 5б: статус 1 с НДС / статус 2 без НДС) и **УКД 5.02** (приказ ФНС № ЕД-1-26/29@).

---

## 4. Трёхуровневая расширяемость `VerticalHost SDK` и бесшовное встраивание `iFina` (`aifina`)

### 4.1. Три уровня поставки и критерий выбора

| Параметр | Tier 1: `blueprint_pack` | Tier 2: `native_vertical` (1st-Party) | Tier 3: `external_app` (`3A: first_party_sibling` / `3B: verified_partner`) |
|---|---|---|---|
| **Эталонные продукты** | Автосервис, юр. бюро, салон, ремонт | `Construction` (`vert_construction`), `Hospitality` (`vert_hospitality`), `Accounting` (`vert_accounting`), `Clinic` (`vert_clinic`) | **3A (`first_party_sibling`):** **`iFina`** (тех. slug **`aifina`**, слот `app:accounting`). **3B (`verified_partner`):** телефония, скоринг, ОТА |
| **Артефакт** | JSON-манифест + `SmartProcesses` + воронки + роботы + Typst `.typ` (**0 строк PHP**) | PHP 8.6 модуль `modules/verticals/<Vertical>` (`FlexCrm\Verticals\<Vertical>\`) + offline SchemaSet `vert-<slug>` | Автономный сервис на отдельной БД + `AppPlacements` (`declarative_sdui` / `sandboxed_frame` / MCP Apps `ui://`) + `FederatedModule` |
| **Хранение данных** | Штатные таблицы `smart_process.*` в `acc_<hex>` | Выделенная PG 19 схема **`vert_<slug>`** в `acc_<hex>` (в Golden Template, `FORCE RLS`, **0 cross-schema FK**) | **Собственная изолированная БД** сервиса (у `iFina` — своя БД, 0 прямых коннектов из CRM) + ссылки `EntityRef` |
| **Runtime DDL** | **0** (`INSERT` метаданных + 3-way SHA-256) | **0** (схемы раскатаны при деплое; установка пишет только сиды) | **0** (регистрация OAuth 2.1 / mTLS, подписок `Proxyma` и федеративного MCP) |
| **Инварианты БД** | Валидации `SmartProcesses` + leakproof slots | Вся мощь PG 19 (`EXCLUDE USING gist`, `WITHOUT OVERLAPS`, `ltree`, `bigint` Ledger) | Внутри собственной СУБД сервиса (`iFina` GL/Subledger) |

**Критерий эскалации `blueprint_pack` → `native_vertical`:** решение остаётся на Tier 1, если достаточно карточек, стадий Канбана, роботов, согласований и печатных форм Typst. Переход в Tier 2 оправдан, только если требуется хотя бы одно из трёх: (1) жёсткие реляционные ограничения PG 19 (`EXCLUDE USING gist`, `WITHOUT OVERLAPS`, `ltree`, ledger); (2) тяжёлые доменные валидаторы (`AgentHub::SmetaValidator` 421/пр, XML ФНС 691@/970@, ОТА); (3) внешний портал `per_seat_standalone` (`assigned_object`) либо высокоплотный нативный холст. Отдельный крупный продукт на собственной БД (`iFina`) подключается как **Tier 3A `first_party_sibling`**.

---

### 4.2. Единая схема манифеста `app-manifest.v2.schema.json`

Схема объединяет требования `VerticalHost SDK` и `AppPlacements` / `Marketplace` (`CF-12`, `C7`, `ADR-N24`):

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://schemas.flex1.ru/contracts/_shared/app-manifest.v2.schema.json",
  "title": "FlexCRM Unified Vertical & App Manifest v2",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "manifest_schema_version", "app_code", "slug", "version",
    "delivery_tier", "trust_tier", "tariff_slot", "licensing",
    "display", "permissions", "entity_types", "operations"
  ],
  "properties": {
    "manifest_schema_version": { "const": "2.0" },
    "app_code": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,31}\\.[a-z][a-z0-9_]{1,47}$" },
    "slug": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,30}$" },
    "version": { "type": "string", "pattern": "^(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\\.(0|[1-9]\\d*)(-[0-9A-Za-z.-]+)?$" },
    "delivery_tier": { "type": "string", "enum": ["blueprint_pack", "native_vertical", "external_app"] },
    "trust_tier": { "type": "string", "enum": ["first_party_native", "first_party_sibling", "verified_partner"] },
    "tariff_slot": { "type": "string", "pattern": "^(plan:base|app:[a-z0-9_]{2,31})$" },
    "companion_external_slot": { "type": ["string", "null"], "pattern": "^app:[a-z0-9_]{2,31}_external$" },
    "rest_prefix": { "type": ["string", "null"], "pattern": "^/api/v1/apps/[a-z][a-z0-9-]{1,30}$" },
    "display": {
      "type": "object",
      "additionalProperties": false,
      "required": ["title_i18n_key", "category", "icon"],
      "properties": {
        "title_i18n_key": { "type": "string" },
        "description_i18n_key": { "type": "string" },
        "category": {
          "type": "string",
          "enum": ["construction", "hospitality", "finance_accounting", "healthcare", "real_estate", "logistics", "services"]
        },
        "icon": { "type": "string", "maxLength": 64 }
      }
    },
    "licensing": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mode", "min_seats", "grace_period_days", "owner_bypass_forbidden"],
      "properties": {
        "mode": {
          "type": "string",
          "enum": ["free", "included_in_tariff", "per_seat_subset", "per_seat_standalone", "account_flat", "hybrid_base_plus_seats"]
        },
        "min_seats": { "type": "integer", "minimum": 0 },
        "max_seats": { "type": ["integer", "null"], "minimum": 1 },
        "grace_period_days": { "type": "integer", "minimum": 0, "maximum": 90, "default": 14 },
        "owner_bypass_forbidden": { "const": true }
      }
    },
    "database": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["schema_name", "schema_set_name", "table_prefix", "rls_posture", "zero_runtime_ddl"],
      "properties": {
        "schema_name": { "type": "string", "pattern": "^vert_[a-z][a-z0-9_]{1,30}$" },
        "schema_set_name": { "type": "string", "pattern": "^vert-[a-z][a-z0-9-]{1,30}$" },
        "table_prefix": { "type": "string", "pattern": "^[a-z]{3,6}_$" },
        "rls_posture": { "const": "enable_force_rls_4_permissive_4_restrictive" },
        "zero_runtime_ddl": { "const": true },
        "required_pg_extensions": {
          "type": "array",
          "items": { "type": "string", "enum": ["btree_gist", "ltree", "pgcrypto"] },
          "default": []
        }
      }
    },
    "php_entrypoints": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["module_class", "packman_adapter_class", "composition_over_inheritance"],
      "properties": {
        "module_class": { "type": "string", "pattern": "^FlexCrm\\\\Verticals\\\\[A-Z][A-Za-z0-9]*\\\\.+Module$" },
        "packman_adapter_class": { "type": "string" },
        "composition_over_inheritance": { "const": true }
      }
    },
    "permissions": {
      "type": "object",
      "additionalProperties": false,
      "required": ["requires_app_seat", "catalog", "role_presets"],
      "properties": {
        "requires_app_seat": { "type": "boolean" },
        "catalog": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["key", "scope_support", "fls_fields"],
            "properties": {
              "key": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$" },
              "scope_support": {
                "type": "array",
                "items": { "type": "string", "enum": ["own", "coassignee", "department", "department_tree", "company", "holding_subtree", "holding_all", "assigned_object"] }
              },
              "fls_fields": { "type": "array", "items": { "type": "string" } }
            }
          }
        },
        "role_presets": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["key", "seat_kind", "grants"],
            "properties": {
              "key": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$" },
              "seat_kind": { "type": "string", "enum": ["internal_crm_user", "external_standalone"] },
              "grants": { "type": "array", "items": { "type": "string" } }
            }
          }
        }
      }
    },
    "entity_types": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["type_key", "acl_authority_permission", "drive_profile", "discussion_profile", "privacy_retention"],
        "properties": {
          "type_key": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,23}\\.[a-z][a-z0-9_]{1,39}$" },
          "acl_authority_permission": { "type": "string" },
          "searchable": { "type": "boolean", "default": true },
          "auditable": { "type": "boolean", "default": true },
          "supports_saved_views": { "type": "boolean", "default": true },
          "supports_approvals": { "type": "boolean", "default": false },
          "drive_profile": { "type": ["object", "null"] },
          "discussion_profile": { "type": ["object", "null"] },
          "privacy_retention": {
            "type": "object",
            "additionalProperties": false,
            "required": ["erasure_strategy", "statutory_retention_days"],
            "properties": {
              "erasure_strategy": { "type": "string", "enum": ["cascade_delete", "pseudonymize_pii_keep_ledger", "immutable_statutory_hold"] },
              "statutory_retention_days": { "type": "integer", "minimum": 0 }
            }
          }
        }
      }
    },
    "operations": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mcp_protocol_revision", "mcp_tools"],
      "properties": {
        "mcp_protocol_revision": { "const": "2026-03-26" },
        "mcp_tools": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["name", "required_permission", "read_only", "destructive", "idempotent", "boundary_free_w9"],
            "properties": {
              "name": { "type": "string", "pattern": "^(?!mcp__)[a-z][a-z0-9_]{2,63}$" },
              "required_permission": { "type": "string" },
              "read_only": { "type": "boolean" },
              "destructive": { "type": "boolean" },
              "idempotent": { "type": "boolean" },
              "boundary_free_w9": { "const": true },
              "ui_resource_uri": { "type": ["string", "null"], "pattern": "^ui://[a-z0-9_.-]+/[a-z0-9_./-]+$" }
            }
          }
        }
      }
    },
    "placements": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["placement_code", "slot", "i18n_title_key", "render_mode", "access_gate"],
        "properties": {
          "placement_code": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,47}$" },
          "slot": {
            "type": "string",
            "enum": [
              "entity.card.tab", "entity.card.sidebar", "board.toolbar.action",
              "navigation.sidebar.item", "settings.module.panel",
              "automation.robot.provider", "messenger.slash_command", "mcp.toolset"
            ]
          },
          "i18n_title_key": { "type": "string" },
          "icon": { "type": "string", "maxLength": 64 },
          "priority": { "type": "integer", "minimum": 0, "maximum": 1000, "default": 100 },
          "target_filter": { "type": "object" },
          "access_gate": {
            "type": "object",
            "additionalProperties": false,
            "required": ["require_app_seat", "required_capabilities"],
            "properties": {
              "require_app_seat": { "type": "boolean", "default": true },
              "required_capabilities": { "type": "array", "items": { "type": "string" } },
              "min_tariff_feature": { "type": "string" }
            }
          },
          "render_mode": {
            "type": "string",
            "enum": ["declarative_sdui", "native_packman_panel", "sandboxed_frame", "headless_action"]
          },
          "sdui_source": { "type": "object" },
          "frame_source": { "type": "object" },
          "robot_spec": { "type": "object" },
          "slash_command_spec": { "type": "object" }
        }
      },
      "default": []
    },
    "event_wiring": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "publishes_core_contracts": { "type": "array", "items": { "type": "string" }, "default": [] },
        "subscribes_core_contracts": { "type": "array", "items": { "type": "string" }, "default": [] }
      }
    },
    "blueprint_pack": { "type": ["object", "null"] },
    "external_runtime": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["auth_strategy", "webhook_endpoint_profile", "external_mcp"],
      "properties": {
        "auth_strategy": {
          "type": "string",
          "enum": ["oauth2_1_pkce_rfc8707", "mtls_hmac_proxyma", "ed25519_sibling_assertion"]
        },
        "webhook_endpoint_profile": { "type": "string" },
        "pii_policy": {
          "type": "string",
          "enum": ["mask_strict_152fz", "deny_pii_fields", "certified_ru_processor_dpa"],
          "default": "mask_strict_152fz"
        },
        "external_mcp": {
          "type": ["object", "null"],
          "additionalProperties": false,
          "required": ["transport", "endpoint_url", "resource_indicator", "namespace_prefix", "pinned_tools"],
          "properties": {
            "transport": { "const": "streamable_http" },
            "endpoint_url": { "type": "string", "format": "uri", "pattern": "^https://" },
            "resource_indicator": { "type": "string", "format": "uri" },
            "namespace_prefix": { "type": "string", "pattern": "^(aifina|ext_[a-z0-9_]+)$" },
            "max_call_timeout_ms": { "type": "integer", "minimum": 1000, "maximum": 25000, "default": 10000 },
            "pinned_tools": {
              "type": "array",
              "minItems": 1,
              "maxItems": 32,
              "items": {
                "type": "object",
                "additionalProperties": false,
                "required": ["name", "schema_sha256", "effective_hitl_policy"],
                "properties": {
                  "name": { "type": "string", "pattern": "^(?!mcp__)[a-z][a-z0-9_]{2,63}$" },
                  "schema_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
                  "declared_read_only": { "type": "boolean", "default": false },
                  "effective_hitl_policy": {
                    "type": "string",
                    "enum": ["always_confirm", "confirm_on_write", "auto_read_only_verified"]
                  }
                }
              }
            }
          }
        }
      }
    }
  },
  "allOf": [
    {
      "if": { "properties": { "delivery_tier": { "const": "native_vertical" } } },
      "then": { "required": ["database", "php_entrypoints", "rest_prefix"] }
    },
    {
      "if": { "properties": { "delivery_tier": { "const": "blueprint_pack" } } },
      "then": { "required": ["blueprint_pack"] }
    },
    {
      "if": { "properties": { "delivery_tier": { "const": "external_app" } } },
      "then": { "required": ["external_runtime"] }
    }
  ]
}
```

---

### 4.3. Tier 2 `NativeVertical`: композиция с реальным `Packman`, Zero-DDL, 4+4 RLS и 10 контуров ядра

#### Композиция с реальными SPI `Packman\*` (0 `extends`!)
Вертикаль в `modules/verticals/<Vertical>` реализует чистый Ring 1 контракт **`FlexCrm\Sdk\Verticals\VerticalModule`** и подключается к реальному движку `axiomasoft/packman-modules` + `axiomasoft/packman-panels` **строго через адаптер композиции** (`FlexCrm\Modules\VerticalHost\Infrastructure\Packman\PackmanVerticalAdapter`):
- `Packman\Modules\Contracts\Definition\ModuleRegistrar` — регистрация AOT-скомпилированного дескриптора вертикали из `bootstrap/cache/verticals.php`;
- `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate` — связывает активацию модуля в Packman с проверкой Ed25519 `TariffGate` + `mod.installed_apps`;
- `Packman\Modules\Contracts\Lifecycle\EnableHook`, `DisableHook`, `UpgradeHook`, `PurgeHook` — делегируют в `VerticalLifecycleHook` (3-way SHA-256 сидинг в `mod.seeded_artifacts`, 0 DDL, проверка `inspectPurgeBlockers()` по 402-ФЗ/323-ФЗ);
- `Packman\Modules\Contracts\Entities\EntityRegistryHook` — автоподключение `VerticalEntityTypeContributor` в 10 контуров ядра;
- `Packman\Panels\Contracts\Registry\PanelPlugin` + `Packman\Panels\Contracts\Admission\PanelAdmissionGate` — монтирование `native_packman_panel` слотов с проверкой `AppSeat`.

PHPStan-правило `ForbidVerticalInheritanceAndCrossImportRule` (`->nonIgnorable()`) и Deptrac 3.0 (`--report-uncovered --fail-on-uncovered`) запрещают наследование от `Packman\*` / `FlexCrm\*`, прямые импорты `Vertical -> Vertical` и обращение ядра к `FlexCrm\Verticals\*`.

#### Единые таблицы инсталляций (`mod.*`) и 4+4 RLS на таблицах `vert_<slug>.*`
В tenant-БД `acc_<hex>` (схема **`mod`**, роль `crm_core_runtime`) хранятся единые таблицы жизненного цикла всех 3 уровней (`blueprint_pack`, `native_vertical`, `external_app`):
- **`mod.installed_apps`** (объединяет `delivery_tier`, `trust_tier`, `tariff_slot`, `lifecycle_state`, `installed_version`, `seed_checksum_sha256`, `service_principal_id`, `webhook_secret_enc`, `webhook_prev_secret_enc`, `offboard_archive_s3_uri`, `purge_eligible_after`, `manifest_snapshot`);
- **`mod.seeded_artifacts`** (3-way SHA-256 merge при апгрейде: `vendor_payload_sha256` vs `current_payload_sha256`);
- **`mod.lifecycle_events`** (идемпотентный аудит переходов `available -> provisioning_seed -> active <-> grace_over_quota -> suspended_readonly -> offboarding_export -> archived_pending_purge -> purged`).

На **каждой** таблице нативной схемы `vert_<slug>.*` применяются **8 политик** (4 `PERMISSIVE` оргструктурной изоляции + 4 `RESTRICTIVE` гейта активной вертикали и `AppSeat`, с `InitPlan` `(SELECT ...)` и префиксом `flexcrm.*`):

```sql
ALTER TABLE vert_construction.cns_sites ENABLE ROW LEVEL SECURITY;
ALTER TABLE vert_construction.cns_sites FORCE ROW LEVEL SECURITY;

-- 4 PERMISSIVE политики (тенант + видимые компании холдинга)
CREATE POLICY p_cns_sites_org_sel ON vert_construction.cns_sites AS PERMISSIVE FOR SELECT TO crm_core_runtime
    USING (
        account_id = (SELECT access.ctx_account_id())
        AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
    );
CREATE POLICY p_cns_sites_org_ins ON vert_construction.cns_sites AS PERMISSIVE FOR INSERT TO crm_core_runtime
    WITH CHECK (
        account_id = (SELECT access.ctx_account_id())
        AND company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
    );
CREATE POLICY p_cns_sites_org_upd ON vert_construction.cns_sites AS PERMISSIVE FOR UPDATE TO crm_core_runtime
    USING (
        account_id = (SELECT access.ctx_account_id())
        AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
    )
    WITH CHECK (
        account_id = (SELECT access.ctx_account_id())
        AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
    );
CREATE POLICY p_cns_sites_org_del ON vert_construction.cns_sites AS PERMISSIVE FOR DELETE TO crm_core_runtime
    USING (
        account_id = (SELECT access.ctx_account_id())
        AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
    );

-- 4 RESTRICTIVE политики (гейт AppSeat + лицензии на уровне ядра PG 19)
CREATE POLICY r_cns_sites_vert_sel ON vert_construction.cns_sites AS RESTRICTIVE FOR SELECT TO crm_core_runtime
    USING ('construction' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.read_verticals', true), ''), ','))));
CREATE POLICY r_cns_sites_vert_ins ON vert_construction.cns_sites AS RESTRICTIVE FOR INSERT TO crm_core_runtime
    WITH CHECK ('construction' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.write_verticals', true), ''), ','))));
CREATE POLICY r_cns_sites_vert_upd ON vert_construction.cns_sites AS RESTRICTIVE FOR UPDATE TO crm_core_runtime
    USING ('construction' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.write_verticals', true), ''), ','))))
    WITH CHECK ('construction' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.write_verticals', true), ''), ','))));
CREATE POLICY r_cns_sites_vert_del ON vert_construction.cns_sites AS RESTRICTIVE FOR DELETE TO crm_core_runtime
    USING ('construction' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.write_verticals', true), ''), ','))));
```

#### Сквозная автопроводка в 10 контуров ядра и кросс-вертикальный Outbox
Регистрация `VerticalEntityTypeContributor` (`typeKey = '<slug>.<entity>'`, напр. `construction.site`, `hospitality.reservation`, **без** утечки префикса `vert_`) автоматически без правок ядра подключает: (1) `EntityAuthority`, (2) `Vaulter` (`DriveProfile` + `LegalHoldPolicy`), (3) `Chatom` (`DiscussionProfile` + `RedactedEntityBadge` для коллег без места), (4) `SocKit`, (5) `Relations`, (6) `Tasks`, (7) `Workflows/Approvals`, (8) `SavedViews`, (9) `GlobalSearch`, (10) `Audit` + оркестратор 152-ФЗ (`PrivacyRetentionSpec`: `cascade_delete` vs `pseudonymize_pii_keep_ledger` vs `immutable_statutory_hold` 402-ФЗ/323-ФЗ).

Взаимодействие между вертикалями (например, `Construction` КС-2 или `Hospitality` фолио → `Accounting` / `iFina`) идёт **строго через нейтральные Outbox-контракты** в `FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1` (`core.finance.document_ready.v1`, все суммы в `int` minor units, количества в строковом `numeric(18,6)` `quantityFixed6`, 0 `float`).

#### Эталоны нативных вертикалей (PG 19)
- **`Construction`** (`modules/verticals/Construction`, `vert_construction`, `cns_*`, слоты `app:construction` + `app:construction_external`): объекты на `ltree`, сметы (`AgentHub::SmetaValidator` по 421/пр в `bwrap`), акты КС-2/КС-3 (ФНС 691@ через `Proxyma`), MCP: `construction_list_sites`, `construction_validate_estimate_421pr`, `construction_generate_ks2_ks3`.
- **`Hospitality`** (`modules/verticals/Hospitality`, `vert_hospitality`, `htl_*`, слот `app:hospitality`): темпоральный `PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)` на `htl_seasonal_rates` + частичный `EXCLUDE USING gist (company_id WITH =, room_id WITH =, stay_period WITH &&) WHERE (room_id IS NOT NULL AND status NOT IN ('cancelled', 'no_show', 'voided'))` на `htl_reservations` (обходит ограничение PG 19 `WITHOUT OVERLAPS` без `WHERE` и закрывает covert channel между компаниями холдинга), MCP: `hospitality_check_availability` (`ui://hospitality/v1.0.0/chessboard.html`), `hospitality_create_booking`, `hospitality_checkout_folio`.
- **`Accounting`** (`modules/verticals/Accounting`, `vert_accounting`, `acc_*`, слот `app:accounting`): закрытый CRM-контур первички и УПД 5.03 на 2 бухгалтера с хранением УКЭП XML под `statutory_402fz` + бесшовная федерация с `iFina`.

---

### 4.4. Полная архитектура бесшовного встраивания `iFina` (`aifina`, `trust_tier: first_party_sibling`)

Собственная финансово-учётная система **`iFina`** (технический slug **`aifina`**, `app_code = 'axiomasoft.aifina'`, `delivery_tier = 'external_app'`, **`trust_tier = 'first_party_sibling'`**, лицензионный слот **`app:accounting`**) работает на **собственной изолированной СУБД PostgreSQL** и встраивается под **единую визуальную, навигационную, ролевую и AI-оболочку FlexCRM** так, что бухгалтер и финансовый директор работают в едином окне, а остальные 98 сотрудников компании вообще не видят вкладок и пунктов меню `iFina`.

```mermaid
flowchart TB
    subgraph Shell["Единая оболочка FlexCRM (Web SPA / Mobile / MCP)"]
        NAV["AppPlacements: navigation.sidebar.item<br/>Раздел «Учёт iFina»"]
        CARD["AppPlacements: entity.card.tab / sidebar<br/>Вкладка «Сверка и проводки iFina»<br/>в карточках Компании и Сделки"]
        MCPUI["McpHub (apps/ai, knowkit/mcp-bridge)<br/>Федеративные тулы aifina_*"]
    end

    subgraph CRM["apps/crm + apps/central"]
        PR["PlacementResolver<br/>Install ∩ Tariff ∩ AppSeat(app:accounting) ∩ Role ∩ Target"]
        SSO["SiblingSsoDelegationService<br/>OAuth 2.1 + PKCE + RFC 8707<br/>+ Ed25519 Identity & Seat Assertion"]
        EXP["AiFinaExportPort (N-1 сохранён)<br/>+ FinanceDocumentReadyV1 / SubledgerJournalReadyV1"]
        RECON["AiFinaReconciliationConsumer<br/>(Outbox / Wire S01 + S05)"]
    end

    subgraph Egress["Proxyma (mtls_hmac_proxyma, certified_ru_processor_dpa)"]
        PXM["Выделенный внутренний маршрут mTLS + HMAC<br/>Standard Webhooks 1.0 + Anti-SSRF"]
    end

    subgraph IFina["iFina / aifina (Отдельный сервис + Собственная БД iFina PG)"]
        IF_API["iFina Federated API + SDUI Provider + Sandboxed Frame"]
        IF_MCP["iFina Streamable HTTP MCP Server"]
        IF_DB[("Изолированная БД iFina<br/>Главная книга (GL), План счетов,<br/>ОСВ, 1С-обмен, Банк-клиент")]
    end

    NAV & CARD --> PR
    PR -- "SDUI / 60s launch_token" --> PXM
    SSO --> PXM
    EXP --> PXM
    PXM --> IF_API
    MCPUI -- "RFC 8707 scoped token<br/>schema_sha256 pinned" --> PXM --> IF_MCP
    IF_API & IF_MCP --> IF_DB
    IF_API -- "Signed Wire / Outbox:<br/>aifina.posting.confirmed.v1<br/>aifina.reconciliation.discrepancy.v1" --> RECON
```

#### 1. Контракт `FederatedModule` (`FederatedModuleContract` в `packages/sdk`)
Чистый без-I/O контракт в Ring 1 (`FlexCrm\Sdk\Federation\FederatedModule`) описывает любой федеративный sibling-сервис (и служит эталоном для будущих `verified_partner` приложений):

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Federation;

enum TrustTier: string
{
    case FirstPartyNative = 'first_party_native';
    case FirstPartySibling = 'first_party_sibling';
    case VerifiedPartner = 'verified_partner';
}

enum PlacementSlot: string
{
    case EntityCardTab = 'entity.card.tab';
    case EntityCardSidebar = 'entity.card.sidebar';
    case BoardToolbarAction = 'board.toolbar.action';
    case NavigationSidebarItem = 'navigation.sidebar.item';
    case SettingsModulePanel = 'settings.module.panel';
    case AutomationRobotProvider = 'automation.robot.provider';
    case MessengerSlashCommand = 'messenger.slash_command';
    case McpToolset = 'mcp.toolset';
}

enum PlacementRenderMode: string
{
    case DeclarativeSdui = 'declarative_sdui';
    case NativePackmanPanel = 'native_packman_panel';
    case SandboxedFrame = 'sandboxed_frame';
    case HeadlessAction = 'headless_action';
}

final readonly class SiblingSsoPolicy
{
    public function __construct(
        public string $resourceIndicatorUri,     // RFC 8707: https://aifina.internal.flex1.ru
        public string $proxymaEgressProfile,     // 'aifina_mtls_sibling'
        public int $accessTokenTtlSeconds = 900, // 15 мин
        public int $frameLaunchTokenTtlSeconds = 60,
        public bool $requireVerifiedAppSeatClaim = true,
        public bool $allowRfc8693OboDelegation = true,
    ) {}
}

final readonly class ReconciliationContractSpec
{
    /**
     * @param list<string> $outboundEventContracts
     * @param list<string> $inboundEventContracts
     */
    public function __construct(
        public string $legacyExportPortFqcn, // N-1: AiFinaExportPort
        public array $outboundEventContracts, // ['core.finance.document_ready.v1', 'billing.subledger.journal_ready.v1']
        public array $inboundEventContracts,  // ['aifina.posting.confirmed.v1', 'aifina.payment.reconciled.v1', 'aifina.reconciliation.discrepancy.v1']
        public string $reconciliationKeyStrategy = 'operation_id_plus_source_entity_ref',
    ) {}
}

interface FederatedModule
{
    public string $slug { get; }                // 'aifina'
    public string $brandName { get; }           // 'iFina'
    public TrustTier $trustTier { get; }        // TrustTier::FirstPartySibling
    public string $tariffSlot { get; }          // 'app:accounting'

    public function ssoPolicy(): SiblingSsoPolicy;
    public function reconciliation(): ReconciliationContractSpec;

    /** @return list<PlacementDescriptor> */
    public function placements(): array;

    /** @return list<PinnedFederatedMcpTool> */
    public function federatedMcpTools(): array;
}
```

#### 2. Единая UI-оболочка (`AppPlacements` + `PlacementResolver`)
Сервис `PlacementResolver` (`GET /api/v1/ui/placements?slot={slot}&entity_ref={ref}`) вычисляет 5-факторное пересечение в `Tx0` (горячий кэш `{ui:<acc>}:placements:<user>:<role_epoch>:<seat_epoch>`):

$$\text{VisiblePlacements} = \text{InstallActive}(\text{acc}, \text{aifina}) \cap \text{TariffAllows}(\text{acc}, \text{app:accounting}) \cap \text{HasAppSeat}(\text{acc}, \text{user}, \text{app:accounting}) \cap \text{RoleHasCaps} \cap \text{TargetMatches}$$

- **Для 98 сотрудников без места `app:accounting`:** пункты меню, виджеты и вкладки `iFina` **отсутствуют даже в JSON-ответе API**.
- **Для 2 бухгалтеров с активным `app:accounting`:**
  - `entity.card.sidebar` (`declarative_sdui`): виджет сальдо взаиморасчётов, просроченной дебиторки и статуса УПД по контрагенту (`sales.company` / `sales.deal`), получаемый через `Proxyma` и проходящий через центральный `FieldPolicyEnforcer` (работает нативно в Web и Mobile).
  - `navigation.sidebar.item` и `entity.card.tab` (`sandboxed_frame`): полноценные экраны Главной книги, ОСВ, актов сверки и платёжного календаря `iFina` внутри строгого iframe (`sandbox="allow-scripts allow-forms allow-downloads"`, без `allow-same-origin` cookies), инициализируемого одноразовым 60-секундным `launch_token` через PostMessage Bridge (с синхронизацией темы, локали, активной компании `flexcrm.active_company_id` и глубоких ссылок в карточки CRM).
  - В биллинге `Commerz` подписка `iFina` входит в **`OrderGroup #1`** (единый счёт и Co-Terming с FlexCRM, без партнёрской комиссии).

#### 3. SSO-делегация, изоляция БД и мгновенный отзыв
- **Изоляция данных:** `apps/crm` и `apps/central` **никогда** не подключаются напрямую к БД `iFina`, а `iFina` **никогда** не подключается к `acc_<hex>` или `flexcrm_control`. Все обмены идут строго по внутреннему mTLS-контуру **`Proxyma`** (`mtls_hmac_proxyma`, профиль `certified_ru_processor_dpa` — оба контура аттестованы в РФ по 152-ФЗ).
- **SSO и передача контекста (`SiblingSsoDelegationService`):** при открытии `AppPlacement` или вызове API `apps/crm` выпускает короткоживущий (15 мин, для iframe — 60 сек single-use `launch_token`) Ed25519/OAuth 2.1 токен с `aud = https://aifina.internal.flex1.ru` (**RFC 8707**, **zero token passthrough** токена CRM!), включающий подписанные клеймы: `account_id`, `active_company_id`, `actor_user_id`, `active_role_id`, `app_seat_allocation_id`, `app_seat_epoch`, `granted_scopes`.
- **Мгновенный отзыв доступа:** снятие места `app:accounting` или смена `active_role_id` удаляет ключ `{authz:<acc>}:app_grant_epoch:<installed_app_id>` в Redis и отправляет в `iFina` подписанное webhook-уведомление (`Standard Webhooks 1.0` с `webhook-id`, `webhook-timestamp`, `webhook-signature`), немедленно закрывающее активные сессии `iFina` данного пользователя.

#### 4. Сохранение N−1 `AiFinaExportPort` и двусторонняя сверка проводок (S05 / S06)
1. **Обратная совместимость N−1 (`CF-22`, `ADR-N24`):** существующий порт `AiFinaExportPort` сохраняется как стабильный фасад периода N−1 и транслирует вызовы в канонический Outbox-конвейер (S05: сначала фиксация намерения с `operation_id` и `idempotency_key` в `integration.aifina_sync_intents`, затем отправка через `Proxyma` вне транзакции БД S04, с сохранением `uncertain`-исходов и реконсиляцией по `operation_id` по **S06**).
2. **Прямой поток (FlexCRM → `iFina`):**
   - Первичные документы продаж и вертикалей (`Construction` КС-2/КС-3, `Hospitality` фолио, `Commerce` заказы, `Accounting` УПД 5.03) публикуются событием **`core.finance.document_ready.v1`**.
   - Подписочная выручка самой платформы из `Billium` публикуется событием **`billing.subledger.journal_ready.v1`** (`SubledgerJournalReadyV1`, разделяя `ratable_over_period` и `upon_consumption`).
   - Воркер `AiFinaOutboxDispatcher` отправляет пакеты в `iFina` с идемпотентным ключом `operation_id` и `source_entity_ref`.
3. **Обратный поток и двусторонняя сверка (`iFina` → FlexCRM):**
   - `iFina` возвращает подписанные Wire/Outbox-события:
     - **`aifina.posting.confirmed.v1`** — номер и дата проводки в Главной книге, `journal_entry_id`, контрольные суммы `net/vat/gross` в копейках;
     - **`aifina.payment.reconciled.v1`** — факт разноски банковской выписки (автоматически запускает `stage_trigger: payment_received` в `Automation` на сделках `Sales` и счетах `Commerce`);
     - **`aifina.reconciliation.discrepancy.v1`** — расхождение сумм/НДС/статусов УПД между CRM и Главной книгой `iFina` (создаёт задачу бухгалтеру в `Tasks` и алерт в `entity.card.sidebar`).
   - Ежедневная сверка контрольных сумм (Control Totals) сравнивает реестр подтверждённых `operation_id` и суммы `SUM(net_minor), SUM(vat_minor), SUM(gross_minor)` по `company_id` за период с нулевым допуском расхождения (`0` коп.).

#### 5. Федеративный MCP для `iFina` (`CF-22`: разблокировка `aifina` в `CanonicalToolRegistry`)
В `HEAD = 47ff495` префикс `aifina` был заблокирован в `CanonicalToolRegistry.php:21`. По решению **`CF-22`** и **`ADR-N24`** этот бан **снимается** и заменяется строгим лицензионным и криптографическим допуском в `McpHub` (`apps/ai`, `knowkit/mcp-bridge`):
- **Условие видимости в `tools/list`:** у аккаунта активен `app:accounting` и у текущего субъекта верифицирован личный `AppSeat` (`app:accounting`) + соответствующие права `accounting.*` / `aifina.*`.
- **Изоляция токенов (Zero Token Passthrough):** `McpHub` запрашивает отдельный RFC 8707 токен с `resource = https://aifina.internal.flex1.ru/mcp` и вызывает `iFina` через `Proxyma` (`streamable_http`).
- **Защита от Tool Poisoning / Rug-Pull:** при каждом обновлении каталога сверяется `schema_sha256` канонического `name + description + inputSchema`; обратный `sampling` отключён.
- **Канонические федеративные MCP-тулы `iFina` (0 точек, `<= 64` симв.):**

| MCP-инструмент `iFina` | Право AzGuard + Слот | `RO / Destr / Idemp` | Политика HITL | Назначение |
|---|---|---|---|---|
| `aifina_get_counterparty_balance` | `aifina.ledger.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | Сальдо, дебиторка/кредиторка и просрочка контрагента из БД `iFina` |
| `aifina_list_ledger_entries` | `aifina.ledger.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | Проводки Главной книги и ОСВ по сделке/контрагенту/периоду |
| `aifina_reconcile_invoice_status` | `aifina.reconciliation.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | Сверка статуса счёта/УПД и банковской оплаты между CRM и `iFina` |
| `aifina_create_payment_order_draft` | `aifina.payments.draft` + `app:accounting` | `false / false / true` | **`confirm_on_write`** (`ConfirmationGate` + `at1:`) | Создание **черновика** платёжного поручения в `iFina` (подпись и отправка в банк — строго человеком) |

---

## 5. Сводная матрица верификации, инвариантов и закрытых дефектов `HEAD`

| Область | Устраняемый дефект `HEAD` | Каноническая проверка в `tools/bin/gate` (`ADR-N35`) |
|---|---|---|
| **Права доступа и роли** | `SystemRoleCatalogDefinition.php:33` (`CnsSubcontractorViewer`), хардкод `'company_owner'`/`'company_admin'` в 8 файлах, отсутствие `AppSeat`-гейта для владельца | PHPStan rule запрета строковых литералов ролей; интеграционный тест конкурентного удаления последних 2 владельцев (`trg_anti_lockout_*`); `AntiEscalationPolicyGuardTest` (несравнимость `Department` и `Coassignee`); 4-контурный FLS anti-oracle test |
| **Тарификация и места** | Захардкоженные `TIERS = ['solo','smb_pro','enterprise']`, заглушка `pre_billing_stub`, коннект `'central'` вместо `'control_plane'`, 2 несовместимых `TariffGatePort`, дубли фич в `tariff-catalog.json` | Единая таблица `access.acc_app_seat_assignments` + `custody_proof` tamper test (11-е место отклоняется); конкурентный `transferAppSeat` тест при `10/10` (0 deadlock, 0 ложных 402); тест 14д грейса $\to$ excess-only read-only (0 удалённых строк) |
| **Калькулятор и биллинг** | Отсутствие `TariffPriceCalculator`, риск дрейфа копеек при прорации и НДС 22% | Property-based тест на `brick/math` (контрольный вектор $f_{\text{rem}}=3331/6480$: `1 855 696 + 408 253 = 2 263 949` коп., 0 коп. дрейфа); PHPStan запрет `float` в `modules/central/Billing`; тест `quote_jcs_hash` expiry (`409`) |
| **Вертикали и `iFina`** | `'vertical_object'`/`'cns_object'` в `FilesEntityAclConsumer`, `'vertical_record'` $\to$ 503, `FlexCrm\Verticals\*` вне Deptrac, бан `aifina` в `CanonicalToolRegistry.php:21` | `VerticalComplianceSuite` (12 тестов: 4 `PERMISSIVE` + 4 `RESTRICTIVE` `InitPlan` RLS на `flexcrm.*`, 0 cross-schema FK, 0 `float`/`money` колонок, 403 для `owner` без `AppSeat`, 0 runtime DDL); Deptrac 3.0 `--fail-on-uncovered`; тест SSO/Placement/Outbox/MCP интеграции `aifina` с сохранением N−1 `AiFinaExportPort` |


> **Нормативная синхронизация `ADR-N39` + `S04` (`B06`, `M09`, `M10`):**
> 1. **Подпись `custody_proof` v2:** Ed25519 подпись строится строго над строкой `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch` (`64` байта `bytea` + `signing_kid`). Хрупкая runtime-проверка `seat_ordinal <= purchased_seats + grace_excess_seats` **упразднена** (при освобождении мест `1..5` оставшиеся места `6..10` остаются полностью валидными, а при отзыве/переносе инкремент `pool_epoch` перевыпускает актуальные proofs и делает невозможным replay старой строки).
> 2. **День 14 просрочки (`10 -> 5`):** статус `read_only_excess` выставляется **только** 5 избыточным назначениям (`is_pinned DESC, seat_ordinal ASC, id ASC`), тогда как 5 сохранённых назначений остаются `status = active`. Проверка `requireAppSeat` блокирует запись **только** при `seat.status === read_only_excess` (или `slot.state === suspended_unpaid`), гарантируя, что при `slot.state === over_quota_enforced` 5 оплаченных пользователей продолжают полноценно писать, а 5 избыточных работают в read-only!
> 3. **Строгое соблюдение `S04` (`Tx0-post`):** внутри БД-транзакции `Tx1` выполняются только мутация строк `access.acc_app_seat_assignments` и запись durable intent в outbox; прогрев Redis и вызов Wire `confirmSeatLease` выполняются строго **после `COMMIT`** (`Tx0-post` / `SeatCustodyReconcilerService` по `operation_id`).
> 4. **Единая схема `EntitlementSnapshot v2` (`examples/contracts/entitlement-snapshot.v2.schema.json`):** корневые поля `stale_until` и `slots` (с `grace_excess_seats`, `pool_epoch` и состояниями `active | grace_over_quota | over_quota_enforced | suspended_unpaid`); для зарезервированного шва `app:accounting` в `tariff-catalog.v2.json` закреплён режим `hybrid_base_plus_seats` (`availability_status: "reserved_seam"`).
