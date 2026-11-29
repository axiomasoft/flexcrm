# 03. Центральное ядро тарифов, гибридная ролевая система и ACL документов

> **Назначение:** Глобальная карта единого конвейера авторизации и монетизации FlexCRM: 6-ступенчатый fail-closed пайплайн (Tx0/Tx1), тарифы и 4 класса квот `Tariffler` (37 таблиц + Ed25519 `EntitlementSnapshot`), гибридные роли и переключение активной роли (`AzGuard` реальный SPI + DB), 4-контурный анти-оракульный FLS и иерархический ACL документов (`Vaulter` Limited Access + `v_node_ancestors` + 402-ФЗ Legal Hold). Детальная матрица ролей и SQL: [`specs/S04-access-tariffs-roles-and-dms-acl.md`](specs/S04-access-tariffs-roles-and-dms-acl.md) и [`specs/access/`](specs/access/).

---

## 1. Единый 6-ступенчатый Fail-Closed конвейер (Tx0/Tx1, без 2-го соединения к БД)

Любой запрос к REST API, MCP, `Vaulter`, `Chatom` или `SocKit` проходит строго упорядоченный **6-ступенчатый конвейер по Архитектуре A (Tx0 Prepare + Tx1 Fence & RLS, `ADR-019`, `ADR-022`)**.
- **Чистый Zero-Workaround SPI инициализации транзакций `AzGuard` (`P0.3` `AzGuard\Contracts\Storage\TransactionContextInitializer`, `L2-04`, `L2-05`, `R2-03`):**
  - Поскольку таблицы `access.acc_active_role_sessions`, `acc_user_role_assignments`, `acc_role_permissions` и `azg_*` защищены `ENABLE + FORCE RLS`, апстрим `azguard` (`P0.3`) предоставляет продуктово-нейтральный SPI **`AzGuard\Contracts\Storage\TransactionContextInitializer`** (регистрируемый в конфиге как **`storages.default.transaction_initializer`** и проверяемый `config.schema.json`).
  - **Путь чтения Tx0 (`StorageReadSession`, `L2-04`):** `AzGuard` сам вызывает `TransactionContextInitializer` внутри **`StorageReadSession`** **немедленно ПОСЛЕ** `START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY` (до первого защищённого запроса на свежем пулированном соединении), исполняя 7-аргументную `SECURITY DEFINER` функцию **`access.init_tenant_tx_ctx_v1(p_account_id, p_company_id, p_actor_id, p_mode, p_resource_ref, p_incarnation, p_recovery_gen)`** (выставляет 6 верифицированных транзакционных `flexcrm.*` GUC и сверяет `public.tenant_binding`), сохраняя внешний обработчик записи на **`DB::transactionLevel() === 0`** (0 write-блокировок, 0 второго одновременного соединения к БД).
  - **Единый корень записей в авторитет `AzGuard` (`Storage::inTransaction()`, `L2-05`):** команды, мутирующие `azg_*` / `acc_*` (смена роли, выдача/отзыв назначений, правка ролей), входят в **`Storage::inTransaction()`** строго с **`DB::transactionLevel() === 0`** (нельзя оборачивать запись `AzGuard` в заранее открытый хостом `DB::transaction()`). На **каждой попытке** транзакции `AzGuard` вызывает `TransactionContextInitializer` **немедленно ДО `lockPanel($panel)`**, исполняя ту же 7-аргументную `access.init_tenant_tx_ctx_v1(...)` до первого защищённого обращения, и атомарно коммитит доменную запись + инкремент `access.acc_epoch_fence` + запись в outbox в этом единственном корне.
- **Tx1 Fence без 2-го соединения:** внутри короткой write-транзакции Tx1 выполняется узкая `SECURITY DEFINER` проверка **`access.verify_epoch_fence_v1(p_actor_id, p_company_id, p_expected_epoch)`** (доступна всем тенантным ролям `*_runtime`/`*_worker` без прямых прав на таблицы `access.*`, `L2-10`), полностью исключая удвоение RAM PG-бэкендов и детерминированный deadlock пула PgBouncer (`pool_mode = transaction`).

