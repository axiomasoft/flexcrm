# Доменная архитектурная книга `domains/03-core-platform-settings-entities-views-projects-boards-constructors.md`

> **Статус:** Каноническая целевая спецификация платформенного кольца клетки `apps/crm` (синтезирована по верховной конституции [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) и дистилляту [`plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md`](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md)).
> **Область действия:** Кольцо 1 `ConstructorSDK` / платформенные контракты (`packages/sdk`, `FlexCrm\Sdk\`, строго 0 I/O) и 6 платформенных модулей в `apps/crm`: **`Settings`**, **`EntityDirectory`**, **`SavedViews`**, **`Projects`**, **`Boards`**, **`SmartProcesses`**.
> **Закрытые конфликты (`CF-*`):** `CF-01`..`CF-10`, `CF-14`, `CF-16`, `CF-17`, `CF-18`, `CF-19`.

---

## 1. Место в слоистой архитектуре и канонические инварианты

### 1.1. Слои и границы пакетов

| Слой | Путь | Composer | PSR-4 Namespace | Ответственность и запреты |
|---|---|---|---|---|
| **Кольцо 0 (Шасси)** | `packages/{kernel,wire,outbox,runtime,testing}` | `axiomasoft/flex-{kernel,wire,outbox,runtime,testing}` | `FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\` | Нейтральное шасси (`OperationPipeline`, `ManifestCompiler`, `DomainProblem`, `ProblemProjector`, `RlsPolicyBuilder`, `FlexTenantMigration`). **0 продуктовых литералов (`S17`)**. |
| **Кольцо 1 (Core SDK)** | `packages/sdk` | `axiomasoft/flex-sdk` | `FlexCrm\Sdk\` | **Строго 0 I/O**: контракты модулей, атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `EntityRef`, `EntityTypeKey`, `EntityAuthority`, `ModuleSettingsContributor`, `ConstructorSDK`, дескрипторы прав, FLS и `CardLayout`. **Запрещены:** Laravel-фасады, PDO, Redis, HTTP, FS, а также устаревшие `packages/core-sdk`, `FlexChassis\CoreSdk\*`, `FlexCrm\Core\*`, `FlexCrm\Kernel\*`. |
| **Платформенное кольцо (`apps/crm`)** | `modules/crm/{Settings,EntityDirectory,SavedViews,Projects,Boards,SmartProcesses}` | `flexcrm/mod-{settings,entity-directory,saved-views,projects,boards,smart-processes}` | `FlexCrm\Modules\<Module>\` | Строго двухуровневая раскладка `src/{Domain,Application,Infrastructure,Presentation}`. Чистые ролевые интерфейсы без суффиксов `*Port`/`*Interface`. Мутации — `*Action::execute(...)`, чтение — `*Query::execute(...)` с `#[\NoDiscard]`. |
| **Хост-клетка** | `apps/crm` | `flexcrm/app-crm` | `App\` | Точка сборки клетки, `FlexCrm\Sdk\Bridge\*`, `bootstrap/cache/flex_manifest.php` (`~0.37 мс` в OPcache), автогенерация `architecture/manifests/*.json`. |

### 1.2. Закрытие расхождений между дистиллятами (`#14`, `#15`, `#19`) по `DECISIONS.md`

1. **Схемы БД (`CF-06`):** Свалочные схемы `sys.*` (`#14`) и `core.*` (`#19`) полностью ликвидированы. Каждый модуль владеет ровно одной собственной схемой внутри тенантной БД `acc_<hex>`:
   - `Settings` → `settings`
   - `EntityDirectory` → `entities`
   - `SavedViews` → `views`
   - `Projects` → `projects`
   - `Boards` → `boards`
   - `SmartProcesses` → `smart_process`
   *(Смежные зависимости: `Workflows` → `workflows`, `Calendar` → `calendar` как владелец производственного календаря `calendar.work_calendars` по `ADR-N15`/`CF-18`.)*
2. **GUC и RLS (`CF-07`, `CF-08`):** Везде строго префикс `flexcrm.*` (`flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`; никаких `app.*`). На 100% таблиц — `ENABLE` + `FORCE ROW LEVEL SECURITY` и **4 раздельные политики** (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) через `RlsPolicyBuilder` с некоррелированным `(SELECT current_setting(...))` (`InitPlan`), `0` политик `FOR ALL`, `0` сессионных `pg_advisory_lock`.
3. **Позиции карточек (`CF-17`):** `kanban_rank` вынесен из таблиц сущностей в единую проекцию `boards.board_card_positions`.
4. **Realtime и Outbox (`CF-13`, `ADR-N29`):** Единственный production WS-брокер — **Laravel Reverb** (`:8081`) + курсорное восстановление (`ProjectOfficeStream`) + outbox intents; **0 PG `LISTEN/NOTIFY`** (совместимость с PgBouncer `transaction` mode).
5. **Wire и MCP (`CF-09`, `CF-10`, `CF-14`, `CF-19`):**
   - Wire: `POST /internal/v1/<domain>/<resource>/<kebab-action>`, заголовки `FlexCrm-*` без `X-`, обязательная HMAC-подпись 4xx/5xx ответов, убывающий бюджет `WireDeadlineBudget` (`>= 201ms` caller / `>= 151ms` receiver, `150ms` резерв; без `clamp(30, 150)`).
   - MCP: имена строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, **0 точек**, 100% генерация из `#[ExposeMcp]`), единый 2-фазный серверный `ConfirmationGate` (`at1:` JCS-хеш + `AppSeat` + одноразовый билет) для MCP `elicitation` и UI CRM.

---

## 2. Кольцо 1: `packages/sdk` (`FlexCrm\Sdk\`) — платформенные контракты и `ConstructorSDK`

`packages/sdk` содержит исключительно pure-PHP классы, интерфейсы, атрибуты и DTO (**0 I/O**):

```text
packages/sdk/src/
├── Operations/
│   ├── Attributes/
│   │   ├── Operation.php                  # #[Operation(id, category, idempotency, hitl)]
│   │   ├── ExposeRest.php                 # #[ExposeRest(method, path)]
│   │   ├── ExposeWire.php                 # #[ExposeWire(action, allowedCallers)]
│   │   └── ExposeMcp.php                  # #[ExposeMcp(toolName, annotations, maxOutputTokens)]
│   ├── OperationContext.php               # Тенант, активная компания, актор, active_role_id, WireDeadlineBudget
│   └── OperationDefinition.php
├── Entity/
│   ├── EntityRef.php                      # readonly value object (EntityTypeKey $type, string $id)
│   ├── EntityTypeKey.php                  # <domain>.<entity> (например: sales.deal, tasks.task, sp.contract)
│   ├── EntityTypeDescriptor.php           # AOT-описание системной/вертикальной сущности
│   ├── EntityAuthority.php                # Контракт resolveAccessBatch / existsBatch / getSummaryBatch (<= 100)
│   ├── EntityAccessDecision.php           # allowed | denied (неразличимость hidden/not_found в наружном ответе)
│   └── EntityLifecycleEvent.php           # Дескриптор канонических событий core.entity.*.v1
├── Settings/
│   ├── ModuleSettingsContributor.php      # Контракт вклада настроек модуля/вертикали
│   ├── SettingDefinition.php              # key, JSON Schema 2020-12, scopeLevels, isSecret, default
│   ├── SettingScopeLevel.php              # enum: System|PlanApp|Account|Company|Department|ActiveRole|User
│   └── ResolvedSetting.php                # effectiveValue, sourceLevel, lockedByParent
├── Security/
│   ├── FieldPolicyEnforcer.php            # 4-контурный FLS (Read, Write, Query Anti-Oracle, Export/MCP/RAG)
│   ├── FieldAccessLevel.php               # enum: Visible | Masked | Hidden | ReadOnly
│   └── FlsQuerySanitizeMode.php           # DirectReject403 vs SanitizeForSharedView
├── Views/
│   ├── FilterQuerySpec.php                # Типизированное AST-описание фильтра и сортировки (валидируется FLS)
│   └── CursorPage.php                     # Keyset-пагинация
└── Constructor/
    ├── CustomFieldType.php                # enum из 17 канонических типов
    ├── CustomFieldDescriptor.php          # field_uid, field_slug, type, storageMode, isIndexed, isUnique
    ├── CardLayoutDescriptor.php           # tabs_schema, kanban_preview_fields, quick_create_fields, guest_safe_fields
    ├── BlueprintDescriptor.php            # TaskTemplateBlueprint / ProjectTemplateBlueprint
    └── WorkCalendarReader.php             # Чистый контракт чтения календарных исключений (владелец — Calendar)
```

---

## 3. Точная структура папок и классов 6 платформенных модулей

Каждый модуль располагается в `modules/crm/<Module>/` и содержит `composer.json` (`flexcrm/mod-<slug>`), декларативный манифест `<Module>ModuleManifest` и строго 4 поддиректории в `src/`: `Domain`, `Application`, `Infrastructure`, `Presentation`.

### 3.1. Модуль `Settings` (`modules/crm/Settings`, схема `settings`)

Реализует 7-уровневый каскад настроек (`System -> Plan/App -> Account -> Company -> Department -> ActiveRole -> User`) с `ltree`-наследованием, блокировкой `locked_by_parent`, шифрованием секретов (XChaCha20-Poly1305 PAE) и Redis-кешем `{cfg:<accountId>}` (`< 1 мс`).

```text
modules/crm/Settings/
├── composer.json                                  # flexcrm/mod-settings
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── SettingDefinitionCatalog.php       # Агрегация ModuleSettingsContributor + БД
    │   │   ├── SettingOverrideRepository.php
    │   │   ├── SettingSecretCipher.php            # XChaCha20-Poly1305 PAE
    │   │   └── EffectiveSettingsCache.php         # Redis {cfg:<accountId>}
    │   ├── Entities/
    │   │   ├── SettingOverride.php                # scopeLevel, scopeRef, valueJson, lockedByParent, version
    │   │   └── CascadeResolutionStep.php          # Трассировка уровня для explain_cascade
    │   └── Services/
    │       ├── SettingsCascadeResolver.php        # Чистый 7-уровневый вычислитель с lock-наследованием
    │       └── JsonSchemaValueValidator.php       # Валидация значений по JSON Schema 2020-12
    ├── Application/
    │   ├── Actions/
    │   │   ├── SetSettingOverrideAction.php       # SetSettingOverrideInput/Output, #[ExposeMcp('settings_set_override')] [HITL]
    │   │   └── ResetSettingOverrideAction.php     # ResetSettingOverrideInput/Output, #[ExposeMcp('settings_reset_override')] [HITL]
    │   ├── Queries/
    │   │   ├── ListSettingDefinitionsQuery.php    # #[ExposeMcp('settings_list_definitions')]
    │   │   ├── ResolveEffectiveSettingQuery.php   # #[ExposeMcp('settings_resolve_effective')]
    │   │   └── ExplainSettingsCascadeQuery.php    # #[ExposeMcp('settings_explain_cascade')]
    │   └── Services/
    │       └── SettingsWarmupService.php          # Прогрев и инвалидация {cfg:<accountId>} по версии эпохи
    ├── Infrastructure/
    │   ├── SettingsModuleManifest.php             # ModuleManifest + регистрация схем/миграций/тулов
    │   ├── Persistence/
    │   │   ├── PgSettingOverrideRepository.php    # OCC + InitPlan RLS
    │   │   └── PgSettingDefinitionRepository.php
    │   ├── Cache/
    │   │   └── RedisEffectiveSettingsCache.php    # Ключи {cfg:<accountId>}:... (< 1 мс)
    │   └── Crypto/
    │       └── SodiumSettingSecretCipher.php      # XChaCha20-Poly1305 с PAE-привязкой к (account_id, key, scope)
    └── Presentation/
        └── Http/
            └── SettingsProblemMapper.php          # Маппинг доменных отказов в DomainProblem (settings.*)
```

### 3.2. Модуль `EntityDirectory` (`modules/crm/EntityDirectory`, схема `entities`)

Двухуровневый реестр типов сущностей (`AOT Manifest` ядра/вертикалей + runtime-каталог `entities.entity_type_catalog` для `sp.<slug>` с `0` DDL), полиморфные связи `entities.entity_relations`, полнотекстовый проектор `PgSearchReadProjector`, межклеточный барьер `EntityAuthority` и таблица идемпотентности `entities.idempotency_keys`.

```text
modules/crm/EntityDirectory/
├── composer.json                                  # flexcrm/mod-entity-directory
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── EntityTypeCatalogRepository.php
    │   │   ├── EntityRelationRepository.php
    │   │   ├── SearchReadProjector.php            # Реализация PgSearchReadProjector
    │   │   ├── EntityAccessAdapterRegistry.php    # Адаптеры проверки прав/существования по EntityTypeKey
    │   │   └── IdempotencyKeyStore.php
    │   ├── Entities/
    │   │   ├── RegisteredEntityType.php           # AOT vs Runtime (sp.<slug>), capabilityPrefix, isSearchable
    │   │   ├── EntityRelation.php                 # sourceRef, targetRef, relationKind (e.g. former_employee)
    │   │   └── SearchDocumentEntry.php
    │   └── Services/
    │       └── EntityTypeRegistry.php             # Объединение AOT-манифестов и runtime-каталога (0 DDL)
    ├── Application/
    │   ├── Actions/
    │   │   ├── LinkEntitiesAction.php             # Создание/обновление полиморфной связи
    │   │   ├── UnlinkEntitiesAction.php
    │   │   └── RegisterRuntimeEntityTypeAction.php# Регистрация sp.<slug> из SmartProcesses без DDL
    │   ├── Queries/
    │   │   ├── ResolveAccessBatchQuery.php        # #[ExposeWire('entities.resolve_access_batch')] (<= 100)
    │   │   ├── ExistsBatchQuery.php               # #[ExposeWire('entities.exists_batch')] (<= 100)
    │   │   ├── GetSummaryBatchQuery.php           # #[ExposeWire('entities.get_summary_batch')] (<= 100)
    │   │   ├── SearchEntitiesQuery.php            # Поиск через PgSearchReadProjector
    │   │   └── ListEntityRelationsQuery.php
    │   └── Services/
    │       └── EntityAuthorityService.php         # Реализация FlexCrm\Sdk\Entity\EntityAuthority + WireDeadlineBudget
    ├── Infrastructure/
    │   ├── EntityDirectoryModuleManifest.php
    │   ├── Persistence/
    │   │   ├── PgEntityTypeCatalogRepository.php
    │   │   ├── PgEntityRelationRepository.php
    │   │   ├── PgSearchReadProjector.php          # STABLE SECURITY DEFINER, BitmapOr tsv_public/tsv_restricted + trgm (0.35), WAIT FOR LSN '2s'
    │   │   └── PgIdempotencyKeyStore.php          # PG 19 INSERT ... ON CONFLICT DO SELECT FOR UPDATE
    │   └── Outbox/
    │       └── EntityLifecycleOutboxPublisher.php # Публикация 7 канонических событий core.entity.*.v1
    └── Presentation/
        └── Projection/
            └── EntitySummaryProjector.php         # Анти-оракул: неразличимость hidden и not_found
```

### 3.3. Модуль `SavedViews` (`modules/crm/SavedViews`, схема `views`)

Платформенный сервис пользовательских и разделяемых представлений (`board | list | gantt | calendar | scrum_backlog`) с AST-фильтрацией `FilterQuerySpec` и жёстким анти-оракулом FLS.

```text
modules/crm/SavedViews/
├── composer.json                                  # flexcrm/mod-saved-views
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── SavedViewRepository.php
    │   │   ├── SavedViewShareRepository.php
    │   │   └── SavedViewExecutorRegistry.php      # Диспетчер выполнения по EntityTypeKey
    │   ├── Entities/
    │   │   ├── SavedView.php                      # viewType, creatorTimezone, filterAst, sortSpec, displayFields
    │   │   ├── SavedViewShare.php                 # principalUrn / roleId / companyScope
    │   │   └── SavedViewPin.php
    │   └── Services/
    │       └── ViewAstFlsSanitizer.php            # Интеграция с FlsPolicyEnforcer::enforceQuerySpec()
    ├── Application/
    │   ├── Actions/
    │   │   ├── CreateSavedViewAction.php          # #[ExposeMcp('views_create_saved_view')]
    │   │   ├── UpdateSavedViewAction.php          # #[ExposeMcp('views_update_saved_view')]
    │   │   ├── DeleteSavedViewAction.php          # #[ExposeMcp('views_delete_saved_view')] [HITL]
    │   │   └── ShareSavedViewAction.php
    │   ├── Queries/
    │   │   ├── ListSavedViewsQuery.php            # #[ExposeMcp('views_list_saved_views')]
    │   │   ├── GetSavedViewQuery.php              # #[ExposeMcp('views_get_saved_view')]
    │   │   └── ExecuteSavedViewQuery.php          # #[ExposeMcp('views_execute_saved_view')]
    │   └── Services/
    │       └── SavedViewExecutionService.php      # Проверка FLS до SQL: 403 при direct, sanitizeForSharedView при shared
    ├── Infrastructure/
    │   ├── SavedViewsModuleManifest.php
    │   ├── Persistence/
    │   │   ├── PgSavedViewRepository.php
    │   │   └── PgSavedViewShareRepository.php
    │   └── Sql/
    │       └── PgFilterAstCompiler.php            # Безопасная трансляция FilterQuerySpec в параметризованный SQL + CASE FLS
    └── Presentation/
        └── Http/
            └── SavedViewResponseProjector.php     # Включает _fls_masked_fields при санитизации shared view
```

### 3.4. Модуль `Projects` (`modules/crm/Projects`, схема `projects`)

Пространства совместной работы (`ProjectSpaces`): проекты, рабочие группы, Scrum-команды, экстранет. Управляет жизненным циклом связки с `Tasks`, `Drive` (`apps/files`), `Chat` (`apps/messenger`) и `Feed` (`apps/feed`), а также групповыми URN `urn:flex:project:{project_id}:*`.

```text
modules/crm/Projects/
├── composer.json                                  # flexcrm/mod-projects
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── ProjectRepository.php
    │   │   ├── ProjectMemberRepository.php
    │   │   ├── ProjectDepartmentBindingRepository.php
    │   │   ├── ProjectEntityLinkRepository.php
    │   │   └── ProjectWorkspaceProvisioner.php    # Асинхронный/Wire провижининг Drive/Chat/Feed
    │   ├── Entities/
    │   │   ├── Project.php                        # kind, visibility, status, deterministic UUIDv5 IDs, provisioningState, aclEpoch
    │   │   ├── ProjectMember.php                  # projectRole, guestScope, requiredAppSeat
    │   │   ├── ProjectDepartmentBinding.php       # deptPath (ltree), includeSubdepartments
    │   │   └── ProjectEntityLink.php              # entityRef, exposeSummaryToGuests
    │   ├── ValueObjects/
    │   │   ├── ProjectPrincipalUrn.php            # urn:flex:project:{project_id}:{owner|moderator|member|guest}
    │   │   └── DeterministicSpaceIds.php          # UUIDv5 генератор drive_id, chat_space_id, feed_group_id
    │   └── Services/
    │       └── ProjectAccessEvaluator.php         # ProjectRoleGrant ∩ ActiveRolePolicy ∩ AppSeatEntitlement
    ├── Application/
    │   ├── Actions/
    │   │   ├── CreateProjectFromTemplateAction.php# #[ExposeMcp('projects_create_from_template')]
    │   │   ├── UpdateProjectAction.php
    │   │   ├── ManageProjectMembersAction.php     # #[ExposeMcp('projects_manage_members')] [HITL], инкремент acl_epoch
    │   │   ├── BindProjectDepartmentAction.php    # ltree-отделы + инкремент acl_epoch
    │   │   ├── LinkEntityToProjectAction.php      # #[ExposeMcp('projects_link_entity')]
    │   │   └── TransitionProjectStatusAction.php  # active|on_hold|completed|archived|legal_hold
    │   ├── Queries/
    │   │   ├── ListProjectsQuery.php              # #[ExposeMcp('projects_list')]
    │   │   └── GetProjectQuery.php                # #[ExposeMcp('projects_get')]
    │   └── Services/
    │       ├── ProjectProvisioningOrchestrator.php# Идемпотентные Wire-вызовы Drive/Chat/Feed вне PG TX (S04)
    │       └── AclEpochDeltaPublisher.php         # Outbox + Redis-шина acl:principal:sync
    ├── Infrastructure/
    │   ├── ProjectsModuleManifest.php
    │   ├── Persistence/
    │   │   ├── PgProjectRepository.php
    │   │   ├── PgProjectMemberRepository.php
    │   │   ├── PgProjectDepartmentBindingRepository.php
    │   │   └── PgProjectEntityLinkRepository.php
    │   ├── Outbox/
    │   │   └── ProjectOutboxWorker.php            # S06 fenced worker, 0 PG LISTEN/NOTIFY
    │   └── Wire/
    │       ├── WireDriveProvisioningClient.php    # files.drives.ensure_entity_drive
    │       ├── WireMessengerProvisioningClient.php# messenger.spaces.ensure_project_space
    │       └── WireFeedProvisioningClient.php     # feed.groups.ensure_project_group
    └── Presentation/
        └── Projection/
            └── ProjectSpaceCardProjector.php
```

### 3.5. Модуль `Boards` (`modules/crm/Boards`, схема `boards`)

Универсальный движок досок (`Kanban`, `Scrum`, `Gantt`, `Мой план`) с вынесенной проекцией позиций `boards.board_card_positions`, ранжированием LexoRank Base-62 (`COLLATE "C"`), графом зависимостей `FS/SS/FF/SF` и анти-оракул FLS-агрегатами колонок.

```text
modules/crm/Boards/
├── composer.json                                  # flexcrm/mod-boards
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── BoardRepository.php
    │   │   ├── BoardColumnRepository.php
    │   │   ├── BoardCardPositionRepository.php
    │   │   ├── EntityDependencyRepository.php
    │   │   ├── StageTransitionGateway.php         # Делегирование смены стадии в Sales/Tasks/SmartProcesses
    │   │   └── ColumnAggregateCalculator.php
    │   ├── Entities/
    │   │   ├── Board.php                          # columnMode: stage_backed|board_custom|personal_plan
    │   │   ├── BoardColumn.php                    # rankKey, wipLimitSoft/Hard, isDefaultUnplanned, isTerminalDone, autoMutations
    │   │   ├── BoardCardPosition.php              # (boardId, entityType, entityId), columnId, rankKey
    │   │   └── EntityDependency.php               # depType: FS|SS|FF|SF, lagWorkMinutes
    │   └── Services/
    │       ├── FractionalRankAllocator.php        # ASCII Base-62, 2-byte jitter, без UNIQUE(col, rank)
    │       ├── BoardColumnResolver.php            # Режимы stage_backed | board_custom | personal_plan (COALESCE)
    │       └── DependencyCycleGuard.php           # Проверка циклов FS/SS/FF/SF
    ├── Application/
    │   ├── Actions/
    │   │   ├── ConfigureBoardColumnsAction.php    # #[ExposeMcp('boards_configure_columns')] [HITL]
    │   │   ├── MoveBoardCardAction.php            # #[ExposeMcp('boards_move_card')]
    │   │   ├── PlanSprintAction.php               # #[ExposeMcp('boards_plan_sprint')]
    │   │   ├── LinkEntityDependencyAction.php     # Для Gantt-представлений
    │   │   └── RebalanceColumnWindowAction.php    # Локальное сжатие окна W <= 512 (rank_key > 64 байт)
    │   ├── Queries/
    │   │   ├── ListBoardsQuery.php                # #[ExposeMcp('boards_list')]
    │   │   └── GetBoardCardsQuery.php             # #[ExposeMcp('boards_get_cards')] + FLS-агрегаты
    │   └── Services/
    │       ├── StageBackedMoveCoordinator.php     # TX: проверка StageGateValidator + AzGuard + update position
    │       └── BoardAutomationTriggerBridge.php   # Стадийные автодействия (causation_depth <= 8)
    ├── Infrastructure/
    │   ├── BoardsModuleManifest.php
    │   └── Persistence/
    │       ├── PgBoardRepository.php
    │       ├── PgBoardColumnRepository.php
    │       ├── PgBoardCardPositionRepository.php  # FOR UPDATE SKIP LOCKED при rebalanceWindow
    │       ├── PgEntityDependencyRepository.php
    │       └── PgColumnAggregateQuery.php         # SUM(CASE WHEN <fls> ...) + masked_rows_count
    └── Presentation/
        └── Projection/
            └── BoardColumnSummaryProjector.php    # Скрытие итога при masked_rows_count > 0 && prevent_agg_inference
```

### 3.6. Модуль `SmartProcesses` (`modules/crm/SmartProcesses`, схема `smart_process`)

Конструктор пользовательских смарт-процессов (`sp.<slug>`), кастомных полей (17 типов) с leakproof-индексацией под `FORCE RLS` (`0 runtime DDL`), конструктором карточек `CardLayout` и шаблонов `Blueprints`.

```text
modules/crm/SmartProcesses/
├── composer.json                                  # flexcrm/mod-smart-processes
└── src/
    ├── Domain/
    │   ├── Contracts/
    │   │   ├── SmartProcessTypeRepository.php
    │   │   ├── SmartProcessRecordRepository.php
    │   │   ├── CustomFieldDefinitionRepository.php
    │   │   ├── CustomFieldIndexRepository.php     # Sidecar-проекция custom_field_index_entries / unique / entity_refs
    │   │   ├── CustomFieldFlsPolicyRepository.php
    │   │   ├── CardLayoutRepository.php
    │   │   └── BlueprintRepository.php
    │   ├── Entities/
    │   │   ├── SmartProcessType.php               # sp.<slug>, квоты: <= 15 indexed, <= 5 unique
    │   │   ├── SmartProcessRecord.php             # custom_fields jsonb, stage_id, version (OCC)
    │   │   ├── CustomFieldDefinition.php          # field_uid ('f_01j...'), field_slug, type (17 типов)
    │   │   ├── CardLayout.php                     # tabs_schema, kanban_preview_fields, quick_create_fields, guest_safe_fields
    │   │   └── Blueprint.php                      # task_template / project_template (TaskTemplateBlueprint)
    │   └── Services/
    │       ├── CustomFieldValueNormalizer.php     # Нормализация значений для sidecar-индекса и SHA-256 unique hash
    │       ├── StageGateFlsConflictValidator.php  # Проверка STAGE_GATE_FLS_CONFLICT при сохранении FLS-политик
    │       └── FormulaAstValidator.php            # Безцикловая проверка AST для типа formula
    ├── Application/
    │   ├── Actions/
    │   │   ├── CreateSmartRecordAction.php        # #[ExposeMcp('sp_create_record')]
    │   │   ├── UpdateSmartRecordAction.php        # #[ExposeMcp('sp_update_record')] + sync sidecar index
    │   │   ├── MoveSmartRecordStageAction.php     # #[ExposeMcp('sp_move_stage')] [HITL]
    │   │   ├── DeleteSmartRecordAction.php        # #[ExposeMcp('sp_delete_record')] [HITL]
    │   │   ├── EvolveSmartProcessSchemaAction.php # #[ExposeMcp('sp_evolve_schema')] [HITL, dry_run], 0 runtime DDL
    │   │   ├── DefineCustomFieldAction.php        # #[ExposeMcp('constructors_define_custom_field')] [HITL]
    │   │   ├── UpdateCardLayoutAction.php         # #[ExposeMcp('constructors_update_card_layout')] [HITL]
    │   │   ├── CreateBlueprintAction.php          # #[ExposeMcp('constructors_create_task_template')] [HITL]
    │   │   └── InstantiateBlueprintAction.php     # #[ExposeMcp('constructors_instantiate_task_template')]
    │   ├── Queries/
    │   │   ├── ListSmartProcessTypesQuery.php     # #[ExposeMcp('sp_list_types')]
    │   │   ├── DescribeSmartProcessTypeQuery.php  # #[ExposeMcp('sp_describe_type')]
    │   │   ├── SearchSmartRecordsQuery.php        # #[ExposeMcp('sp_search_records')] (через leakproof sidecar)
    │   │   ├── GetSmartRecordCardQuery.php        # #[ExposeMcp('sp_get_record_card')] (FLS + CardLayout)
    │   │   └── ListEntitySchemaQuery.php          # #[ExposeMcp('constructors_list_entity_schema')]
    │   └── Services/
    │       ├── CustomFieldIndexSynchronizer.php   # Синхронное обновление sidecar-таблиц в одной PG TX
    │       └── BlueprintInstantiationService.php  # Расчёт дат по Calendar (calendar.work_calendars) + roleBinding
    ├── Infrastructure/
    │   ├── SmartProcessesModuleManifest.php
    │   └── Persistence/
    │       ├── PgSmartProcessTypeRepository.php
    │       ├── PgSmartProcessRecordRepository.php
    │       ├── PgCustomFieldDefinitionRepository.php
    │       ├── PgCustomFieldIndexRepository.php   # Типизированные B-tree / GiST leakproof-запросы
    │       ├── PgCustomFieldFlsPolicyRepository.php
    │       ├── PgCardLayoutRepository.php
    │       └── PgBlueprintRepository.php
    └── Presentation/
        └── Projection/
            └── SmartRecordCardProjector.php       # Применение CardLayout + FieldPolicyEnforcer (Read/Masked/Hidden)
```

---

## 4. Канонические PG 19 схемы и `RlsPolicyBuilder`

### 4.1. Общие правила БД `acc_<hex>` (`S07`, `S08`, `S09`, `ADR-N34`)

- **Роли:** таблицы принадлежат `crm_core_owner`, DDL накат осуществляется через `crm_core_migrator` (DAG в `architecture/manifests/tenant-migrations.json` + `meta.schema_migrations`), исполнение в HTTP-запросах — `crm_core_runtime`, фоновые джобы — `crm_core_worker` (без `BYPASSRLS`).
- **0 cross-schema FK:** ссылки между `settings`, `entities`, `views`, `projects`, `boards`, `smart_process` и другими схемами (`sales`, `tasks`, `calendar`, `access`, `org`) логические (`UUID` / `EntityRef`).
- **Обязательный стандарт RLS (`RlsPolicyBuilder`):** каждая таблица содержит `ENABLE ROW LEVEL SECURITY` + `FORCE ROW LEVEL SECURITY` и 4 отдельные команды (`FOR SELECT`, `FOR INSERT`, `FOR UPDATE`, `FOR DELETE`) с `InitPlan`:
  ```sql
  (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
  (SELECT NULLIF(current_setting('flexcrm.actor_user_id', true), '')::uuid)
  (SELECT string_to_array(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), ',')::uuid[])
  ```
- **Запрещено:** `FOR ALL`, прямой `current_setting(...)` без `(SELECT ...)`, `pg_advisory_lock`, PG `LISTEN/NOTIFY`, runtime `ALTER TABLE` / `CREATE INDEX`.

### 4.2. Сводный состав таблиц по 6 схемам

#### Схема `settings`
1. `settings.setting_definitions` — каталог определений (синхронизируется из `ModuleSettingsContributor` при деплое/миграции): `setting_key PK`, `owner_module`, `json_schema jsonb`, `allowed_scopes text[]`, `is_secret bool`, `default_value jsonb`.
2. `settings.setting_overrides` — каскадные переопределения: `id uuid PK DEFAULT uuidv7()`, `setting_key`, `scope_level text` (`system|plan_app|account|company|department|active_role|user`), `scope_ref_id uuid`, `dept_path ltree`, `value_json jsonb`, `locked_by_parent bool NOT NULL DEFAULT false`, `version int NOT NULL DEFAULT 1`, `updated_by uuid`, `updated_at timestamptz`. Уникальный индекс с `NULLS NOT DISTINCT` по `(setting_key, scope_level, scope_ref_id, dept_path)`.
3. `settings.encrypted_secret_values` — хранение секретных настроек в XChaCha20-Poly1305 PAE (`ciphertext bytea`, `nonce bytea`, `key_version int`).

#### Схема `entities`
1. `entities.entity_type_catalog` — объединённый каталог системных (AOT) и runtime-типов (`sp.<slug>`): `type_key text PK` (`<domain>.<entity>`), `source_kind` (`aot_core|aot_vertical|runtime_sp`), `capability_prefix text`, `company_id uuid`, `is_active bool`, `schema_version int`.
2. `entities.entity_relations` — универсальный граф связей: `id uuid PK DEFAULT uuidv7()`, `company_id uuid`, `source_type text`, `source_id uuid`, `target_type text`, `target_id uuid`, `relation_kind text` (включая `former_employee` при смене компании контакта), `metadata jsonb`, `created_at timestamptz`. Индексы по `(source_type, source_id)` и `(target_type, target_id)`.
3. `entities.search_documents` — индекс поиска для `PgSearchReadProjector`: `(entity_type, entity_id)` PK, `company_id uuid`, `title text`, `tsv_public tsvector`, `tsv_restricted tsvector`, `trgm_text text`, `acl_guard jsonb`. Индексы: GIN на `tsv_public`, GIN на `tsv_restricted`, GIN `gin_trgm_ops` на `trgm_text` (`word_similarity_threshold = 0.35`).
4. `entities.idempotency_keys` — учёт ключей идемпотентности (PG 19 `INSERT ... ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE RETURNING *, (old.idempotency_key IS NULL) AS is_new`): `account_scope uuid`, `idempotency_key text`, `request_jcs_hash bytea`, `response_payload jsonb`, `status_code int`, `expires_at timestamptz`, `PRIMARY KEY (account_scope, idempotency_key)`.

#### Схема `views`
1. `views.saved_views` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid`, `entity_type text`, `owner_user_id uuid`, `view_type text` (`board|list|gantt|calendar|scrum_backlog`), `visibility text` (`private|shared`), `creator_timezone text`, `filter_ast jsonb`, `sort_spec jsonb`, `display_fields jsonb`, `version int NOT NULL DEFAULT 1`.
2. `views.saved_view_shares` — `id uuid PK`, `saved_view_id uuid`, `company_id uuid`, `target_kind text` (`role|department|user|company`), `target_ref text`, `can_edit bool`.
3. `views.saved_view_pins` — `(user_id, saved_view_id)` PK, `company_id uuid`, `sort_order int`.

#### Схема `projects`
1. `projects.projects` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `kind text` (`project|workgroup|scrum|extranet`), `visibility text` (`private|internal_company|public_portal`), `status text` (`active|on_hold|completed|archived|legal_hold`), `features jsonb`, `scrum_config jsonb`, `custom_fields jsonb`, `drive_id uuid NOT NULL`, `chat_space_id uuid NOT NULL`, `feed_group_id uuid NOT NULL`, `provisioning_state text` (`provisioning|ready|degraded`), `acl_epoch bigint NOT NULL DEFAULT 1`, `version int NOT NULL DEFAULT 1`.
2. `projects.project_members` — `id uuid PK DEFAULT uuidv7()`, `project_id uuid NOT NULL`, `company_id uuid NOT NULL`, `user_id uuid NOT NULL`, `project_role text` (`project_owner|project_moderator|project_member|external_guest`), `guest_scope text` (`project_wide|assigned_or_followed_only`), `required_app_seat text`, `UNIQUE (project_id, user_id)`.
3. `projects.project_department_bindings` — `id uuid PK DEFAULT uuidv7()`, `project_id uuid NOT NULL`, `company_id uuid NOT NULL`, `dept_path ltree NOT NULL`, `include_subdepartments bool NOT NULL DEFAULT true`, `default_project_role text NOT NULL DEFAULT 'project_member'`. Индекс GiST по `dept_path`.
4. `projects.project_entity_links` — `id uuid PK DEFAULT uuidv7()`, `project_id uuid NOT NULL`, `company_id uuid NOT NULL`, `entity_type text`, `entity_id uuid`, `expose_summary_to_guests bool NOT NULL DEFAULT false`, `UNIQUE (project_id, entity_type, entity_id)`.
5. `projects.outbox_events` — таблица транзакционного outbox модуля `Projects` (управляется `packages/outbox`, без `LISTEN/NOTIFY`).

*Пример канонического RLS (4 раздельные политики с `InitPlan` и защитой от мутаций при `legal_hold` на `projects.projects`):*
```sql
ALTER TABLE projects.projects ENABLE ROW LEVEL SECURITY;
ALTER TABLE projects.projects FORCE ROW LEVEL SECURITY;

CREATE POLICY projects_select_policy ON projects.projects
    FOR SELECT
    USING (
        company_id = ANY ((SELECT string_to_array(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), ',')::uuid[]))
        AND (
            visibility IN ('internal_company', 'public_portal')
            OR EXISTS (
                SELECT 1 FROM projects.project_members pm
                WHERE pm.project_id = projects.id
                  AND pm.user_id = (SELECT NULLIF(current_setting('flexcrm.actor_user_id', true), '')::uuid)
            )
            OR EXISTS (
                SELECT 1 FROM projects.project_department_bindings pdb
                WHERE pdb.project_id = projects.id
                  AND (
                      (pdb.include_subdepartments AND pdb.dept_path @> (SELECT NULLIF(current_setting('flexcrm.org_scope_ltree', true), '')::ltree))
                      OR (NOT pdb.include_subdepartments AND pdb.dept_path = (SELECT NULLIF(current_setting('flexcrm.org_scope_ltree', true), '')::ltree))
                  )
            )
        )
    );

CREATE POLICY projects_insert_policy ON projects.projects
    FOR INSERT
    WITH CHECK (
        company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
    );

CREATE POLICY projects_update_policy ON projects.projects
    FOR UPDATE
    USING (
        company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
        AND status <> 'legal_hold'
    )
    WITH CHECK (
        company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
    );

CREATE POLICY projects_delete_policy ON projects.projects
    FOR DELETE
    USING (
        company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)
        AND status <> 'legal_hold'
    );
```

#### Схема `boards`
1. `boards.boards` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `project_id uuid`, `saved_view_id uuid`, `owner_user_id uuid`, `sprint_id uuid`, `column_mode text NOT NULL` (`stage_backed|board_custom|personal_plan`), `entity_type text`, `sub_group_by_field text`, `version int NOT NULL DEFAULT 1`.
2. `boards.board_columns` — `id uuid PK DEFAULT uuidv7()`, `board_id uuid NOT NULL`, `company_id uuid NOT NULL`, `linked_stage_id uuid`, `title text NOT NULL`, `rank_key text COLLATE "C" NOT NULL`, `wip_limit_soft int`, `wip_limit_hard int`, `is_default_unplanned bool NOT NULL DEFAULT false`, `is_terminal_done bool NOT NULL DEFAULT false`, `auto_mutations jsonb`.
3. `boards.board_card_positions` — `board_id uuid NOT NULL`, `entity_type text NOT NULL`, `entity_id uuid NOT NULL`, `company_id uuid NOT NULL`, `column_id uuid NOT NULL`, `rank_key text COLLATE "C" NOT NULL`, `updated_at timestamptz NOT NULL DEFAULT now()`, `PRIMARY KEY (board_id, entity_type, entity_id)` + индекс `(board_id, column_id, rank_key COLLATE "C" ASC, entity_id ASC)` + storage parameter `autovacuum_parallel_workers = 2`. **Без `UNIQUE (column_id, rank_key)`**!
4. `boards.entity_dependencies` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `predecessor_type text`, `predecessor_id uuid`, `successor_type text`, `successor_id uuid`, `dep_type text NOT NULL` (`FS|SS|FF|SF`), `lag_work_minutes int NOT NULL DEFAULT 0`.

#### Схема `smart_process`
1. `smart_process.process_types` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `slug text NOT NULL`, `entity_type_key text NOT NULL` (`sp.<slug>`), `title text`, `schema_version int NOT NULL DEFAULT 1`, `UNIQUE (company_id, slug)`.
2. `smart_process.pipelines` и `smart_process.stages` — воронки и стадии (`id`, `company_id`, `process_type_id`, `sort_order`, `is_terminal`, `stage_gate_rules jsonb`).
3. `smart_process.records` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `process_type_id uuid NOT NULL`, `pipeline_id uuid`, `stage_id uuid`, `owner_user_id uuid`, `title text`, `custom_fields jsonb NOT NULL DEFAULT '{}'`, `version int NOT NULL DEFAULT 1`.
4. `smart_process.custom_field_definitions` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type_key text NOT NULL`, `field_uid text NOT NULL` (`f_01j...`), `field_slug text NOT NULL`, `field_type text NOT NULL` (17 типов), `decimal_scale smallint`, `dictionary_id uuid`, `formula_ast jsonb`, `is_indexed bool NOT NULL DEFAULT false`, `is_unique bool NOT NULL DEFAULT false`, `is_required bool NOT NULL DEFAULT false`, `UNIQUE (company_id, entity_type_key, field_uid)`, `UNIQUE (company_id, entity_type_key, field_slug)`. *(Квота на `sp.<slug>`: `<= 15` `is_indexed`, `<= 5` `is_unique`.)*
5. `smart_process.custom_field_options` — опции для `enum_single` / `enum_multi` (при `> 200` элементов обязателен `dictionary_ref`).
6. `smart_process.custom_field_fls_policies` — 4-контурный FLS (`role_id`, `read_access`, `write_access`, `query_access`, `export_mcp_rag_access`).
7. `smart_process.custom_field_index_entries` — **типизированная leakproof sidecar-проекция** (`autovacuum_parallel_workers = 4`): `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type_key text NOT NULL`, `entity_id uuid NOT NULL`, `field_uid text NOT NULL`, `array_ord int NOT NULL DEFAULT 0`, `val_text text COLLATE "C"`, `val_num bigint`, `val_decimal numeric(24,6)`, `currency_code char(3)`, `val_ts timestamptz`, `val_range tstzrange`, `val_uuid uuid`, `val_bool boolean`. Преднастроенные частичные B-tree и GiST индексы создаются в миграции (`0 runtime DDL`).
8. `smart_process.custom_field_unique_values` — `(company_id, entity_type_key, field_uid, norm_hash)` PK (`norm_hash bytea` SHA-256).
9. `smart_process.custom_field_entity_refs` — обратный индекс полиморфных ссылок `entity_ref` (`company_id`, `source_entity_type`, `source_entity_id`, `field_uid`, `target_entity_type`, `target_entity_id`).
10. `smart_process.card_layouts` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type text NOT NULL`, `pipeline_id uuid`, `active_role_id uuid`, `tabs_schema jsonb`, `kanban_preview_fields jsonb`, `quick_create_fields jsonb`, `guest_safe_fields jsonb`, `UNIQUE NULLS NOT DISTINCT (company_id, entity_type, pipeline_id, active_role_id)`.
11. `smart_process.blueprints` — `id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `blueprint_kind text` (`task_template|project_template`), `spec jsonb` (JSON Schema `TaskTemplateBlueprint`: `roleBinding`, `dag_edges`, `recurrence_rrule`, `relativeOffset`).

---

## 5. Автосвязка `Project <-> Tasks / Drive / Chat / Feed` с Principal-Group URN $O(1)$

```mermaid
sequenceDiagram
    autonumber
    participant CRM as "apps/crm (Projects)"
    participant Outbox as "projects.outbox_events (S06)"
    participant Files as "apps/files (ProjectDrive)"
    participant Chat as "apps/messenger (Chatom)"
    participant Feed as "apps/feed (SocKit)"
    participant Bus as "Redis acl:principal:sync + Reverb"

    CRM->>CRM: "Tx1: UUIDv5(drive_id, chat_space_id, feed_group_id) + INSERT projects.projects (acl_epoch=1)"
    CRM->>Outbox: "В той же Tx1: Outbox intent ensure_project_spaces"
    Note over CRM,Outbox: "Коммит Tx1 (0 сетевого I/O в PG TX — S04, 0 PG LISTEN/NOTIFY)"
    Outbox->>Files: "Wire: POST /internal/v1/files/drives/ensure-entity-drive (URN: urn:flex:project:<id>:*)"
    Outbox->>Chat: "Wire: messenger.spaces.ensure_project_space"
    Outbox->>Feed: "Wire: feed.groups.ensure_project_group"
    Outbox->>CRM: "Tx: provisioning_state = 'ready'"
    CRM->>Bus: "При смене участников/отделов: acl_epoch++ -> дельта в Redis acl:principal:sync"
    Bus-->>Files: "Обновление files.acl_principal_memberships + разрыв WS < 200ms при рассинхроне acl_epoch"
```

### 5.1. Механика провижининга и $O(1)$ ACL

1. **Детерминированные UUIDv5 и изоляция транзакции (`S04`):** при создании проекта `CreateProjectFromTemplateAction` детерминированно вычисляет `UUIDv5` от `(account_id, project_id)` для `drive_id`, `chat_space_id`, `feed_group_id`, записывает `projects.projects` (`provisioning_state = 'provisioning'`, `acl_epoch = 1`) и `projects.outbox_events` в единой транзакции.
2. **Параллельный идемпотентный провижининг (`S05`, `S06`):** Fenced Outbox-воркер `ProjectOutboxWorker` вне транзакции БД вызывает:
   - `files.drives.ensure_entity_drive` (разворачивает `ProjectDrive` с подпапками `/Документы`, `/Таблицы`, `/Материалы задач` — авто-агрегация вложений связанных задач `Tasks`, и `/Внешний доступ` для экстранет-гостей);
   - `messenger.spaces.ensure_project_space` (пространство/чат проекта);
   - `feed.groups.ensure_project_group` (группа ленты проекта);
   - задачи в модуле `Tasks` связываются через `project_id` / `projects.project_entity_links` и автоматически попадают на проектные доски `Boards`.
3. **Principal-Group URN $O(1)$ (`CF-16`):**
   - Вместо поимённого пересчёта ACL на 50 000+ файлов при добавлении/удалении сотрудника права на `ProjectDrive`, `Chatom` и `SocKit` выдаются **один раз** 4 неизменяемым групповым URN:
     - `urn:flex:project:{project_id}:owner`
     - `urn:flex:project:{project_id}:moderator`
     - `urn:flex:project:{project_id}:member`
     - `urn:flex:project:{project_id}:guest`
   - Для привязанных отделов используется `urn:flex:org:dept:{ltree}` (гибридно с `files.entity_acl_mirrors` и 4-векторным забором `pv` для Hocuspocus v4 / Univer).
   - При изменении `projects.project_members` или `projects.project_department_bindings` CRM инкрементирует `acl_epoch` и публикует компактную дельту членства в Redis-шину `acl:principal:sync` → обновляется локальная таблица `files.acl_principal_memberships`.
   - При несовпадении `acl_epoch` активные WebSocket-сессии Hocuspocus v4 / Univer / Chatom разрываются за `< 200 мс`.
4. **Итоговая формула доступа проекта (7-контурный `ADR-N16` + `ProjectSpaces`):**
   $$\text{EffectiveAccess} = \text{Identity} \cap \text{AccountTariff} \cap \text{UserAppSeat} \cap \text{OrgMembership} \cap \text{ActiveRolePolicy} \cap \text{ProjectRoleGrant} \cap \text{FLS}$$
   Для `external_guest` с `guest_scope = 'assigned_or_followed_only'` видимость сущностей дополнительно ограничена флагом `projects.project_entity_links.expose_summary_to_guests` (по умолчанию `false`) и доступ к файлам — зоной `/Внешний доступ`.

---

## 6. Универсальные доски (`Kanban / Scrum / Gantt / Мой план`) с LexoRank Base-62

### 6.1. Три режима `BoardColumnResolver`

1. **`stage_backed` (Канбан по стадиям + сквозной Gantt):** колонки привязаны к доменным стадиям (`sales.deal`, `sales.lead`, `sp.<slug>`, сквозной статус `tasks.task`). Перемещение карточки между колонками в одной TX проверяет `StageGateValidator` + права AzGuard, обновляет стадию в домене-владельце и ранг в `boards.board_card_positions`. Для диаграмм Gantt используются зависимости `boards.entity_dependencies` (`FS`, `SS`, `FF`, `SF`, `lag_work_minutes`, с проверкой отсутствия циклов и учётом рабочего календаря из `Calendar`).
2. **`board_custom` (Проектный Kanban и Scrum):** произвольные колонки, привязка к `sprint_id` (совместно со `scrum_backlog` в `SavedViews`), мягкие/жёсткие WIP-лимиты (`wip_limit_soft`, `wip_limit_hard`), swimlanes (`sub_group_by_field`), автоматические мутации `auto_mutations` (включая DoD-чеклисты и стадийные роботы с ограничением глубины `causation_depth <= 8`).
3. **`personal_plan` (Личный «Мой план»):** доска пользователя (`owner_user_id`, `project_id IS NULL`). Задачи, ещё не имеющие строки в `boards.board_card_positions` для данной личной доски, виртуально попадают через `COALESCE` в колонку `is_default_unplanned = true` («Не спланированы»). Перетаскивания меняют **только** строку в `boards.board_card_positions` и генерируют **0 уведомлений** коллегам.

### 6.2. Ранжирование `FractionalRankAllocator` (LexoRank Base-62)

- **Алфавит (62 символа):** `0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz` со **строгой байтовой сортировкой `COLLATE "C"`** (`'9' < 'A' < 'Z' < 'a' < 'z'`).
- **Анти-коллизия без блокировки всей колонки:** индекс `(board_id, column_id, rank_key COLLATE "C" ASC, entity_id ASC)` не накладывает `UNIQUE (column_id, rank_key)`. При одновременном перетаскивании двух карточек в один интервал `FractionalRankAllocator` добавляет 2-байтный случайный jitter, а итоговый порядок строго детерминирован tie-breaker-ом `entity_id ASC`.
- **Локальная перебалансировка окна:** если длина `rank_key` превышает `64` байта, запускается фоновая задача `RebalanceColumnWindowAction` для окна шириной $W \le 512$ соседних карточек под `FOR UPDATE SKIP LOCKED`, сжимающая ключи обратно до `<= 5` байт.

### 6.3. Защита агрегатов колонок от FLS-оракула

- Если у активной роли пользователя отсутствует право `read` на поле агрегирования (например, `amount_minor` сделки), API возвращает `redacted = true` и не отдаёт сумму.
- При контекстном построчном FLS запрос выполняет:
  ```sql
  SELECT
      SUM(CASE WHEN <fls_row_predicate> THEN amount_minor ELSE 0 END) AS visible_sum,
      COUNT(*) FILTER (WHERE NOT (<fls_row_predicate>)) AS masked_rows_count
  ```
  Если `masked_rows_count > 0` и активна политика `prevent_agg_inference = true`, числовой итог скрывается целиком, исключая вычисление скрытой суммы по разности при перетаскивании карточки между колонками.

---

## 7. Конструктор кастомных полей и карточек `CardLayout` под `FORCE RLS` (`0 runtime DDL`)

### 7.1. Почему прямой поиск по JSONB ломается под `FORCE RLS`

В PostgreSQL 19 приведения типов из JSONB (`(custom_fields->>'f_01j...')::bigint`, `::timestamptz`) не помечены как `proleakproof = true`. При активном `FORCE ROW LEVEL SECURITY` планировщик запрещает pushdown не-leakproof операторов ниже предиката политики безопасности и проваливается в `Seq Scan`. В то же время универсальный GIN по `custom_fields` не обслуживает `ORDER BY` и диапазонные условия (`>=`, `BETWEEN`, `tstzrange &&`) и замедляет операции записи на 30–50%.

### 7.2. Sidecar leakproof-проекция (`0 runtime DDL`)

1. **Источник истины для чтения карточки:** колонка `custom_fields jsonb` на строке сущности (под неизменяемым `field_uid` `'f_01j...'`).
2. **Типизированная индексация без DDL:** в одной транзакции с записью сущности `CustomFieldIndexSynchronizer` обновляет `smart_process.custom_field_index_entries`, раскладывая индексируемые поля (`<= 15` на `sp.<slug>`) по строго типизированным колонкам:
   - `val_text text COLLATE "C"` (`text`, `enum_single`, `enum_multi` с `array_ord`)
   - `val_num bigint` + `currency_code char(3)` (`integer`, `money` в минорных единицах без `float`)
   - `val_decimal numeric(24,6)` (`decimal_scaled` scale `0..6`)
   - `val_ts timestamptz` (`date`, `datetime`)
   - `val_range tstzrange` (`date_range`)
   - `val_uuid uuid` (`user_ref`, `department_ref`, `dictionary_ref`, `vaulter_file`)
   - `val_bool boolean` (`boolean`)
3. **Уникальность и обратные ссылки:**
   - До `5` уникальных полей на `sp.<slug>` контролируются через `smart_process.custom_field_unique_values` по `norm_hash` (`SHA-256`), без создания `UNIQUE INDEX` на лету.
   - Обратный поиск по `entity_ref` обслуживается через `smart_process.custom_field_entity_refs`.
4. **17 канонических типов полей:** `text`, `long_text`, `integer`, `decimal_scaled`, `money`, `boolean`, `date`, `datetime`, `date_range`, `enum_single`, `enum_multi`, `dictionary_ref` (обязателен при `> 200` значений), `user_ref`, `department_ref`, `entity_ref`, `vaulter_file` (строго ссылка на узел `apps/files`, без дублирования блоба), `formula` (проверяемое безцикловое AST).

### 7.3. `CardLayout` и 4-контурный FLS

- **Профиль карточки (`smart_process.card_layouts`):** выбирается детерминированно по ключу `(company_id, entity_type, pipeline_id, active_role_id)` с `UNIQUE NULLS NOT DISTINCT` и задаёт 4 среза: `tabs_schema`, `kanban_preview_fields`, `quick_create_fields`, `guest_safe_fields`.
- **4 контура `FieldPolicyEnforcer` (`ADR-N19`):**
  1. **Read:** рекурсивное вырезание `Hidden`-полей и маскирование `Masked`.
  2. **Write:** отклонение попытки записи в `ReadOnly` / `Hidden` поле.
  3. **Query Anti-Oracle:** запрет прямого фильтра/сортировки по скрытым полям (`403`), очистка `ORDER BY` и `CASE WHEN` в общих `SavedViews`.
  4. **Export / MCP / RAG:** принудительная фильтрация полей перед отдачей в экспорт, `_fls_masked_fields` в MCP-ответах и перепроверка эпох на границе страниц.
- **Проверка конфликта со стадиями (`STAGE_GATE_FLS_CONFLICT`):** при сохранении FLS-политики и правил стадии валидатор проверяет, что обязательное на переходе стадии поле не скрыто/не заблокировано на запись для роли, которой разрешён этот переход.

---

## 8. Сводная карта Wire, Outbox-событий и MCP-инструментов

### 8.1. Внутренние Wire HTTP RPC контракты (`POST /internal/v1/...`)

Все запросы подписываются заголовками `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Contract-Hash` + `traceparent`; 4xx/5xx ответы подписываются HMAC; минимальный бюджет: caller `>= 201ms`, receiver `>= 151ms` (`150ms` резерв).

| Модуль-исполнитель | Канонический Wire ID | URL путь | Назначение и ограничения |
|---|---|---|---|
| `EntityDirectory` | `entities.resolve_access_batch` | `POST /internal/v1/entities/authority/resolve-access-batch` | Batch проверка прав до 100 `EntityRef`; `hidden` неразличим от `not_found` |
| `EntityDirectory` | `entities.exists_batch` | `POST /internal/v1/entities/authority/exists-batch` | Batch проверка существования до 100 `EntityRef` |
| `EntityDirectory` | `entities.get_summary_batch` | `POST /internal/v1/entities/authority/get-summary-batch` | Batch выдача кратких карточек (уважает FLS и `expose_summary_to_guests`) |
| `Projects` → `files` | `files.drives.ensure_entity_drive` | `POST /internal/v1/files/drives/ensure-entity-drive` | Создание/синк `ProjectDrive` под `urn:flex:project:<id>:*` (в `apps/files`) |
| `Projects` → `messenger` | `messenger.spaces.ensure_project_space` | `POST /internal/v1/messenger/spaces/ensure-project-space` | Создание/синк пространства проекта в `Chatom` (в `apps/messenger`) |
| `Projects` → `feed` | `feed.groups.ensure_project_group` | `POST /internal/v1/feed/groups/ensure-project-group` | Создание/синк группы ленты проекта в `SocKit` (в `apps/feed`) |

### 8.2. Outbox-события платформенного кольца

- **7 канонических событий жизненного цикла сущностей (`EntityDirectory`, `ADR-N12`):** `core.entity.*.v1` (включая зафиксированные в межклеточном контракте `files` подписки `core.entity.created.v1`, `core.entity.acl_changed.v1`, `core.entity.transferred_company.v1`, `core.entity.merged.v1`, `core.entity.archived.v1`).
- **Синхронизация прав проектов (`Projects`):** обновление `acl_epoch` → Outbox → Redis `acl:principal:sync` + дельта в `files.acl_principal_memberships` + оповещение через Laravel Reverb о разрыве неактуальных WS-сессий (`< 200 мс`).

### 8.3. Полный реестр MCP-инструментов платформенного кольца (канон без точек `^[a-z][a-z0-9_]{2,63}$`)

Все инструменты генерируются AOT из атрибутов `#[ExposeMcp]` на `*Action` и `*Query` (при лимите ответа `clamp(limit, 1, 50)`, потолке `structuredContent <= 16 КБ` / `<= 4 000` токенов каталога, `_fls_masked_fields` и 2-фазном серверном `ConfirmationGate` для всех `[HITL]`):

| Модуль | Имя MCP-инструмента | Класс сценария | Режим / HITL |
|---|---|---|---|
| `Settings` | `settings_list_definitions` | `ListSettingDefinitionsQuery` | Read |
| `Settings` | `settings_resolve_effective` | `ResolveEffectiveSettingQuery` | Read |
| `Settings` | `settings_explain_cascade` | `ExplainSettingsCascadeQuery` | Read |
| `Settings` | `settings_set_override` | `SetSettingOverrideAction` | **HITL** |
| `Settings` | `settings_reset_override` | `ResetSettingOverrideAction` | **HITL** (`destructiveHint`) |
| `SavedViews` | `views_list_saved_views` | `ListSavedViewsQuery` | Read |
| `SavedViews` | `views_get_saved_view` | `GetSavedViewQuery` | Read |
| `SavedViews` | `views_execute_saved_view` | `ExecuteSavedViewQuery` | Read (FLS Anti-Oracle) |
| `SavedViews` | `views_create_saved_view` | `CreateSavedViewAction` | Mutate |
| `SavedViews` | `views_update_saved_view` | `UpdateSavedViewAction` | Mutate |
| `SavedViews` | `views_delete_saved_view` | `DeleteSavedViewAction` | **HITL** (`destructiveHint`) |
| `Projects` | `projects_list` | `ListProjectsQuery` | Read |
| `Projects` | `projects_get` | `GetProjectQuery` | Read |
| `Projects` | `projects_create_from_template` | `CreateProjectFromTemplateAction` | Mutate |
| `Projects` | `projects_manage_members` | `ManageProjectMembersAction` | **HITL** |
| `Projects` | `projects_link_entity` | `LinkEntityToProjectAction` | Mutate |
| `Boards` | `boards_list` | `ListBoardsQuery` | Read |
| `Boards` | `boards_get_cards` | `GetBoardCardsQuery` | Read (FLS-агрегаты) |
| `Boards` | `boards_configure_columns` | `ConfigureBoardColumnsAction` | **HITL** |
| `Boards` | `boards_move_card` | `MoveBoardCardAction` | Mutate (LexoRank Base-62) |
| `Boards` | `boards_plan_sprint` | `PlanSprintAction` | Mutate |
| `SmartProcesses` | `sp_list_types` | `ListSmartProcessTypesQuery` | Read |
| `SmartProcesses` | `sp_describe_type` | `DescribeSmartProcessTypeQuery` | Read |
| `SmartProcesses` | `sp_search_records` | `SearchSmartRecordsQuery` | Read (leakproof sidecar) |
| `SmartProcesses` | `sp_get_record_card` | `GetSmartRecordCardQuery` | Read (`CardLayout` + FLS) |
| `SmartProcesses` | `sp_create_record` | `CreateSmartRecordAction` | Mutate |
| `SmartProcesses` | `sp_update_record` | `UpdateSmartRecordAction` | Mutate |
| `SmartProcesses` | `sp_move_stage` | `MoveSmartRecordStageAction` | **HITL** |
| `SmartProcesses` | `sp_delete_record` | `DeleteSmartRecordAction` | **HITL** (`destructiveHint`) |
| `SmartProcesses` | `sp_evolve_schema` | `EvolveSmartProcessSchemaAction` | **HITL** (`dry_run`, 0 DDL) |
| `SmartProcesses` *(ConstructorSDK)* | `constructors_list_entity_schema` | `ListEntitySchemaQuery` | Read |
| `SmartProcesses` *(ConstructorSDK)* | `constructors_define_custom_field` | `DefineCustomFieldAction` | **HITL** |
| `SmartProcesses` *(ConstructorSDK)* | `constructors_update_card_layout` | `UpdateCardLayoutAction` | **HITL** |
| `SmartProcesses` *(ConstructorSDK)* | `constructors_create_task_template` | `CreateBlueprintAction` | **HITL** |
| `SmartProcesses` *(ConstructorSDK)* | `constructors_instantiate_task_template` | `InstantiateBlueprintAction` | Mutate |
