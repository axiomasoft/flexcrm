# S05.1b — Привязка к SPI `AzGuard\*`, Redis-кэш 4 эпох и 4-контурный FLS (`Read`, `Write`, `Anti-Oracle`, `Export`)

> **Модульный срез спецификации:** [`../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 2. Привязка к реальным PHP-интерфейсам `AzGuard\*` и кросс-клеточный Redis-кэш 4 эпох

### 2.1. Точная таблица привязки к реальным SPI `AzGuard\*` (верифицировано по `.private-vendor/azguard`)

Все 8 целевых SPI (и 6 сопряжённых SPI из `01-live-private-vendor-spi-catalog.md`) реализуются в модуле `modules/crm/Access` (`FlexCrm\Modules\Access\Infrastructure\AzGuard\*`) без модификации `.private-vendor/azguard` и без загрузки вендорных миграций (**S21**, `auto_load_migrations = false`).

| # | Реальный PHP-интерфейс `AzGuard\*` *(+ родительские SPI)* | Точная верифицированная сигнатура методов (`.private-vendor/azguard`) | Реализация в `modules/crm/Access` | Контракт исполнения в FlexCRM (Tx0 / Tx1) |
|---|---|---|---|---|
| **1** | **`AzGuard\Contracts\Sources\ProvidesPermissions`** *(extends `Source`)* | `public function id(): string;`<br>`public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable;` *(returns `iterable<PermissionDefinition>`)*<br>`public function isDynamic(): bool;` | `CompiledPermissionCatalogSource` | Возвращает `id() = 'flexcrm.compiled_catalog'`, `isDynamic() = false` (статический AOT-каталог). Читает OPcache-массив `bootstrap/cache/access_catalog.php`, собранный `ManifestCompiler` из всех `PermissionCatalogContributor`, с 0 I/O в рантайме. |
| **2** | **`AzGuard\Contracts\Sources\DynamicRoleSource`** *(extends `FiltersQueries`, `ProvidesGrants`, `Source`)* | `public function id(): string;`<br>`public function catalogRevision(EvaluationContext $context): int\|string;`<br>`public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable;` *(`iterable<Grant>`)*<br>`public function volatility(): Volatility;`<br>`public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection;` | `DatabaseDynamicRoleSource` | Загружает пользовательские динамические роли из `access.acc_roles` + `access.acc_role_permissions` + `access.acc_role_assignments` в `acc_<hex>`. `catalogRevision()` возвращает составной ревизионный ключ `"{$policyEpoch}:{$roleEpoch}:{$catalogHash}"` для O(1) инвалидации; `volatility()` возвращает `Volatility::Dynamic`; `contextsCovering()` выдаёт кандидатов скоупов (`company`, `department_subtree`, `project`, `pipeline`, `resource`) без загрузки полных списков. |
| **3** | **`AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator`** *(extends `AssignmentScopeEvaluator`)* | `public function validate(AssignmentScopeDefinition $definition, ?AssignmentScopeDefinition $registered): void;`<br>`public function allows(AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved): bool;`<br>`public function allowsMany(array $checks): array;`<br>`public function eligibleContexts(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition, Builder $contexts): bool;` | `OrgLtreeAssignmentScopeEvaluator` | Вычисляет привязку роли к узлу оргструктуры (`account`, `company`, `department_subtree`). В `eligibleContexts()` сужает `$contexts` через адаптивный SQL: `department_id = ANY($ids)` при `<= 128` узлах или `dept_path <@ $ltree` при `> 128` узлах, возвращая `true` (избегая `VisibilityNotSupportedException 'scope_query'` и лимита 1000 рантаймов). |
| **4** | **`AzGuard\Contracts\Scopes\ResourceScopeResolver`** | `public function resolve(object $resource, ?AccessScope $selected = null): AccessScope;` | `EntityResourceScopeResolver` | Преобразует любую доменную сущность (`EntityRef` или модель с `account_id`, `company_id`, `org_path`, `project_id`, `board_id`) в канонический `AccessScope` (`TenantRef` + контекст назначения `company` / `department_subtree` / `project` / `pipeline` / `resource`). Для внешних ресурсов (`construction.site`, `projects.project`) возвращает точечный ресурсный скоуп. |
| **5** | **`AzGuard\Contracts\Authorization\GrantCondition`** | `public function allows(Grant\|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool;` | `ActiveRoleGrantCondition`<br>*(+ `StageScopeGrantCondition`, `AbacCaveatGrantCondition`)* | **`ActiveRoleGrantCondition`** гарантирует инвариант `\|active_roles\| = 1`: возвращает `true` **тогда и только тогда**, когда вклад принадлежит текущей `active_role_id` из `access.acc_active_role_sessions` (либо является явным ресурсным шаром `access.acc_entity_shares`, валидным для текущей роли). `StageScopeGrantCondition` проверяет `stage_id ∈ allowed_stage_ids`. |
| **6** | **`AzGuard\Contracts\Authorization\Restriction`** *(+ `FiltersAccessQueries` для exact list queries)* | `public function key(): string;`<br>`public function appliesTo(AccessRequest $request, EvaluationContext $context): bool;`<br>`public function check(AccessRequest $request, EvaluationContext $context): RestrictionResult;`<br>`public function exemptsSuperAdmin(): bool;` | `TariffEntitlementRestriction`<br>`AppSeatEntitlementRestriction`<br>`OverQuotaReadOnlyRestriction` | Непреодолимые ограничения (никогда не выдают доступ, только режут). **`exemptsSuperAdmin(): bool` строго возвращает `false`** во всех трёх классах — владелец аккаунта не обходит `AccountTariff` и `UserAppSeat`. Реализуют также `FiltersAccessQueries::predicate()`, возвращая `AccessPredicate::pass()` при неприменимости и `AccessPredicate::deny()` при отсутствии слота/места. |
| **7** | **`AzGuard\Contracts\CacheKeySaltProvider`** | `public function saltDimensions(EvaluationContext $context): array;` *(`array<string, string>`)* | `FourEpochCacheKeySaltProvider` | Возвращает 7-компонентную соль `['acc' => $accountId, 'cmp' => $companyId, 'role' => $activeRoleId, 'rev' => (string)$revEpoch, 'pol' => (string)$policyEpoch, 'rol' => (string)$roleEpoch, 'seat' => (string)$appSeatEpoch]`, обеспечивая мгновенную O(1) инвалидацию кэша AzGuard без `KEYS`/`SCAN`. |
| **8** | **`AzGuard\Contracts\Storage\TransactionContextInitializer`** | `public function initialize(ConnectionInterface $connection, ?string $panel = null): void;` | `FlexCrmGucTransactionInitializer` | Внутри открытой транзакции `Tx1` в 1 RTT проверяет `public.tenant_binding` и выставляет `set_config('flexcrm.*', ..., true)` (`is_local = true`) для всех 7+ канонических GUC (`account_id`, `active_company_id`, `company_mode`, `visible_company_ids`, `actor_user_id`, `active_role_id`, `org_scope_ltree`, `licensed_slots`, `read_verticals`, `write_verticals`). Сессионные `SET` и `pg_advisory_lock` запрещены (`S08`, `S09`). |

**Сопряжённые живые SPI `AzGuard\*`, замыкающие конвейер:**

| Реальный SPI `AzGuard\*` | Ключевой метод | Реализация в `Access` | Назначение |
|---|---|---|---|
| `AzGuard\Contracts\Sources\FencesReads` | `state(Panel $panel, TenantRef $tenant): StateToken` | `EpochFenceReadGuard` | Читает `StateToken` из 4 эпох до и после чтения источника (до 3 повторов, затем `consistency_error`), стыкуется с `access.verify_epoch_fence_v1`. |
| `AzGuard\Contracts\Authorization\FiltersAccessQueries` | `predicate(AccessRequest $req, string $type, EvaluationContext $ctx, Grant\|RoleContribution\|null $c = null): AccessPredicate` | `AccessScopeQueryFilter` | Транслирует `Restriction`, `GrantCondition` и `DataScope` в эквивалентное boolean-дерево `AccessPredicate` для `LeakproofQueryCompiler` (явная обработка SQL `NULL`). |
| `AzGuard\Contracts\Authorization\BeforeHook` / `AfterHook` | `before(...)` / `after(...)` | `Tx0GuardBeforeHook` / `ExplainTraceAfterHook` | `BeforeHook` проверяет `DB::transactionLevel() === 0` (S04 → `AuthorityInOpenTransactionException`); `AfterHook` пишет 7-ступенчатую трассу для `access_explain_decision`. |
| `AzGuard\Contracts\Changes\ChangeParticipant` | перехват мутаций `GrantManager` / `PermissionManager` | `AntiEscalationChangeParticipant` | Блокирует правку собственной `active_role_id`, применяет Poset-проверку `AntiEscalationPolicyGuard` и инкрементирует `role_epoch` в той же `Tx1`. |
| `AzGuard\Contracts\Subjects\AzGuardSubject` / `SubjectResolver` | резолюция субъекта | `FlexCrmActorSubject` / `ActorSubjectResolver` | Проецирует `SecurityActor` (штатный сотрудник vs `per_seat_standalone` внешний участник) в `SubjectRef`. |

---

### 2.2. Формула Redis-ключа кэша 4 эпох в кластерном hash-tag `{authz:<accountId>}`

Чтобы гарантировать отсутствие ошибок `CROSSSLOT Keys in request don't hash to the same slot` в Redis Cluster и выполнять атомарную проверку всех 4 эпох + чтение кэшированного решения за **1 RTT** (`EVALSHA_RO`), **все** ключи авторизации одного аккаунта привязываются к единому hash-tag **`{authz:<accountId>}`**:

#### Каноническая схема ключей Redis

```text
1. Реестр 4 эпох аккаунта и субъектов (Redis Hash, 1 слот на аккаунт):
   KEY   = {authz:<accountId>}:epochs
   FIELD = pol                        -> <policy_epoch:int>      (тарифы, права ролей, FLS, каталог)
   FIELD = rev:<actorId>              -> <rev_epoch:int>         (отзыв токенов/сессий, suspend, MFA)
   FIELD = rol:<actorId>              -> <role_epoch:int>        (смена active_role_id, назначений ролей)
   FIELD = seat:<actorId>             -> <app_seat_epoch:int>    (выдача/отзыв/перенос/даунгрейд AppSeat)
   FIELD = cat                        -> <catalog_sha256_16hex>  (префикс SHA-256 JCS каталога прав)

2. Снимки вычисленного контекста доступа AuthzContextToken (String, TTL = 300s):
   KEY   = {authz:<accountId>}:ctx:<companyId>:<actorId>:<activeRoleId>:<rev_epoch>:<policy_epoch>:<role_epoch>:<app_seat_epoch>
   VALUE = base64url(zlib_compress(JCS(AuthzContextPayload))) || "." || base64url(Ed25519_Sign(payload_bytes))
   SIZE  = ~950 B (включает effective_permissions, data_scopes, fls_policy_map, visible_company_ids, org_scope_ltree, licensed_slots, read/write_verticals)

3. Кэш наборов прав AzGuard (внутренний кэш движка, соль от FourEpochCacheKeySaltProvider, TTL = 300s):
   KEY   = {authz:<accountId>}:azg:pset:<panel>:<actorId>:<sha256(acc|cmp|role|rev|pol|rol|seat|cat)>

4. Кэш резолюции AppSeat (внутренний слот тарификации, отдельный hash-tag {ent:<accountId>}):
   KEY   = {ent:<accountId>}:snapshot:<policy_epoch>             (подписанный Ed25519 EntitlementSnapshot v2, < 16 KiB)
   KEY   = {ent:<accountId>}:seats:<app_seat_epoch>              (Redis Hash: "<actorId>:<slotKey>" -> JSON{allocation_id, seat_ordinal, status, custody_proof, signing_kid})

5. Кэш видимых UI-слотов AppPlacements и федеративных грантов (iFina / verified_partner):
   KEY   = {authz:<accountId>}:app_grant_epoch:<installedAppId>  (удаляется мгновенно при отзыве AppSeat/роли)
   KEY   = {ui:<accountId>}:placements:<actorId>:<role_epoch>:<app_seat_epoch>
```

#### Протокол чтения, инвалидации и fail-closed fallback (без `SCAN`/`DEL` штормов)

1. **Атомарное чтение в `Tx0` (1 RTT `EVALSHA_RO` на слоте `{authz:<accountId>}`):**
   - Lua-скрипт читает из `{authz:<accountId>}:epochs` поля `pol`, `cat`, `rev:<actorId>`, `rol:<actorId>`, `seat:<actorId>`.
   - Если хотя бы одно поле отсутствует (`NIL`) — возвращает `CACHE_MISS` (холодный старт / eviction).
   - Собирает точный ключ `{authz:<accountId>}:ctx:<companyId>:<actorId>:<activeRoleId>:<rev>:<pol>:<rol>:<seat>` и возвращает его вместе с вектором `(rev, pol, rol, seat)` и `cat`.
2. **Мгновенная O(1) инвалидация при мутациях (post-commit после `Tx1`):**
   - При изменении `rev_epoch`, `policy_epoch`, `role_epoch` или `app_seat_epoch` в PG 19 `access.acc_account_epochs` / `access.acc_subject_epochs` воркер/хук выполняет **один** `HSET` (monotonic `MAX(old, new)` через Lua) в `{authz:<accountId>}:epochs`.
   - Старые ключи `:ctx:*` и `:azg:pset:*` мгновенно становятся недостижимыми без `KEYS`/`DEL` и вымываются по TTL `300s`.
3. **Защита от гонки Redis vs PG 19 (линеаризуемость):**
   - Даже если Redis ещё не получил пост-коммитный `HSET` (окно в несколько миллисекунд), в начале `Tx1` выполняется **`SELECT * FROM access.verify_epoch_fence_v1(account_id, company_id, actor_id, active_role_id, rev_epoch, policy_epoch, role_epoch, app_seat_epoch)`** (8 аргументов, `FOR SHARE` на строках эпох).
   - При любом расхождении: `Tx1` откатывается (`409 access.epoch_fence_stale`), `OperationPipeline` сбрасывает локальный кэш, перечитывает свежие эпохи из БД/Wire и выполняет ровно **один** повтор `Tx0 → Tx1` (в пределах `WireDeadlineBudget`, `S03`).
4. **Fail-Closed поведение соседних клеток (`files`, `messenger`, `feed`, `ai`) при Redis `NIL` / недоступности:**
   - Соседние клетки проверяют Ed25519-подпись `AuthzContextToken` из Redis.
   - При `NIL` или ошибке Redis соседняя клетка **никогда не деградирует в allow**: она выполняет подписанный Wire RPC `POST /internal/v1/crm/access/evaluate-batch` (заголовки `FlexCrm-*`, дедлайн caller `>= 201ms`, receiver `>= 151ms`). При отказе Wire → `503 access.authority_unavailable` (`fail-closed`, `S11`).

---

## 3. 4-контурный Field-Level Security (FLS): таблицы истинности и защита от утечек

Каждый дескриптор поля `FlsFieldDefinition` в `PermissionDescriptor` имеет один из 4 упорядоченных режимов (`FieldPolicyMode`):
- **`Hidden` (ранг `0`)** — поле не существует для актора (анти-оракул);
- **`Masked` (ранг `1`)** — возвращается необратимо замаскированное представление на сервере по `maskPattern` (напр. `ИНН: 77****9012`, `Телефон: +7 (***) ***-45-67`, `Паспорт: **** **5678`, `Маржа: ***`);
- **`ReadOnly` (ранг `2`)** — полное чтение, запрет записи;
- **`ReadWrite` (ранг `3`)** — чтение и запись.

Поля с флагом `isMandatorySystemVisible = true` (`id`, `entity_type`, `updated_at`, `version`) **не могут** быть переведены в `Hidden` или `Masked` (валидация при сохранении роли).

### 3.1. Контур 1 — Таблица истинности `FLS Read` (Проекция, JSONB, агрегаты и превью)

| Режим поля (`FieldPolicyMode`) | SQL `SELECT` (нативная колонка) | SQL `SELECT` (`SmartProcesses` JSONB) | Значение в JSON-ответе API / Wire | Агрегаты Канбана / Списка (`SUM`, `AVG`, `MIN`, `MAX`) | Карточка-превью (`EntitySummary` / `RedactedEntityBadge`) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **Исключена из `SELECT`** (не читается с диска) | Вырезается в SQL: `custom_fields - $hidden_keys::text[]` | **Ключ отсутствует** в объекте ответа (не `null`!) + поле попадает в `meta.redacted_fields` только для UI-формы (без значений) | **`null`** (SQL-агрегация по полю не выполняется) | Полностью отсутствует |
| **`Masked` (1)** | Читается в буфер `FieldPolicyEnforcer`, маскируется на сервере до сериализации | Читается и маскируется по `maskPattern` до сериализации | Строка по `maskPattern` (напр. `"+7 (***) ***-45-67"`), raw-значение **никогда** не покидает сервер | **`null`** (запрет `SUM/AVG/MIN/MAX` — иначе раскрытие числа!) | Маскированное значение (если поле входит в summary) |
| **`ReadOnly` (2)** | Обычный `SELECT` | Обычный `SELECT` | Полное значение (`editable: false` в UI-метаданных) | Разрешены по видимым по RLS строкам | Полное значение |
| **`ReadWrite` (3)** | Обычный `SELECT` | Обычный `SELECT` | Полное значение (`editable: true`) | Разрешены по видимым по RLS строкам | Полное значение |

### 3.2. Контур 2 — Таблица истинности `FLS Write` (Создание, обновление, стадийные гейты и массовые операции)

| Режим поля (`FieldPolicyMode`) | `CREATE` (поле передано в payload) | `CREATE` (поле не передано, есть `default`) | `PATCH` (поле передано, даже с тем же значением!) | Переход стадии, где поле `required_on_stage = true` и сейчас `NULL` | Массовый импорт / Bulk Update |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **`403` `access.fls_field_write_denied`** *(в MCP/External API — анти-оракул `403` без раскрытия текущего значения)* | Допускается серверный `default` (если не нарушает NOT NULL) | **`403` `access.fls_field_write_denied`** *(отказ до сравнения со старым значением — исключает оракул равенства!)* | **`422` `access.restricted_required_field`** *(с кодом поля-блокера без его значения; требуется эскалация/переход другим сотрудником)* | Строка/батч отклоняется целиком с `403` до открытия `Tx1` |
| **`Masked` (1)** | **`403` `access.fls_field_write_denied`** | Допускается серверный `default` | **`403` `access.fls_field_write_denied`** *(попытка прислать замаскированную строку `***` также отклоняется, клиент обязан исключать `Masked`/`ReadOnly` поля из `PATCH`)* | **`422` `access.restricted_required_field`** | Отклоняется с `403` |
| **`ReadOnly` (2)** | **`403` `access.fls_field_write_denied`** | Допускается серверный `default` | **`403` `access.fls_field_write_denied`** | **`422` `access.restricted_required_field`** | Отклоняется с `403` |
| **`ReadWrite` (3)** | Разрешено (с валидацией типов и JSON Schema) | Разрешено | Разрешено | Требует заполнения пользователем (`422 validation.required_on_stage`, если пусто) | Разрешено |

> **Защита от оракула при `PATCH`:** `FieldPolicyEnforcer::assertWritableOrFail()` исполняется в `Tx0` **до** чтения записи из БД. Нельзя проверять «если присланное значение равно текущему — пропустить», иначе злоумышленник сможет подбирать скрытую маржу или ИНН перебором значений в `PATCH`!

### 3.3. Контур 3 — Таблица истинности `FLS Query Anti-Oracle` (Фильтры, сортировки, группировки, SavedViews, FTS)

| Режим поля (`FieldPolicyMode`) | `WHERE` / `filter` (`=`, `>`, `<`, `BETWEEN`, `LIKE`, `IN`, `IS NULL`) | `ORDER BY` / `sort` | `GROUP BY` / `HAVING` / агрегаты `SUM/AVG/COUNT(col)` | Чужой расшаренный `SavedView` (колонка / сортировка / фильтр) | Полнотекстовый поиск (`FTS` / `GlobalSearch`) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **`403` `access.fls_oracle_blocked`** | **`403` `access.fls_oracle_blocked`** | **`403` `access.fls_oracle_blocked`** | Колонка и `sort` **молча удаляются** (в ответ добавляется `droppedRestrictedViewColumns: count`); **наличие поля в `filter` → `403` `access.saved_view_filter_restricted`** | Поле **исключено** из `field_key = ANY($unmaskedReadableFields)` — 0 совпадений (запись не находится по скрытому полю) |
| **`Masked` (1)** | **`403` `access.fls_oracle_blocked`** *(иначе бинарным поиском `>`/`LIKE` восстанавливается исходное значение!)* | **`403` `access.fls_oracle_blocked`** *(иначе порядок строк раскрывает значение между известными соседями!)* | **`403` `access.fls_oracle_blocked`** | Колонка остаётся в таблице в замаскированном виде; `sort` молча удаляется; **наличие в `filter` → `403` `access.saved_view_filter_restricted`** | Поле **исключено** из `field_key = ANY($unmaskedReadableFields)` (поиск по raw-значению маскированного поля запрещён) |
| **`ReadOnly` (2)** | Разрешено (по нативной колонке или leakproof-слоту `sp_items`) | Разрешено | Разрешено | Полностью разрешено | Включено в `$unmaskedReadableFields` |
| **`ReadWrite` (3)** | Разрешено | Разрешено | Разрешено | Полностью разрешено | Включено в `$unmaskedReadableFields` |

### 3.4. Контур 4 — Таблица истинности `FLS Export / Print / MCP / RAG`

| Режим поля (`FieldPolicyMode`) | Экспорт CSV / XLSX (курсорный) | Печать PDF / DOCX (`DocumentTemplates` / Typst) | MCP Tool Output (`McpHub` / `structuredContent` / `TextContent`) | `KnowKit` RAG (индексация и выдачи чанков) | Webhooks / Outbox / SDUI (`iFina` / партнёры) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **Столбец исключён** полностью (нет даже в заголовке CSV/XLSX); перепроверка эпох перед каждой страницей | Переменная удалена из контекста рендера (Typst получает `none`, рендер не падает, данные не утекают) | **Ключ вырезан** `FieldPolicyEnforcer` до отправки модели и до `PII`-шлюза (LLM никогда не видит скрытое поле) | **Никогда не попадает** в индексируемый чанк для ролей с `Hidden` (сегрегация чанков по FLS-тегу поля + Zero-Lag Batch Wire ACL) | Поле не включается в payload для субъектов/приложений без права чтения |
| **`Masked` (1)** | Экспортируется **строго замаскированная** строка (`maskPattern`) | Рендерится **строго замаскированная** строка | Передаётся замаскированная строка (дополнительно проходит через 152-ФЗ `PII` токенизацию при внешнем LLM) | **Исключено из RAG-выдачи** (в RAG допускаются только поля с режимом `>= ReadOnly`) | Передаётся замаскированным (если `pii_policy = mask_strict_152fz` или нет `certified_ru_processor_dpa`) |
| **`ReadOnly` (2)** | Полное значение | Полное значение | Полное значение (+ 152-ФЗ PII-токенизация для внешнего LLM) | Индексируется и возвращается при прохождении Batch Wire ACL | Полное значение |
| **`ReadWrite` (3)** | Полное значение | Полное значение | Полное значение (+ 152-ФЗ PII-токенизация для внешнего LLM) | Индексируется и возвращается при прохождении Batch Wire ACL | Полное значение |

### 3.5. Правила PG 19 защиты от утечек через фильтры, сортировки, SavedViews, FTS и экспорт

1. **Запрет не-`LEAKPROOF` операторов JSONB над RLS (`SmartProcesses`):**
   - В PostgreSQL 19 операторы `jsonb ->` и `->>` имеют `proleakproof = false`, поэтому планировщик либо блокирует их выталкивание в индексный скан поверх `FORCE RLS` (вызывая `Seq Scan`), либо при небезопасных пользовательских функциях создаёт side-channel через ошибки преобразования типов (`division by zero`, `invalid input syntax`).
   - В таблице `smart_process.sp_items` выделены 40 нативных типизированных leakproof-колонок (`slot_num_1..10 numeric(18,4)`, `slot_str_1..10 text`, `slot_ts_1..10 timestamptz`, `slot_uuid_1..10 uuid`), поддерживаемых `BEFORE INSERT OR UPDATE` триггером (сверх 10 полей типа — таблица `smart_process.sp_field_eav_index`). `LeakproofQueryCompiler` компилирует фильтры и сортировки строго по этим нативным колонкам (0 runtime DDL).
2. **Анти-оракульный FTS (`access.entity_field_search_index`):**
   - Таблица `(account_id, company_id, entity_type, entity_id, field_key, search_tsv)` с составным `USING gin (company_id, entity_type, field_key, search_tsv)` (`btree_gin`).
   - Любой запрос глобального поиска обязан включать предикат `AND field_key = ANY($unmaskedReadableFields::text[])`, где `$unmaskedReadableFields` — строго множество полей актора с режимом `ReadOnly` или `ReadWrite` для каждого запрашиваемого `entity_type`.
3. **Адаптивная компиляция `DepartmentTree`:**
   - При `count($visibleDeptIds) <= 128`: `department_id = ANY($visible_dept_ids::uuid[])` (B-tree Bitmap Index Scan).
   - При `count($visibleDeptIds) > 128`: `dept_path <@ $actor_ltree` по индексу `USING gist (company_id, dept_path gist_ltree_ops(siglen=128))`.
4. **Постраничный забор эпох в длинных экспортах (Контур 4):**
   - Экспорт CSV/XLSX/PDF читает данные курсорными страницами по `500` строк.
   - В начале **каждой** страницы открывается короткая read-only `Tx1` и вызывается `access.verify_epoch_fence_v1(...)`. Если во время выгрузки у сотрудника отозвали роль, `AppSeat` или сузили FLS — текущая страница немедленно прерывается (`409 access.epoch_fence_stale`), временный файл экспорта удаляется, в `Audit` пишется `export.aborted_by_epoch_change`.
5. **Защита `SavedViews` от утечки через метаданные и число строк:**
   - При открытии чужого расшаренного `SavedView`: если в нём есть `filter` по `Hidden` или `Masked` полю, возвращается `403 access.saved_view_filter_restricted` без исполнения `COUNT(*)` (иначе число отфильтрованных строк раскрыло бы значение скрытого поля).
   - `ORDER BY` по `Hidden`/`Masked` полю молча заменяется на стабильный `ORDER BY id DESC`; колонка с `Hidden` удаляется из `SELECT` и списка колонок.

---