```mermaid
flowchart LR
    REQ["Входящий запрос / Job / MCP\n(actor_id, account_id, company_id, active_role_id)"] --> S1
    subgraph TX0["Tx0: Prepare (outer txLevel === 0; StorageReadSession -> TransactionContextInitializer -> access.init_tenant_tx_ctx_v1)"]
        S1["1. Identity & Tenant Boundary\n(H1 membership + SafeTenantRuntime L1/L2)"] --> S2
        S2["2. Central Tariff Gate\n(Ed25519 EntitlementSnapshot + TariffEntitlementRestriction)"] --> S3
        S3["3. Active Role Filter (DSD = 1)\n(ActiveRoleGrantCondition + AI Dual-Narrowing)"] --> S4
        S4["4. Hybrid RBAC + ABAC + FLS\n(AzGuard + DB Roles + FLS Write/Query Guard)"] --> S5
        S5["5. Resource & DMS ACL\n(Scope + Vaulter Limited Access + v_node_ancestors + 402-FZ)"]
    end
    subgraph TX1["Tx1: TenantSqlTransaction (Single DB Conn; Authority writes via Storage::inTransaction from txLevel=0 -> init_tenant_tx_ctx_v1 before lockPanel)"]
        FENCE["6-GUC CTE + access.verify_epoch_fence_v1\n(access/org/role epochs; drift -> 403/409)"] --> S6
        S6["6. PG 19 ENABLE+FORCE RLS\n+ Post-Query FLS Recursive Allowlist Projector"]
    end
    S5 --> FENCE
    S1 -- "401 / 403" --> DENY["Fail-Closed Deny (RFC 9457)"]
    S2 -- "402 / 403 / 503" --> DENY
    S3 -- "403 role_inactive" --> DENY
    S4 -- "400 / 403" --> DENY
    S5 -- "403 / 404 / 423" --> DENY
```

- **AI Dual-Narrowing (инвариант для MCP/агентов):**
  $$\text{EffectiveAccess} = \text{Tariff}(\text{Account}) \cap \text{AgentRole} \cap \text{ToolAllowlist} \cap \text{OAuthScope(RFC 8707)} \cap \text{UserActiveRole(Company)} \cap \text{ResourceACL} \cap \text{PG19\_RLS}$$
- Даже `company_owner` / `SuperAdmin` не может обойти тарифный запрет (`TariffEntitlementRestriction(exemptsSuperAdmin: false)`).

---

## 2. Центральное ядро тарификации и квот (`Tariffler`, 37 таблиц `trf_*`)

### 2.1 Модель ортогональных слотов и Ed25519 `EntitlementSnapshot` (`ADR-025`, `ADR-026`)
Все модули и вертикали присутствуют в Golden Template (Single Max Codebase) и гейтируются слотами `trf_assignment_revisions.slot`:

| Слот (`slot`) | Приоритет | Назначение | Канонические ключи фич (`trf_plan_terms`) |
|---|---|---|---|
| `slot = 'plan'` | `100` | Базовый тариф (`solo → smb_pro → enterprise`, наследование `base_version_id`) | `org.*`, `crm.*`, `tasks.*`, `vaulter.*`, `comms.*`, `soc.*`, `ai.*` |
| `slot = 'app:construction'` | `200` | Отраслевая вертикаль «Строительство» | `vert.construction.*` (`enabled`, `objects.max`, `smeta_ai`, `external_submit`) |
| `slot = 'app:tenant_commerce'` | `200` | Внутренний модуль коммерции (`Commerz`, `schema_scope=tenant`) | `commerce.*` (`catalog`, `b2b_quotes`, `inventory`, `storefront`) |
| `slot = 'app:attendance'` | `200` | Учёт рабочего времени (ТК РФ / Т-13) | `attendance.*` (`core.enabled`, `history_months`) |
| `slot = 'addon:*'` | `300` | Докупки ресурсов (`ai_pack`, `storage`, `seats_extra`, `compliance_archive`) | `ai.credits.topup_pool`, `ai.overdraft_consent`, `storage.gb.extra`, `org.seats.extra` |
| `trf_overrides` | `1000` | Индивидуальные корпоративные условия / kill-switch / `provision-sim` | `local_block`, `narrow_limit`, `replace_rule` |

- **Кэш `EntitlementSnapshot` (`DecideAccess::decideMany`, `PR-8 SignedSnapshotExporter`):** подписанный Ed25519 JSON (плоский конверт с раздельными подписанными дедлайнами **`expires_at` = `300s`** [write TTL] и **`read_stale_until` = `900s` (`15m`)** [жёсткий потолок чтений, без `86400s` и без третьего поля], состоянием `grace_over_quota` и поддержкой same-epoch продления при идентичной политике и более новом `issued_at`) хранится в Redis (**`TTL = 300s`**, мгновенная инвалидация через pub/sub по `policy_epoch`) с резервной копией в `org.org_entitlement_cache` (свыше `expires_at` (`300s`) для записи и свыше `read_stale_until` (`900s`) для чтения — жёсткий fail-closed **`503 entitlement_snapshot_stale`**; поддельная подпись → `403 entitlement_unverifiable`). На горячем read-path выполняется **0 синхронных запросов в Control Plane БД**.
- **Каноническое представление безлимита (`L2-28`):** во **всех** схемах, каталогах (`tariff-catalog.json`), командах провижининга и снимках безлимитная квота обозначается строго как **`null`** (сентинел `"-1"` полностью выведен из обращения), что напрямую соответствует `Tariffler` `RuleState::Unlimited` с `CoverageDecision::$limitMinor === null`; конечные лимиты передаются строго неотрицательными десятичными строками (`NUMERIC(38,0)`).
- **Коды отказов (RFC 9457, `L2-40`):** выключенная фича → `403 tariff_feature_disabled`; превышение квоты (Class B/C/D) → единый код **`402 quota_exceeded`**; rate limit → `429 rate_limit_exceeded`. **Жёсткий запрет автоудаления клиентских данных при over-quota** (переход в Restricted Write / Read-Only ради 5-летнего хранения 402-ФЗ).

### 2.2 Четыре класса квот

| Класс | Примеры в FlexCRM | Истина и исполнение |
|---|---|---|
| **Class A: Feature Flags** | `vert.construction.*`, `commerce.*`, `org.holding_mode` | Подписанный `EntitlementSnapshot` → `EnsureFeatureLicensed` + `TariffEntitlementRestriction(exemptsSuperAdmin: false)`. |
| **Class B: Occupancy / Capacity** | Активные `seats`, компании в холдинге, активные AI-агенты | Синхронный Wire RPC в Control Plane (`SeatOccupancy` + D6 lock order, split-phase `prepare*`/`executePrepared*`); fail-closed `503` при недоступности CP. |
| **Class C: High-Cardinality Caps** | `crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max` | Потолок `limit_minor` (`?string`, `null` = unlimited) из `EntitlementSnapshot`; фактический счётчик атомарно обновляется через узкую `SECURITY DEFINER` операцию **`access.consume_entity_quota_v1(p_company_id, p_metric_key, p_limit_minor, p_delta)`** (и при необходимости `access.consume_account_quota_v1(...)`) над **`access.acc_quota_counters`** под `pg_try_advisory_xact_lock` → `409 command_in_progress` (0 строк в CP БД, 0 прямых прав клеток на таблицы `access.*`). |
| **Class D: Consumables & Gauges** | `storage.active_bytes` (отдельно от `storage.legal_hold_bytes`), `ai.credits` | `StorageGauge` + 2-фазный `ControLLM` Wire v2 (`reserve → authorize_dispatch [dispatch_authorized===true && replayed===false && localCasAcquired===true] → capture/overdraft/release`) + `PR-9 RefundFreeze` перед PSP-рефандом. |

---

## 3. Гибридная ролевая система и переключение активной роли (`AzGuard` Real SPI)

`corex-access` (`#[PolicyOnly]`-обход) **отклонён**. Модуль `apps/crm-core/AccessControl` интегрируется с `AzGuard\*` строго по проверенному реальному SPI (`ADR-020`, `ADR-021`):
- **Реальные контракты `AzGuard\*` (`L2-29`, `L4-32`):** `EvaluationContext`; источник ролей реализует контракт `P0.3` **`DynamicRoleSource`** (`ProvidesGrants` + `FiltersQueries`), при этом SQL-фильтрация на условиях/ограничениях (`GrantCondition`/`Restriction`/`Policy`) реализуется строго через **`FiltersAccessQueries`** (запрет `FiltersQueries::contextsCovering()` действует именно на условия и ограничения); `RestrictionResult::pass()` / `RestrictionResult::deny('snake_case_reason')` (без точек); вариативные `AccessPredicate::all()/any()`.
- **Пакетная проверка прав (Pre-Rerank RAG & Bulk ACL, `L2-29`):** хост-адаптер использует исключительно реальные пакетные методы — **`AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)`** (возвращает `DecisionSet`) и **`Vaulter\Drive\Access\AccessResolver::evaluateMany($actor, $nodes)`** (возвращает `GrantSet` по каждому узлу, проверяется способность `Ability::View`), коррелируя ответы по ID ресурса и отбрасывая отсутствующие/запрещённые элементы до reranker.
- **Адаптивная SQL-компиляция скоупов (`ADR-023`):** `PreResolvedOrgScopeCompiler` + `Visibility::visibleTo()` компилируют `own | department | department_tree | company | holding_tree` + `stage_scope_json` + `crm_entity_shares` в индексированные PG 19 предикаты `= ANY($uuid[])` (с защитой от лимита 65,535 bind-параметров PG и без внешнего ReBAC-кластера SpiceDB/OpenFGA).
- **Upstream PRs в `azguard` (`P0.3`):** **`PR-A1` `CacheKeySaltProvider`** (инъекция контекстной соли с `active_role_id`, `company_id`, `role_revision`, `policy_epoch` в `PermissionSetCache.php:77–92`, исключающая отравление кэша при смене роли), **`PR-A2`** динамический resolver подключения БД на `StorageRegistry` **+ чистый zero-workaround SPI `AzGuard\Contracts\Storage\TransactionContextInitializer`** (`storages.default.transaction_initializer`, вызываемый `AzGuard` внутри `StorageReadSession` сразу после `START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY` и внутри `Storage::inTransaction()` сразу ДО `lockPanel($panel)` на каждой попытке для запуска 7-аргументной `access.init_tenant_tx_ctx_v1(...)` до первого защищённого запроса; все три ключа `cache.salt_provider`, `storages.*.connection_resolver` и `storages.*.transaction_initializer` регистрируются в `AzGuardOptions.php` и `config.schema.json`), `PR-A3` компиляция PG `= ANY(...)` в `PredicateCompiler`, `PR-A4` `DynamicRoleSource`.

### 3.1 Каталог 8 системных ролей + Clone-to-Customize (БД `access.acc_roles`)

Системные роли неизменяемы (`is_system = true`), но клонируются в пользовательские роли компании. Анти-эскалация запрещает выдавать права или уровень FLS выше собственного; последнего `company_owner` защищает `DEFERRABLE INITIALLY DEFERRED` триггер.

| Код системной роли | Потолок скоупа (`rank`) | Ключевые доменные права и профиль FLS |
|---|---|---|
| `company_owner` | `holding_all` (`10`) | Полный доступ (в границах тарифа), управление юрлицами холдинга (`org.holding_mode`), `read_write` на финансы/маржу. |
| `company_admin` | `company` (`20`) | Управление отделами/ролями/настройками своей компании (не может удалить `company_owner`), CRM `read_write`, зарплата по политике. |
| `department_head` | `department_tree` (`40`) | Просмотр/правка сделок и задач дерева своих отделов (`lead_only`), без удаления/экспорта; `amount` `read_only`, `cost_price` `hidden`. |
| `accountant` | `company` (`50`) | Сделки только на финансовых стадиях (`contract_signed`/`invoice`/`won`), реквизиты/акты/КП `read_only` / `read_write`, без удаления CRM. |
| `sales_manager` | `department` (`60`) | Чтение в рамках отдела (`any_membership`), создание/правка `own` сделок и задач; `cost_price`/`margin` `hidden`. |
| `employee` | `own` (`65`) | Свои задачи, личный диск, публичные папки, корпоративная лента и мессенджер. |
| `ai_agent_service` | `company` (`70`) | Потолок профиля агента (`view + create_draft`, мутации только через 2-фазный HITL `ConfirmationGate`); `salary`/`passport`/`bank_account` `hidden`. |
| `external_auditor` | `company` (`90`) | Строго `read_only` без экспорта; `contact.phone`/`email` `masked`, `salary` `hidden`. |

### 3.2 Переключение активной роли (ANSI/INCITS 359 DSD, `|active_roles| = 1`)

Пользователь с несколькими ролями в компании всегда работает строго под **одной** выбранной ролью (`access.acc_active_role_sessions`). **`ActiveRoleGrantCondition implements GrantCondition, FiltersAccessQueries`** подавляет все гранты с `role_id !== active_role_id` на проверках и в `Visibility::visibleTo()`.

| Канал клиента | Источник `active_role_id` | Поведение при расхождении / отзыве роли |
|---|---|---|
| **Web / SPA** | `acc_active_role_sessions` (авторитет) + заголовок `X-Active-Role-Id` | Несовпадение заголовка → `409 active_role_mismatch`; отзыв роли → `403 role_inactive` + `switchable_roles[]` (без тихого отката!). |
| **API Key / OAuth 2.1** | `api_key` жёстко привязан к 1 `(company_id, role_id)`; JWT `<= 15m` несёт `session_epoch` | `switch-role` для API-ключа → `403 role_switch_forbidden_for_api_key`; смена эпохи инвалидирует JWT на Tx1 fence. |
| **Queue Jobs** | `ExtensionRef('flexcrm:org_scope')` через `QueueContextBoundary` | Воркер сверяет `active_role_id`, `role_revision`, `access_epoch` до выполнения джобы; устаревший контекст → fail-closed. |
| **MCP / AI (`McpHub`)** | RFC 8693 delegated token (`sub = user_id`, `act.sub = agent_id`, RFC 8707 `aud`) | Token Passthrough запрещён; Boundary-Free схема отвергает `activeRoleId`/`companyId` в аргументах инструмента. |

```mermaid
sequenceDiagram
    participant Client as Client (Web / API / MCP)
    participant CRM as apps/crm-core (AccessControl)
    participant DB as acc_hex (access + integration)
    participant COMMS as apps/comms-social (Reverb)
    participant FILES as apps/office-files (Vaulter / Collab)

    Client->>CRM: POST /api/v1/auth/switch-role (company_id, role_id)
    CRM->>DB: Tx0 (StorageReadSession -> TransactionContextInitializer -> access.init_tenant_tx_ctx_v1): Verify active assignment in acc_user_role_assignments
    CRM->>DB: Storage::inTransaction (from txLevel=0 -> init_tenant_tx_ctx_v1 before lockPanel): Upsert acc_active_role_sessions (session_epoch++), write azg_audit_log + bump acc_epoch_fence + Outbox ActiveRoleSwitched
    CRM-->>Client: 200 OK (active_role_id, role_revision, session_epoch, ui_capabilities)
    DB-. "Outbox ActiveRoleSwitched" .-> COMMS
    COMMS->>COMMS: Disconnect stale Reverb WS channels for session
    DB-. "Outbox ActiveRoleSwitched" .-> FILES
    FILES->>FILES: Bump v_collaboration_permission_versions + Redis kick Yjs/Univer live rooms
    Note over Client,DB: Revoked active role -> deterministic 403 role_inactive + switchable_roles (no silent fallback)
```

---

## 4. 4-контурный анти-оракульный Field-Level Security (FLS, `ADR-024`)

Единая неизменяемая `ResolvedFieldPolicy` вычисляется в Tx0 из `acc_role_permissions.field_policy_json` с линейным порядком `Hidden(0) < Masked(1) < ReadOnly(2) < ReadWrite(3)` (пересечение = `min()`) и исполняется `FieldPolicyEnforcer` на **4 контурах**:
1. **Контур 1 — Write Guard (Pre-Hydration):** блокирует запись в поля `< ReadWrite` и значения `> max_write_value` до гидратации модели (`403 field_write_forbidden`, закрывает CWE-915 Mass Assignment).
2. **Контур 2 — Recursive Allowlist Read Projector:** `Model::toArray()` / `toJson()` запрещены CI-гейтом; проектор физически исключает `hidden`-ключи и детерминированно маскирует `masked`-поля.
3. **Контур 3 — Query Planner Anti-Oracle Guard:** `?filter`, `?sort`, `?group_by`, `?distinct`, `?agg` разрешают **только `mode >= ReadOnly`** (блокируя как `hidden`, так и `masked`, что закрывает binary-search и `argmax`-оракулы по марже, зарплате и ИНН). Рекурсивный разбор AST (`$and`/`$or`, dot/JSONB paths); на `hidden` и несуществующие поля возвращается **идентичный `400 invalid_query_field`** (защита от schema probing). Полнотекстовый поиск разделён на `search_vector_public` и `search_vector_pii` (маржа/зарплата не индексируются).
4. **Контур 4 — MCP & RAG Redaction:** запрещённые поля исключены из векторов `ai_knk`; чанки фильтруются по ACL **до** top-K similarity; весь вывод MCP проходит `projectRead()` с Dual-Narrowing политикой.

---

## 5. Иерархический ACL документов (`Vaulter` Limited Access + Closure Table + 402-ФЗ)

| Сценарий видимости | Каноническая реализация в FlexCRM поверх `Vaulter` | Ключевой инвариант / Upstream PR (`ADR-028`, `ADR-029`, `ADR-033`) |
|---|---|---|
| **Персональные / Корпоративные / Отдельские папки** | Drives `personal`, `company` + subtree-гранты субъектам `(user, id)`, `(acc_role, active_role_id)`, `(org_company, id)`, `(org_department, id)` | Публичный upstream **`EnumeratingAzGuardPermissionDriver`** (явная capability-реализация `Vaulter\Drive\Contracts\Access\PermissionDriver`, **не** `NonEnumeratingPermissionDriver` и без наследования от `final AzGuardPermissionDriver`!) с привязкой хост-`SubjectEnumerator`, возвращающего `[user, active_role_id, company, active_departments]`. |
| **Конфиденциальная подпапка / исключение сотрудника внутри общей папки** | Нативный **Limited Access (`inherit_grants = false`)** + материализованная **Closure Table `files.v_node_ancestors` (`crosses_boundary boolean`)** | **Явный `DENY` (`PR-V1`) ОТКЛОНЁН!** `v_node_ancestors` с частичным индексом `WHERE crosses_boundary = FALSE` даёт индексную проверку видимости без рекурсивных CTE и без поломки монотонности Vaulter. |
| **Документы CRM / Задачи / Стройобъекта + Live Collab** | Drives `crm_entity` / `vertical_object` + локальная проекция `files.crm_entity_acl_entries` (`SELECT`-only для `office_files_runtime`, пишет только `office_files_worker`) | При смене прав или `ActiveRoleSwitched` публикуется `EffectivePermissionsChanged` → синхронный bump `v_collaboration_permission_versions` + Redis control-сигнал ревокации Yjs/Univer комнат. Пакетная проверка узлов — через `AccessResolver::evaluateMany($actor, $nodes)` (`L2-29`). |
| **Защита от удаления (402-ФЗ Legal Hold)** | Хост-таблица `files.doc_legal_holds` (заморозка target/drive/basis при `UPDATE`) + upstream **`NodeDeletionGuard` SPI** → **`HTTP 423 Locked`** | Проверяется на **всех 5 путях удаления** (`TrashNodeAction`, `PurgeNodeAction`, `DeleteDriveAction`, `PurgeDriveStepAction`, `DeleteFileRevisionAction`). |

> [!CAUTION]
> **Две верифицированные ловушки реального кода `vaulter*` (`L1-08`, `L1-09`, `L2-23`):** (1) стандартный `final AzGuardPermissionDriver` реализует `NonEnumeratingPermissionDriver` и не поддерживает перечисление ролевых субъектов — поэтому `P0.4` поставляет публичный **`EnumeratingAzGuardPermissionDriver`** поверх `Vaulter\Drive\Contracts\Access\PermissionDriver` с привязкой хост-`SubjectEnumerator`; (2) `PurgeDriveStepAction` ранее читал `$drive` внутри `Tenancy::without()` и возвращал `true` при невидимой под `FORCE RLS` строке — в `P0.4` доверенная ссылка на тенанта передаётся в джобу, и все 3 транзакционных GUC выставляются одним параметризованным `SELECT set_config(..., ..., true)` **ДО** первого запроса `$drive` (используя реальное поле `$drive->tenant_id` и отличая неверифицируемый lookup от завершённого purge)!

---

## 6. Навигация по матрице прав, ADR и upstream-PR

- **Полная спецификация прав, 8 ролей, `acc_epoch_fence`, FLS и Vaulter ACL:** [`specs/S04-access-tariffs-roles-and-dms-acl.md`](specs/S04-access-tariffs-roles-and-dms-acl.md) и директория [`specs/access/`](specs/access/).
- **DDL схем `entitlements`, `access`, `files` (`v_node_ancestors`, `doc_legal_holds`):** [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md).
- **Кластеры решений (`ADR-019..ADR-034`):** [`DECISIONS.md`](DECISIONS.md), [`decisions/03-access-roles-tariffs.md`](decisions/03-access-roles-tariffs.md) и [`decisions/04-dms-vaulter-office.md`](decisions/04-dms-vaulter-office.md).
- **Доменные гайды, upstream-PRs (`P0.1`, `P0.3`, `P0.4`) и фаза внедрения:** [`domains/03-digital-office-dms-vaulter-calendar-attendance.md`](domains/03-digital-office-dms-vaulter-calendar-attendance.md), [`domains/05-monetization-tariffs-billing-commerce-aifina.md`](domains/05-monetization-tariffs-billing-commerce-aifina.md), [`specs/S05-safety-invariants-quotas-and-upstream-prs.md`](specs/S05-safety-invariants-quotas-and-upstream-prs.md) и [`phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md).
