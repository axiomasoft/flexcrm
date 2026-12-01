# Кластер 03 — Универсальный Реестр Сущностей, Доски, Проекты, Настройки и Календарь (`decisions/03-entity-registry-settings-and-platform.md`)

> **Статус:** **ЗАМОРОЖЕНО КОНСИЛИУМОМ** (`plan-new/DECISIONS.md`)  
> **Базовая линия:** `HEAD = 47ff495`  
> **Источники канона:** [`plan-new/DECISIONS.md`](../DECISIONS.md) (верховная конституция) и дистиллят [`plan-new/artifacts/05-synthesis-entity-messenger-access-settings.md`](../artifacts/05-synthesis-entity-messenger-access-settings.md) (отчёты `#5`–`#8`, приведённые к нормам Конституции).  
> **Охват:** `ADR-N11` .. `ADR-N15`.

---

## 0. Контекст `HEAD = 47ff495` и сводка закрытых противоречий

На базовом коммите `HEAD = 47ff495` и в первичных отчётах `#5`–`#8` присутствовал ряд архитектурных разрывов и прямых конфликтов, мешающих построению чистой мультиклеточной платформы:

1. **Конфликт пакетов и нейминга SDK (`CF-01`, `CF-04`):** отчёт `#5` размещал контракты сущностей в `packages/core-sdk/src/Entity/` (`FlexCrm\CoreSdk\Entity`), отчёт `#6` — в `FlexCrm\Core\EntityRegistry\Contracts`, отчёт `#8` — в `packages/core-settings-sdk` (`FlexCrm\Core\Settings`), а на `HEAD` использовались суффиксы `*Port` и `*Interface` вперемешку. Конституция замораживает **единый без-I/O `packages/sdk`** (`axiomasoft/flex-sdk`, PSR-4 `FlexCrm\Sdk\`) с чистыми ролевыми именами интерфейсов и нейтральным шасси `packages/{kernel,wire,outbox,runtime,testing}` (`S17`).
2. **Конфликт схем PG 19, GUC и RLS (`CF-06`, `CF-07`, `CF-08`):** отчёты `#5` и `#8` использовали общую схему `core.*` (причём `#5` открывал политики `TO PUBLIC`, а `#8` закрывал всю схему `core` за `crm_core_runtime`), отчёт `#6` допускал `current_setting(...)` без `(SELECT ...)` и смешивал имена GUC (`app.company_id`, `app.current_company_id`, `app.account_id`, `app.actor_id`). Конституция запрещает `core.*` и `app.*`, закрепляя принцип **«1 схема = 1 владелец»** (`entities`, `settings`, `views`, `projects`, `boards`, `smart_process`, `calendar`), префикс GUC **`flexcrm.*`** и 4 покоммандовые RLS-политики через `RlsPolicyBuilder` с `(SELECT current_setting(...))` (`InitPlan`).
3. **Конфликт Wire-транспорта и бюджетов (`CF-10`, `CF-14`):** отчёт `#5` использовал заголовки `X-Flex-*` и жёсткий `clamp(30ms, 150ms)`, отчёт `#6` — `clamp(50ms, 500ms)` и плоский payload без `user_app_seats`/`min_acl_version`, тогда как на `HEAD` заложен резерв `WireDeadlineBudget` `150ms`. Канон требует `FlexCrm-*` без `X-`, пооперационных URL `POST /internal/v1/<domain>/<resource>/<kebab-action>`, обязательной HMAC-подписи 4xx/5xx и штатного убывающего бюджета (`>= 201ms` caller / `>= 151ms` receiver).
4. **Конфликт семантики `core.entity.merged.v1` и MCP-имен (`CF-09`, `CF-15`):** вместо слияния истории сообщений (`#6`) побеждает режим `read_only_merged` (`#5`); имена MCP приводятся к `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (0 точек).
5. **Дубли и расщепление настроек (`HEAD = 47ff495`, `#6` vs `#8`):** на `HEAD` сосуществуют `org.org_settings`, `OrgSettingsCascadeService`, два дубля `PgOrgSettingsRepository`, `resolveLocale()`, `crm_settings` и монолитная `ntf_preferences`, а `#6` добавлял обходной MCP-тул `notifications.preferences.update_quiet_hours` без каскада и HITL. Всё консолидируется в `CoreSettings` (`settings.*`).
6. **Владение платформенными проекциями (`CF-16`, `CF-17`, `CF-18`, `ADR-N08`):** `DynamicProcesses` переименовывается в `SmartProcesses + Workflows`; `kanban_rank` выносится из таблиц сущностей в `boards.board_card_positions`; производственный календарь РФ передаётся в `Calendar` (`calendar.work_calendars`).

---

## `ADR-N11`: Двухуровневый `EntityTypeRegistry` и Zero-DDL модель `sp.<slug>`

### 1. Контекст и проблема
Кросс-режущие подсистемы (`SavedViews`, `Projects`, `Boards`, `files`, `messenger`, `feed`, `ai`) должны работать с любыми доменными объектами CRM, вертикалей (`vert_<slug>`) и пользовательских смарт-процессов (`sp.<slug>`) единообразно, без захардкоженных `switch/match` по типам сущностей и без runtime DDL (`CREATE TABLE` / `ALTER TABLE`) при создании пользовательских смарт-процессов. При этом на `HEAD` и в отчётах `#5`/`#6` контракты `EntityTypeDescriptor` и `EntityRef` расходились по namespace, полям и правилам валидации.

### 2. Принятое решение
Утверждается единый двухуровневый **`EntityTypeRegistry`** (реализация `CompositeEntityTypeRegistry` в рантайме, интерфейс `FlexCrm\Sdk\Entity\EntityTypeRegistry` без суффиксов):

- **Tier 1 (Core & Verticals — Static AOT, 0 I/O):** на этапе сборки CLI-команда `flexcrm:entity-registry:compile` (в составе `ManifestCompiler`, `ADR-N02`) собирает все `EntityTypeContributor`, **запрещает** пространство имён `sp.*` в статических вкладах, каноникализирует реестр по RFC 8785 JCS в `contracts/_shared/entity-registry.json` (+ SHA-256) и компилирует в `bootstrap/cache/entity_registry_static.php` (разделяемая память OPcache во всех 6 клетках). Активность типа вертикали проверяется по полю `tariffSlot` в `Tariffler` / `EntitlementSnapshot v2`.
- **Tier 2 (SmartProcesses `sp.<slug>` — Runtime Tenant Catalog, 0 DDL):** пользовательские смарт-процессы регистрируются в таблице **`entities.entity_type_catalog`** без создания физических таблиц БД, распространяются через Outbox-событие `core.entity_type.registered.v1` и кешируются в Redis (`tenant:{acc_id}:sp_registry:v{epoch}`). Удаление типа переводит запись в `lifecycle_status = 'retired'` (прямой `DELETE` запрещён; окончательная очистка в `'purged'` спустя 30 дней отклоняется с `409 Conflict`, если `entities.exists_batch` в `apps/files` подтверждает активный `LegalHold` по 402-ФЗ).

### 3. Точные PHP 8.6 контракты (`packages/sdk/src/Entity/`)
Пакет **`axiomasoft/flex-sdk`**, namespace **`FlexCrm\Sdk\Entity`**, **строго 0 I/O** (`CF-01`, `CF-04`):

- **Enums:**
  - `CellId: string` = `'central' | 'crm' | 'files' | 'messenger' | 'feed' | 'ai'`
  - `EntityOriginKind: string` = `'core' | 'vertical' | 'smart_process'`
  - `EntityLifecycleState: string` = `'active' | 'archived' | 'deleted' | 'erased'`
  - `ExternalGuestPolicy: string` = `'forbidden' | 'explicit_invite_only' | 'subcontractor_portal'`
  - `ProvisioningMode: string` = `'lazy_on_first_activity' | 'eager_on_create'` (интегрировано из `#6`)
  - `HistoryVisibilityMode: string` = `'shared' | 'joined'` (интегрировано из `#6`)
- **`final readonly class EntityTypeKey implements JsonSerializable, Stringable`:**
  - `public const string PATTERN = '/^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$/';` (строго 2 сегмента `<domain>.<entity>`, 5..65 байт ASCII)
  - `public const string SMART_PROCESS_NAMESPACE = 'sp';`
  - Свойства: `public string $value`, `public string $namespacePart`, `public string $entityPart`
  - Методы: `fromString(string $raw): self`, `smartProcess(string $customSlug): self`, `isSmartProcess(): bool`, `toMcpSafeSlug(): string` (`str_replace('.', '_', $this->value)` — согласовано с правилом MCP без точек `CF-09`), `equals(self $other): bool`, `__toString(): string`, `jsonSerialize(): string`
- **`final readonly class EntityRef implements JsonSerializable, Stringable`:**
  - `public const string UUID_V7_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';`
  - Свойства: `public EntityTypeKey $type`, `public string $id`
  - Методы: `fromPrimitives(string $type, string $id): self`, `fromCanonicalUri(string $uri): self` (`entity://<type>/<id>`), `toCanonicalUri(): string`, `equals(self $other): bool`, `jsonSerialize(): array{type: string, id: string}`
- **Профили расширений (унификация `#5` + `#6`):**
  - `final readonly class DiscussionProfile implements JsonSerializable`:
    `bool $enabled = true`, `ProvisioningMode $provisioningMode = ProvisioningMode::LAZY_ON_FIRST_ACTIVITY`, `HistoryVisibilityMode $historyVisibilityMode = HistoryVisibilityMode::SHARED`, `bool $autoCreateOnEntityCreate = false`, `array $defaultParticipantRoles = ['responsible', 'observers']`, `ExternalGuestPolicy $externalGuestPolicy = ExternalGuestPolicy::Forbidden`, `bool $archiveOnEntityClose = true`, `bool $supportsExternalOmnichannel = false`, `bool $supportsThreads = true`, `bool $supportsVoiceAndPolls = true`
  - `final readonly class DriveProfile implements JsonSerializable`:
    `string $rootFolderNameTemplate = '{entity_code} — {title}'`, `array $defaultSubfolders = []`, `bool $inheritEntityAcl = true`, `bool $legalHoldCapable = false`, `int $statutoryRetentionYears = 0` (инвариант `0..75`), `bool $eagerProvisionOnCreate = false`
- **`final readonly class EntityTypeDescriptor implements JsonSerializable`:**
  - Свойства: `EntityTypeKey $key`, `CellId $ownerCell`, `string $ownerModule`, `EntityOriginKind $originKind`, `string $titleSingular`, `string $titlePlural`, `?string $tariffSlot = null`, `bool $requiresAppSeat = false`, `bool $supportsDiscussions = false`, `?DiscussionProfile $discussionProfile = null`, `bool $supportsFilesDrive = false`, `?DriveProfile $driveProfile = null`, `bool $supportsFeedActivity = false`, `bool $supportsTimeline = false`, `bool $supportsRelations = true`, `bool $supportsSharing = false`, `bool $supportsTasksLink = true`, `bool $supportsSavedViews = true`, `bool $supportsGlobalSearch = true`, `bool $supportsErasure152Fz = true`, `array $legacyAliases = []`
  - Канонические Wire-маршруты авторитета: `/internal/v1/{$ownerCell->value}/entities/{resolve-access-batch|exists-batch|get-summary-batch}` (устраняет конфликт отсутствия `<cell>` в `#6`).
  - Инварианты конструктора:
    - `$requiresAppSeat === true` $\implies$ непустой `$tariffSlot` формата `(plan|app|addon|pack):<slug>` (`CF-12`);
    - `$supportsDiscussions === true` $\implies$ `$discussionProfile !== null`;
    - `$supportsFilesDrive === true` $\implies$ `$driveProfile !== null`;
    - `$originKind === EntityOriginKind::SmartProcess` $\iff$ `$key->isSmartProcess()`.
- **Интерфейсы (`packages/sdk/src/Entity/`, без суффиксов):**
  - `EntityTypeContributor`: `public function contributeEntityTypes(): iterable;` (`iterable<EntityTypeDescriptor>`)
  - `EntityTypeRegistry`: `resolve(string $typeOrAlias): EntityTypeDescriptor`, `has(string $typeOrAlias): bool`, `listForAccount(string $accountId, string $companyId): array`

### 4. PG 19 DDL и RLS-правила (схема `entities`)
Вместо запрещённой схемы `core.*` (`CF-06`) и политик `TO PUBLIC` владельцем таблиц реестра и связей выступает модуль `Entities` клетки `apps/crm` в схеме **`entities`** (роль `crm_core_runtime`):

- **Хелпер InitPlan (строго на `flexcrm.*` GUC, `CF-07`):**
  ```sql
  CREATE SCHEMA IF NOT EXISTS entities;
  CREATE OR REPLACE FUNCTION entities.current_company_id()
  RETURNS uuid LANGUAGE sql STABLE PARALLEL SAFE AS $$
    SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid;
  $$;
  ```
- **`entities.entity_type_catalog`:**
  - Колонки: `catalog_id uuid PRIMARY KEY DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type text COLLATE "C" NOT NULL`, `owner_cell text COLLATE "C" NOT NULL DEFAULT 'crm'`, `owner_module text COLLATE "C" NOT NULL DEFAULT 'smart_processes'` (вместо `dynamic_processes`, `ADR-N08`), `title_singular text NOT NULL`, `title_plural text NOT NULL`, `tariff_slot text COLLATE "C" NULL`, `requires_app_seat boolean NOT NULL DEFAULT false`, `capabilities_json jsonb NOT NULL`, `lifecycle_status text COLLATE "C" NOT NULL DEFAULT 'active'`, `schema_version bigint NOT NULL DEFAULT 1`, `created_by_actor_id uuid NOT NULL`, `created_at timestamptz NOT NULL DEFAULT now()`, `updated_at timestamptz NOT NULL DEFAULT now()`, `retired_at timestamptz NULL`.
  - Ограничения:
    - `chk_sp_entity_type_format CHECK (entity_type ~ '^sp\.[a-z][a-z0-9_]{1,39}$')`
    - `chk_catalog_owner_cell CHECK (owner_cell IN ('central','crm','files','messenger','feed','ai'))`
    - `chk_catalog_lifecycle_status CHECK (lifecycle_status IN ('active','retired','purged'))`
    - `chk_catalog_seat_requires_slot CHECK (NOT requires_app_seat OR (tariff_slot IS NOT NULL AND tariff_slot <> ''))`
    - `chk_catalog_capabilities_object CHECK (capabilities_json IS JSON OBJECT)`
    - `uq_company_entity_type UNIQUE (company_id, entity_type)`
  - Индекс: `idx_entity_type_catalog_lookup (company_id, lifecycle_status, entity_type)`
- **`entities.entity_relations`:**
  - Колонки: `relation_id uuid PRIMARY KEY DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `from_entity_type text COLLATE "C" NOT NULL`, `from_entity_id uuid NOT NULL`, `to_entity_type text COLLATE "C" NOT NULL`, `to_entity_id uuid NOT NULL`, `relation_type_key text COLLATE "C" NOT NULL DEFAULT 'related'`, `forward_label text NULL`, `reverse_label text NULL`, `relation_state text COLLATE "C" NOT NULL DEFAULT 'active'`, `created_by_actor_id uuid NOT NULL`, `created_at timestamptz NOT NULL DEFAULT now()`.
  - Ограничения: `CHECK` формата `^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$` на `from_entity_type` и `to_entity_type`, `chk_rel_no_self_loop`, `chk_rel_state IN ('active','archived')`, `uq_entity_relation_edge UNIQUE (company_id, from_entity_type, from_entity_id, to_entity_type, to_entity_id, relation_type_key)`.
  - Индексы: `idx_entity_relations_from (company_id, relation_state, from_entity_type, from_entity_id)`, `idx_entity_relations_to (company_id, relation_state, to_entity_type, to_entity_id)`.
- **Обязательный RLS-шаблон (`CF-08`):** на обе таблицы применяется `ENABLE` + `FORCE ROW LEVEL SECURITY` и **4 раздельные политики** через `RlsPolicyBuilder` (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`) с некоррелированным `(SELECT entities.current_company_id())` для `crm_core_runtime` (`REVOKE ALL ... FROM PUBLIC`).

### 5. Отвергнутые альтернативы
1. **Runtime DDL (`CREATE TABLE sp_<slug>`) под каждый смарт-процесс:** создаёт блокировки метаданных PG, дрейф между тенантами, конфликт с Golden Template и миграционным DAG `tenant-migrations.json`.
2. **Размещение SDK в `packages/core-sdk` или `FlexCrm\Core\EntityRegistry\Contracts`:** нарушает двухкольцевую архитектуру и единый без-I/O `packages/sdk` (`CF-01`).
3. **Размещение таблиц в `core.*` с `TO PUBLIC` или мягким 3+-сегментным regex (`#6`):** нарушает изоляцию владения схемами (`CF-06`) и открывает прямой доступ другим клеткам в обход `EntityAuthority`.

### 6. Тесты и статическая верификация
- **PHPStan 2.0 Rule (`ForbidHardcodedEntityTypeListsRule`, `->nonIgnorable()`):** блокирует `entity_type IN (...)`, массивы из `>= 3` типов вне `EntityTypeContributor` и `match()` с `>= 2` строковыми литералами типов.
- **Unit-тесты (`packages/sdk`):** инварианты `EntityTypeKey` (строго 2 сегмента, `sp.*` запрет в Tier 1 AOT-компиляторе), `EntityRef` (строго UUIDv7), инварианты `EntityTypeDescriptor` (`requiresAppSeat => tariffSlot`, `DriveProfile` `0..75` лет).
- **Интеграционные тесты (PG 19):** проверка `EXPLAIN` на `InitPlan` для 4 раздельных RLS-политик `entities.*`, изоляция между компаниями, запрет прямого `DELETE` каталога и отказ `409 Conflict` при попытке `purged` с активным `LegalHold` по 402-ФЗ; 4-фазная Expand-Contract миграция (`NOT VALID` -> батчи по 5000 + `REPACK (CONCURRENTLY)` -> `VALIDATE CONSTRAINT`).

---

## `ADR-N12`: Межклеточный контракт `EntityAuthority`, бюджет `WireDeadlineBudget` и 7 событий `core.entity.*.v1`

### 1. Контекст и проблема
Межклеточные потребители (`apps/messenger`, `apps/files`, `apps/feed`, `apps/ai`) не имеют прямого доступа к таблицам других клеток и должны проверять существование, права доступа, `AppSeat` и получать сводки карточек через единый подписанный Wire RPC. На `HEAD` и в отчётах `#5`/`#6` возникли расхождения в заголовках (`X-Flex-*` vs `FlexCrm-*`), схеме запроса `resolve_access_batch`, таймаутах (`clamp(30,150)` vs `clamp(50,500)` vs резерв `WireDeadlineBudget = 150ms`), семантике слияния (`entity.merged`) и наборе outbox-событий.

### 2. Принятое решение
Утверждается единый контракт **`FlexCrm\Sdk\Entity\EntityAuthority`** (без суффиксов `*Port`/`*Interface`) и 7 канонических Outbox-событий `core.entity.*.v1`.

### 3. Точные Wire HTTP RPC контракты и `WireDeadlineBudget`
- **Транспорт и подпись (`CF-10`):**
  - URL: `POST /internal/v1/<cell>/entities/<kebab-action>` (`resolve-access-batch`, `exists-batch`, `get-summary-batch`).
  - Заголовки строго **`FlexCrm-*` без `X-`**: `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash` + W3C `traceparent`.
  - **Обязательная HMAC-подпись всех 4xx/5xx ответов** (неподписанный `badRequest()` запрещён).
  - Nonblocking replay-fence (`S01`): на стороне приёмника транзакционный fence `comms.wire_inbox_fences` / `wire_inbox_fences` с `PRIMARY KEY (caller_cell, request_nonce)`.
- **Бюджет времени (`CF-14`):**
  - **Запрещено** искусственно зажимать таймаут вызова в `clamp(30ms, 150ms)` (`#5`) или `clamp(50ms, 500ms)` (`#6`).
  - `EntityAuthority` использует штатный убывающий бюджет родителя (`WireDeadlineBudget`): **caller `>= 201ms` / receiver `>= 151ms`** (с резервом `150ms` на накладные расходы/подпись/дозапись транзакции). Целевой SLO `<= 150ms` p99 контролируется метриками и оптимизацией (in-memory предфильтрация `requiresAppSeat && !in_array($tariffSlot, $actor->userAppSeats)` за `0 ms`), при исчерпании бюджета — fail-closed `503`.
- **Три канонических RPC (батч `1..100` элементов `EntityRef`):**
  1. **`entities.resolve_access_batch`** (`POST /internal/v1/<cell>/entities/resolve-access-batch`):
     - Запрос: `{actor: {actor_id, active_role_id, company_id, user_app_seats[], is_external_guest?}, purpose: "read_check"|"discussion_provision"|"drive_provision"|"relation_link"|"mcp_call", items[1..100]: [{type, id, min_acl_version?}]}`
     - Ответ: `{evaluated_at, results[1..100]: [{type, id, exists, entity_company_id?, allowed_actions: ["view"|"comment"|"edit"|"delete"|"share"|"manage_files"|"link_relation"], acl_version, lifecycle_state: "active"|"archived"|"deleted"|"erased"|"not_found_or_denied", merged_into_id?, title_redacted?, default_participant_actor_ids?, legal_hold_active?}]}`
     - **Анти-оракул:** отсутствие сущности, запрет по ACL, несовпадение активной роли и отсутствие `AppSeat` **неразличимы** — возвращается `exists: false` и `lifecycle_state: "not_found_or_denied"`.
     - **Согласованность (Zanzibar Zookie):** при переданном `min_acl_version` читающая реплика PG 19 ожидает достижения соответствующего LSN (`WAIT`), исключая чтение устаревшего ACL.
  2. **`entities.exists_batch`** (`POST /internal/v1/<cell>/entities/exists-batch`):
     - Системный запрос без субъекта (для проверки удержаний 402-ФЗ, орфанов и связей): `{company_id, items[1..100]: [{type, id}]}` $\rightarrow$ `{results: [{type, id, exists, lifecycle_state, entity_company_id, merged_into_id, legal_hold_active}]}`.
  3. **`entities.get_summary_batch`** (`POST /internal/v1/<cell>/entities/get-summary-batch`):
     - Запрос: `{actor, refs[1..100]: [{type, id}]}`
     - Ответ: `{summaries: [{type, id, visible, acl_version?, lifecycle_state?: "active"|"archived"|"deleted"|"erased"|"hidden", card?: {entity_code?, title, subtitle?, status_label?, status_tone?, responsible_actor_id?, amount_formatted?, updated_at, url_path, fls_redacted_fields[]}}]}`
     - Применяет 4-контурный FLS (`FieldPolicyEnforcer`): `Hidden`-поля вырезаются и перечисляются только допустимым мета-маркером, `Masked`-поля маскируются на сервере; при отсутствии доступа — `visible: false, lifecycle_state: "hidden"`.

### 4. Семь канонических Outbox-событий (`core.entity.*.v1`)
Единый заголовок конверта: `event_id (UUIDv7)`, `occurred_at`, `account_id`, `company_id`, `actor_id`, `entity_ref: {type, id}`, `tariff_slot`, `acl_version`, `capabilities_flags`:

| # | Каноническое имя события | Payload и межклеточная семантика |
|---|---|---|
| 1 | `core.entity.created.v1` | `{title_redacted, responsible_actor_id, participant_actor_ids[], drive_template_vars}` — инициирует eager-провзион папок (`DriveProfile`) и чатов (`DiscussionProfile` при `eager_on_create`). |
| 2 | `core.entity.updated.v1` | `{changed_field_keys[], status_from, status_to, is_closed: bool, summary_patch}` — обновление проекций ленты/поиска и автоархивация чата при `archiveOnEntityClose`. |
| 3 | `core.entity.acl_changed.v1` | `{previous_acl_version, new_acl_version, added_actor_ids[], revoked_actor_ids[], share_rules_changed: bool}` — сдвиг `e_ep` / `pv`, синхронизация `files.entity_acl_mirrors` и `messenger.entity_subscriptions` (CAS по `acl_version`). |
| 4 | `core.entity.transferred_company.v1` | `{from_company_id, to_company_id, transfer_operation_id, new_acl_version}` — **обязательная pre-flight проверка** `checkTransferEligibility` в `apps/files` на неотчуждаемый `LegalHold` 402-ФЗ (при наличии удержания перенос блокируется с `409 Conflict`). |
| 5 | `core.entity.merged.v1` | `{source_ref, target_ref, merge_operation_id, surviving_acl_version}` — **в Мессенджере (`CF-15`):** канал `source` переходит в `channel_state = 'read_only_merged'` с перекрёстной ссылкой, **без** слияния/переноса истории сообщений и без обхода ACL цели; **в Vaulter (`apps/files`):** папка `source` переносится в `target/Merged_<short_id>_<date>/` с сохранением `LegalHold`. |
| 6 | `core.entity.archived.v1` / `core.entity.deleted.v1` | `{deletion_mode: "archived" \| "soft_deleted" \| "hard_deleted", retention_until}` — перевод подчинённых проекций и каналов в `archived`. |
| 7 | `core.entity.erasure_requested.v1` | `{erasure_request_id, subject_dek_id, legal_basis, deadline_at}` (`<= 30 дней` по 152-ФЗ) — **коллизия 152-ФЗ vs 402-ФЗ/125-ФЗ:** первичные документы под `LegalHold` удерживаются (>= 5 лет) через `RetentionExemption` (`blocked_by_legal_hold`); для `Audit` Merkle — Crypto-Shredding (уничтожение DEK + запись листа `ERASURE` без перезаписи истории Merkle) + формирование Акта об уничтожении ПДн (10 реквизитов) и Выгрузки из журнала (5 реквизитов) по Приказу РКН № 179 (хранение 3 года). |

### 5. Универсальные MCP-инструменты (`#[ExposeMcp]`, `CF-09`)
Все 6 инструментов публикуются с подчёркиваниями (без точек, `<= 64` симв.) через `OperationPipeline`:
1. `entities_list_types` (`RO: true, Destr: false, Idemp: true, OpenW: false`)
2. `entities_get_summary` (`RO: true, Destr: false, Idemp: true, OpenW: false`, 1..50 `EntityRef`)
3. `entities_link_related` (`RO: false, Destr: false, Idemp: true, OpenW: false`)
4. `entities_list_related` (`RO: true, Destr: false, Idemp: true, OpenW: false`, max 50; dual-end `get_summary_batch` скрывает рёбра к недоступным/неоплаченным объектам)
5. `entities_get_discussion` (`RO: true, Destr: false, Idemp: true, OpenW: false`)
6. `entities_list_files` (`RO: true, Destr: false, Idemp: true, OpenW: false`)

### 6. Отвергнутые альтернативы
1. **Локальный `clamp(30ms, 150ms)` или `clamp(50ms, 500ms)`:** обрезает либо нарушает штатный сквозной `WireDeadlineBudget` (`>= 201ms` / `>= 151ms`, `CF-14`).
2. **Слияние истории чатов при `core.entity.merged.v1` (`#6`):** создаёт риск утечки прошлых закрытых сообщений участникам второй сущности (`CF-15`).
3. **Разные имена событий (`company_transferred`, `crm.deal.acl_changed`) и плоские RPC-схемы `#6`:** разрушают универсальный конвейер обработки событий в `messenger`, `files` и `feed`.

### 7. Тесты
- **Wire Contract Tests:** проверка заголовков `FlexCrm-*`, отказ при отсутствии подписи даже на `400`/`403`/`503`, проверка `WireDeadlineBudget` (`caller >= 201ms`, `receiver >= 151ms`, отказ при просроченном бюджете).
- **Anti-Oracle & Zookie Tests:** бинарная эквивалентность ответа `exists=false, lifecycle_state="not_found_or_denied"` для случаев «не существует», «нет прав ACL», «нет `AppSeat`» и «другая компания»; тест ожидания `min_acl_version`.
- **Dual-End Relations & Merge Tests:** скрытие рёбер в `entities_list_related`, если скрыт хотя бы один конец; переход канала источника в `read_only_merged` при `core.entity.merged.v1` с сохранением прежней видимости сообщений; отказ `409 Conflict` на `transferred_company` при `LegalHold`; крипто-шреддинг и генерация Акта по РКН № 179 на `erasure_requested`.

---

## `ADR-N13`: Кросс-клеточный `CoreSettings` SDK, 7-уровневый каскад, PAE-секреты и кэш `{cfg:<accountId>}`

### 1. Контекст и проблема
На `HEAD = 47ff495` настройки размазаны по легаси-сущностям `org.org_settings`, `OrgSettingsCascadeService`, двум дублирующимся `PgOrgSettingsRepository`, `resolveLocale()`, `crm_settings` и `ntf_preferences`. Одновременно отчёт `#6` вводил отдельный MCP-тул `notifications.preferences.update_quiet_hours` в обход каскада, блокировок `locked_by_parent` и 2-фазного HITL, а отчёт `#8` привязывал таблицы к схеме `core.*`, конфликтовал по именам `tariffSlot` и стандартам Azguard/MCP.

### 2. Принятое решение
Вся конфигурация всех модулей и клеток консолидируется поверх декларативного **`CoreSettings` SDK** в `packages/sdk/src/Settings/` (`FlexCrm\Sdk\Settings\`, **0 I/O**), с единым хранилищем в схеме **`settings`** (`apps/crm`, `crm_core_runtime`), кластерным Redis-кешем `{cfg:<accountId>}` (`< 1 мс`) и конвертным шифрованием `XChaCha20-Poly1305` с PASETO PAE AAD.
Удаляются: `org.org_settings`, `OrgSettingsCascadeService`, оба `PgOrgSettingsRepository`, `resolveLocale()`, `crm_settings`. Таблица `ntf_preferences` расщепляется: `quiet_hours` и мастер-тумблеры переходят в `CoreSettings`, а матрица каналов остаётся в доменной `notifications.ntf_channel_routing_matrix`.

### 3. Точные PHP 8.6 контракты (`packages/sdk/src/Settings/`)
- **Enums (`FlexCrm\Sdk\Settings\Contract`):**
  - `SettingScope: string` (ранги 0..6): `SystemDefault = 'system_default'` (`0`, non-DB), `PlanAppDefault = 'plan_default'` (`1`, non-DB), `Account = 'account'` (`2`), `Company = 'company'` (`3`), `Department = 'department'` (`4`), `ActiveRole = 'active_role'` (`5`), `User = 'user'` (`6`). Методы: `rank(): int`, `isPersistableInTenantDb(): bool`, `__debugInfo()`.
  - `SettingSensitivity: string`: `Public = 'public'`, `Internal = 'internal'`, `Secret = 'secret'` (+ `__debugInfo()`).
  - `DepartmentConflictPolicy: string`: `ContextOrPrimary = 'context_or_primary'`, `StrictestLockWins = 'strictest_lock'`.
  - `SettingWidget: string`: `Switch`, `Text`, `Textarea`, `SecretInput`, `Integer`, `Decimal`, `Duration`, `Select`, `MultiSelect`, `TimeOfDay`, `Timezone`, `CodeJson`.
  - `UiRuleEffect: string`: `Show = 'SHOW'`, `Hide = 'HIDE'`, `Enable = 'ENABLE'`, `Disable = 'DISABLE'`.
- **Декларативные DTO и интерфейсы (без суффиксов):**
  - `UiVisibilityRule(UiRuleEffect $effect, string $dependsOnSettingKey, array $conditionSchema, bool $failWhenUndefined = true)`
  - `SettingUiMeta(string $sectionKey, string $labelKey, string $descriptionKey, SettingWidget $widget, int $order = 100, ?string $helpUrl = null, array $rules = [], array $enumLabelKeys = [], array $widgetOptions = [])`
  - `SettingDefinition`: `schemaDraft = 'https://json-schema.org/draft/2020-12/schema'`; поля `key`, `module`, `group`, `valueSchema`, `defaultValue`, `allowedScopes`, `lockableAtScopes`, `sensitivity`, `readPermission`, `writePermission` (строго 3-сегментные `<module>.<resource>.<action>`), `uiMeta`, `?lockPermission = null`, `?requiredTariffFeature = null` (`<domain>.<item>.(enabled|limit|days)`), `bool $requiresAppSeat = false`, `disabledByTariffValue = null`, `DepartmentConflictPolicy $departmentPolicy = ContextOrPrimary`, `int $version = 1`.
    **Жёсткое правило компилятора `settings:compile`:** запрещён `float` (`"type": "number"`) — допустимы только `integer` или `string` с `x-flex-type: "decimal"` / `\BcMath\Number` / `\Time\Duration`.
  - `SettingResolutionContext(string $accountId, ?string $companyId = null, array $companyHierarchyIds = [], ?string $contextDepartmentId = null, array $primaryDepartmentPathIds = [], array $allMemberDepartmentPaths = [], ?string $activeRoleId = null, ?string $userId = null)`
  - `CascadeTraceStep(SettingScope $scope, string $scopeId, string $status, mixed $maskedOrPlainValue, bool $lockedFlag, ?int $rowVersion = null)`
  - `EffectiveSetting`: `value()` **бросает `SecretPlaintextForbiddenException`** для `SettingSensitivity::Secret`; `toSafePublicPayload()` отдаёт метаданные без открытого секрета.
  - `ModuleSettingsCrossValidator`: `validate(array $effectiveModuleValues, SettingResolutionContext $context): array` (возвращает `CrossValidationViolation[]`).
  - `ModuleSettingsContributor`: `public const int CONTRACT_VERSION = 1;`, `moduleKey(): string`, `definitions(): array`, `crossValidators(): array`.
  - `#[Attribute(TARGET_PROPERTY | TARGET_PARAMETER)] final readonly class BindSetting(public string $key)`
  - `TypedSettingsReader`: `getBool`, `getInt`, `getString`, `getDecimal(...): \BcMath\Number`, `getDuration(...): \Time\Duration`, `getEnum`, `getStringList`, `getDto`, `inspect(...): EffectiveSetting`.
- **Контур секретов (`FlexCrm\Sdk\Settings\Security`):**
  - `ConcealedSecret(#[SensitiveParameter] private string $plaintext)` (`expose(): string`, `__debugInfo(): ['concealed' => true]`)
  - `SecretSettingReader`: `readSecret(string $key, SettingResolutionContext $context, ModuleSecretCapability $capability): ?ConcealedSecret`
  - `EncryptedSecretEnvelope(string $encryptedCiphertext, string $encryptedDek, string $kekId, array $secretMeta)`
  - `SodiumEnvelopeCipher` (контракт/реализация в крипто-пакете шасси или `Sdk\Bridge`): `encryptSecret`, `decryptSecret`, `rewrapDek`, `static paeEncode(array $pieces): string`:
    - `AAD_data = PAE(["flexcrm.cfg.val.v1", account_id, scope_level, scope_id, setting_key, (string)row_version])`
    - `AAD_wrap = PAE(["flexcrm.cfg.dek.v1", kek_id, account_id, setting_key])`
    - Per-Tenant KEK выводится через `sodium_crypto_kdf_derive_from_key`. `rewrapDek()` ротирует KEK без расшифровки `encrypted_ciphertext`.

### 4. Алгоритм 7-уровневого каскада и запись с `locked_by_parent`
1. **Tariff & AppSeat Gate:** если `requiredTariffFeature` выключена в `EntitlementSnapshot v2` или (`requiresAppSeat && нет AppSeat у userId`) $\rightarrow$ немедленный возврат `disabledByTariffValue ?? defaultValue`, `sourceScope = SystemDefault`, `isForcedByTariffGate = true`, `isLocked = true`; существующие строки БД сохраняются со статусом `dormant_unentitled_tariff` без удаления.
2. **Rank 0 (`SystemDefault`):** база из `SettingDefinition::$defaultValue`.
3. **Сборка цепи Ranks 1..6:** `PlanAppDefault (1)` $\rightarrow$ `Account (2)` $\rightarrow$ `Company ltree (3, nlevel ASC)` $\rightarrow$ `Department ltree (4, nlevel ASC по ContextOrPrimary или StrictestLockWins)` $\rightarrow$ `ActiveRole (5)` $\rightarrow$ `User (6)`.
4. **Прямой проход (1 $\rightarrow$ 6):** узлы вне `allowedScopes` пропускаются (`ignored_disallowed_scope`); если установлен `lockedBy !== null`, все нижестоящие значения игнорируются (`shadowed_by_lock`); иначе применяется значение узла и при `N.locked === true` (если разрешено в `lockableAtScopes` или на уровне `PlanAppDefault`) выставляется `lockedBy` (`applied_and_locked`).
5. **Запись (`PATCH` / `reset`):** транзакционная блокировка `pg_advisory_xact_lock(hashtextextended(account_id::text || ':' || setting_key, 0))` (без сессионных блокировок `S09`), проверка `locked = true` у **строгих предков** (`rank < targetScope.rank()`, а для `Company`/`Department` также `scope_path @> :target_path AND scope_path <> :target_path`) $\rightarrow$ при совпадении `403 setting_locked_by_parent` (сам запирающий узел себя не блокирует). Затем проверка OCC `expected_version` и прогон `ModuleSettingsCrossValidator` на полном эффективном срезе (`422 settings_cross_validation_failed`).

### 5. PG 19 DDL и RLS-правила (схема `settings`)
Владелец — модуль `Settings` клетки `apps/crm`, схема **`settings`**, роль `crm_core_runtime` (перенесено из `core.*` по `CF-06`):
- **`settings.settings_epochs`:** `account_id uuid PRIMARY KEY`, `current_epoch bigint NOT NULL DEFAULT 1 CHECK (current_epoch >= 1)`, `updated_at timestamptz NOT NULL DEFAULT now()`.
- **`settings.module_settings`:**
  - `id uuid PRIMARY KEY DEFAULT uuidv7()`, `account_id uuid NOT NULL`, `module_key text` (`^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$`), `setting_key text` (`^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,4}$`), `scope_level text` (`IN ('account','company','department','active_role','user')`), `scope_id text` (1..128), `scope_path ltree NULL`, `sensitivity text` (`IN ('public','internal','secret')`), `value_jsonb jsonb NULL`, `encrypted_ciphertext bytea NULL`, `encrypted_dek bytea NULL`, `kek_id text NULL`, `secret_meta_jsonb jsonb NULL`, `locked boolean NOT NULL DEFAULT false`, `schema_version integer NOT NULL DEFAULT 1`, `version bigint NOT NULL DEFAULT 1`, `updated_by uuid NOT NULL`, `updated_via_role_id uuid NULL`, `created_at timestamptz`, `updated_at timestamptz`.
  - Ограничения: `uq_settings_module_settings_scope (account_id, setting_key, scope_level, scope_id)`, `chk_no_user_lock` (`scope_level <> 'user' OR locked = false`), `chk_account_scope_id`, `chk_ltree_presence`, `chk_secret_isolation` (`octet_length(encrypted_ciphertext) >= 42`, `octet_length(encrypted_dek) = 73`, `secret_meta_jsonb ? 'is_set'`, `'fingerprint_last4'`, `'hmac_sha256'`, при этом для `secret` `value_jsonb IS NULL`).
  - Индексы: `idx_settings_module_snapshot ... INCLUDE (...) WHERE scope_level <> 'user'`, `idx_settings_user_overrides ... WHERE scope_level = 'user'`, `idx_settings_scope_path_gist USING GIST (scope_path gist_ltree_ops(siglen=64))`, `idx_settings_kek_rotation (kek_id, id) WHERE sensitivity = 'secret'`.
- **`settings.module_settings_history`:** append-only журнал (`trg_settings_history_immutable` `BEFORE UPDATE OR DELETE` $\rightarrow$ `SQLSTATE 42501`), `chk_history_secret_zero_leakage` (для `secret` запрещён любой plaintext и ciphertext — только `secret_meta` с `hmac_sha256`).
- **`settings.idempotency_keys`:** `PRIMARY KEY (account_id, actor_id, idempotency_key)`, `request_sha256 bytea` (32B), `response_status int`, `response_body_jsonb jsonb`, `expires_at timestamptz (+24h)`.
- **RLS и права:** на всех 4 таблицах `ENABLE + FORCE ROW LEVEL SECURITY` и **4 раздельные политики** через `RlsPolicyBuilder` с `(SELECT nullif(current_setting('flexcrm.account_id', true), '')::uuid)` (`InitPlan`); `REVOKE ALL ON ALL TABLES IN SCHEMA settings FROM PUBLIC; GRANT ... TO crm_core_runtime;`.

### 6. Кросс-клеточный кэш (`< 1 мс`), REST и MCP
- **Redis Cluster Hash-Tagged Keys (`{cfg:<accountId>}`):**
  - `{cfg:<acc>}:epoch`, `{cfg:<acc>}:tariff`, `{cfg:<acc>}:m:<module>:org`, `{cfg:<acc>}:u:<userId>`, `{cfg:<acc>}:lock:m:<module>`.
  - Чтение за 1 round-trip (`< 1 мс`) через `EVALSHA_RO` на `KEYS[1..4]` (один слот Redis Cluster — `0` риска `CROSSSLOT`) + локальный `CascadeEvaluator` в PHP.
  - При расхождении эпохи — singleflight Wire RPC `POST /internal/v1/settings/snapshot/get` (заголовки `FlexCrm-*`).
  - Инвалидация: post-commit Lua bump эпохи + Outbox-событие `core.settings.changed.v1`.
- **6 REST endpoints:** `GET /api/v1/settings/schema`, `GET /api/v1/settings/{module}`, `PATCH /api/v1/settings/{module}` (`Idempotency-Key`), `POST /api/v1/settings/{module}/reset`, `GET /api/v1/settings/{module}/history` (курсор по UUIDv7 `history_id`), `POST /api/v1/settings/{module}/rollback` (`secret` запрещён $\rightarrow$ `422 secret_rollback_prohibited`).
- **6 MCP-инструментов (`settings_*`, `CF-09`):**
  1. `settings_list_modules` (`RO: true, Destr: false, Idemp: true`)
  2. `settings_get_schema` (`RO: true, Destr: false, Idemp: true`, для `secret` `x-mcp-writable: false`)
  3. `settings_get_effective` (`RO: true, Destr: false, Idemp: true`, для `secret` только `{is_configured}` без `last4`)
  4. `settings_explain` (`RO: true, Destr: false, Idemp: true`, для `secret` `[REDACTED_SECRET]`)
  5. `settings_update` (`RO: false, Destr: true, Idemp: true` — единый 2-фазный `ConfirmationGate` в `AgenTools`: билет с `at1:` JCS-хешем аргументов + эпохами + `AppSeat` аппрувера; для `secret` — `isError: true` + URL Mode Elicitation). **Тихие часы `notifications.quiet_hours.*` изменяются только здесь** (с учётом `scope_level`, `locked_by_parent` и `WorkdayAndQuietHoursCrossValidator`), обходной тул `#6` ликвидирован.
  6. `settings_reset` (`RO: false, Destr: true, Idemp: true` — 2-фазный `ConfirmationGate`; запрет для `secret`).

### 7. Отвергнутые альтернативы
1. **Отдельный пакет `packages/core-settings-sdk` и схема `core.*`:** нарушают `CF-01` и `CF-06`.
2. **Использование `float` в JSON Schema настроек:** вызывает погрешности округления денег, часов и квот.
3. **Ключи Redis без hash-tag `{cfg:<acc>}`:** ломают атомарное мульти-ключевое чтение `EVALSHA_RO` в Redis Cluster ошибкой `CROSSSLOT`.
4. **Обходной `notifications.preferences.update_quiet_hours` (`#6`):** разрушает каскадную модель, иерархическую блокировку `locked_by_parent` и 2-фазный HITL.

### 8. Тесты
- **Unit & Compiler Tests:** запрет `"type": "number"` в `settings:compile`; 7-уровневый каскад для `ContextOrPrimary` и `StrictestLockWins`; `SecretPlaintextForbiddenException` при вызове `EffectiveSetting::value()` и `__debugInfo()` на `ConcealedSecret`; PAE AAD tamper-test (изменение `account_id`, `scope_id`, `setting_key` или `row_version` роняет дешифрование `SodiumEnvelopeCipher`) + ротация KEK через `rewrapDek()`.
- **PG 19 Concurrency & Security Tests:** гонка конкурентных `PATCH` с `pg_advisory_xact_lock` против `locked_by_parent`; append-only триггер `settings.module_settings_history` (`42501`); отсутствие утечек секретов в истории и при `rollback`; InitPlan `EXPLAIN` для 4 RLS-политик по `flexcrm.account_id`.
- **Redis Cluster & MCP Tests:** `EVALSHA_RO` на реальном многошардовом кластере (`< 1 мс`, `0` `CROSSSLOT`), singleflight при cache miss, 2-фазный `ConfirmationGate` для `settings_update`/`settings_reset`, запрет чтения plaintext и отказ `isError: true` при попытке записи секрета через MCP.

---

## `ADR-N14`: Выделение платформенных модулей `SavedViews`, `Projects`, `Boards` (`LexoRank`) и `SmartProcesses` (`ConstructorSDK`)

### 1. Контекст и проблема
На `HEAD` и в ранних проектах сквозные механизмы UI и конструктора (сохранённые представления, проектные пространства, канбан-сортировка и пользовательские смарт-процессы) либо смешивались в свалке `core.*`, либо требовали колонок `kanban_rank` прямо внутри таблиц сущностей (`deals`, `tasks`), либо использовали JSONB-фильтры, уязвимые к FLS-оракулам (`proleakproof = false`).

### 2. Принятое решение
Четыре платформенных модуля выделяются в самостоятельные чистые слайсы клетки `crm` (`modules/crm/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\<Module>\`, с собственными схемами PG 19 `CF-06`):

1. **`SavedViews` (схема `views`):**
   - Переносит `core.saved_views` в **`views.saved_views`** (`view_id uuid PK DEFAULT uuidv7()`, `company_id uuid`, `entity_type text COLLATE "C"`, `owner_actor_id uuid`, `is_shared_company boolean DEFAULT false`, `title text`, `layout_kind text COLLATE "C" DEFAULT 'table' CHECK (layout_kind IN ('table','kanban','calendar','gantt'))`, `filter_ast_json jsonb`, `sort_spec_json jsonb`, `columns_json jsonb`, `created_at`, `updated_at`).
   - 4-policy InitPlan RLS по `(SELECT nullif(current_setting('flexcrm.active_company_id', true), '')::uuid)` и (для `SELECT`) `(is_shared_company OR owner_actor_id = (SELECT nullif(current_setting('flexcrm.actor_user_id', true), '')::uuid))`.
   - **Интеграция с 4-контурным FLS (`ADR-N19`):** при выполнении чужого `SavedView` (`isSavedViewExecution: true` в `StructuredQuerySpec`) `LeakproofQueryCompiler` автоматически вычищает скрытые (`Hidden`) и маскированные колонки/сортировки (`droppedRestrictedViewColumns`), но если в `filter_ast_json` присутствует фильтр по `Hidden` или `Masked` полю — исполнение немедленно блокируется с **`403 saved_view_filter_restricted`** (anti-oracle).

2. **`Projects` (`ProjectSpaces`, схема `projects`):**
   - Модуль проектных пространств объединяет в единый контекст сущности из `Tasks`, папки `apps/files`, групповой чат `apps/messenger` и ленту `apps/feed` через контракты `EntityTypeRegistry` и 7 событий `core.entity.*.v1`.
   - **Гибридная модель прав (`CF-16`):** вместо поштучной раздачи ACL на тысячи файлов проекта `Projects` публикует групповые Principal-Group URN вида **`urn:flex:project:<project_id>:<role>`** (аналогично `urn:flex:org:dept:<id>:*`), которые синхронизируются в `files.entity_acl_mirrors` с монотонным `acl_version` и проверяются 4-векторным забором `pv`.

3. **`Boards` (схема `boards`):**
   - Выделяет канбан-представление из таблиц доменных сущностей (`CF-17`).
   - Вместо колонки `kanban_rank` в таблицах `sales.deals` или `tasks.*` вводится вынесенная проекция **`boards.board_card_positions`** с индексируемым ранжированием **LexoRank Base-62** (ключ `(company_id, board_id, stage_id, entity_type, entity_id)` и индекс сортировки по `lexo_rank COLLATE "C"`).
   - Это позволяет одной задаче или сущности одновременно находиться на нескольких досках (доска проекта, доска спринта, «Мой план») с независимым порядком карточек на каждой доске и подключаться к стадийной автоматизации `Automation` (лёгкие триггеры/роботы с глубиной `causation_depth <= 8`, `ADR-N25`).

4. **`SmartProcesses` (`ConstructorSDK`, схема `smart_process`):**
   - Переименовано из `DynamicProcesses` (`ADR-N08`; движок графов согласований выделен в отдельный модуль `Workflows`, схема `workflows`).
   - Работает на `0` runtime DDL поверх `entities.entity_type_catalog` (`sp.<slug>`, `ADR-N11`) и `ConstructorSDK`: пользовательские записи хранятся в **`smart_process.sp_items`**, где наряду с JSONB-полезной нагрузкой предусмотрен фиксированный пул **нативных leakproof-слотов** (`slot_num_1..10 numeric(18,4)`, `slot_str_1..10 text`, `slot_ts_1..10 timestamptz`, `slot_uuid_1..10 uuid`), синхронизируемых триггером `BEFORE INSERT OR UPDATE`, и таблица **`smart_process.sp_field_eav_index`** для полей сверх пула, а полнотекст — в **`access.entity_field_search_index`** (`field_key = ANY($unmaskedReadableFields)`).
   - **Почему это обязательно:** операторы JSONB `->`/`->>` в PostgreSQL имеют `proleakproof = false`, поэтому планировщик PG 19 не может безопасно проталкивать пользовательские фильтры внутрь индексного скана до RLS/FLS-проверки; проекция в нативные слоты полностью устраняет leakproof-деградацию и side-channel утечки значений скрытых полей.
   - **Нейминг (`Конфликт #10`):** ключ типа сущности всегда имеет префикс `sp.<slug>`, а ключи прав Azguard используют префикс `smart_process.<resource>.<action>`.

### 3. Отвергнутые альтернативы
1. **Хранение `kanban_rank` в таблицах `deals` / `tasks`:** делает невозможным независимую сортировку одной сущности на нескольких досках и заставляет мутировать доменную таблицу при каждом drag-and-drop.
2. **Фильтрация и сортировка смарт-процессов напрямую по `custom_fields->>'...'`:** нарушает 4-контурный FLS (`proleakproof = false`) и ломает индексную производительность без `CREATE INDEX` в рантайме.
3. **Общая схема `core.*` для `saved_views` или сохранение `DynamicProcesses`:** нарушает границы схем (`CF-06`) и разделение `SmartProcesses` vs `Workflows` (`ADR-N08`).

### 4. Тесты
- **`SavedViews` FLS Anti-Oracle Tests:** проверка удаления `Hidden`/`Masked` колонок и сортировок без падения вьюхи + обязательный `403 saved_view_filter_restricted` при наличии скрытого поля в `filter_ast_json`.
- **`Boards` LexoRank Tests:** вставка между плотно упакованными рангами Base-62, триггер/процедура ребалансировки при исчерпании длины ранга, независимость позиций одной `EntityRef` на 3 разных досках одновременно.
- **`Projects` Integration Tests:** автосвязывание ресурсов при создании `ProjectSpace`, генерация и отзыв `urn:flex:project:<id>:*` в `files`/`messenger`.
- **`SmartProcesses` Zero-DDL & Leakproof Tests:** создание типа `sp.<slug>` с `0` DDL-запросами к БД, синхронизация `slot_*` и `sp_field_eav_index` на `INSERT`/`UPDATE`, проверка `EXPLAIN` индексного доступа без `proleakproof` блокировок, перелив >10 полей в EAV-индекс.

---

## `ADR-N15`: Перенос владения производственным календарём РФ в модуль `Calendar` (`calendar.work_calendars`)

### 1. Контекст и проблема
На `HEAD` и в отчётах между собой конфликтовали два варианта размещения производственного календаря РФ (праздничные, предпраздничные сокращённые и перенесённые выходные дни): отчёт `#14` отдавал его в модуль учёта рабочего времени `Attendance`, а отчёт `#19` — в общую схему `core.*` (`CF-18`). Оба варианта дефектны:
- размещение в `Attendance` делает `Tasks` (расчёт SLA/дедлайнов с учётом рабочих дней) и прочие модули зависимыми от узкого HR-модуля `Attendance`, создавая риск циклов с `Tasks` в DAG миграций и Deptrac;
- размещение в `core.*` нарушает конституционный запрет на свалочные схемы (`CF-06`).

### 2. Принятое решение
- Владельцем производственного календаря РФ назначается самостоятельный модуль **`Calendar`** (`modules/crm/Calendar/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\Calendar\`, схема PG 19 **`calendar`**).
- Каноническая таблица **`calendar.work_calendars`** хранит федеральный производственный календарь РФ и опциональные корпоративные/региональные переопределения по `company_id` (с 4-policy InitPlan RLS по `flexcrm.active_company_id` и ролью `crm_core_runtime`).
- Модуль `Calendar` предоставляет чистый доменный контракт расчёта рабочих дней, рабочих часов и переносов выходных в модульном графе (без зависимостей на `Tasks` и `Attendance`).
- **`Tasks`** и **`Attendance`** выступают равноправными потребителями `Calendar` — граф зависимостей и DAG миграций `tenant-migrations.json` (`calendar` $\rightarrow$ `tasks`, `attendance`) остаются строго ацикличными.

### 3. Отвергнутые альтернативы
1. **Хранение в `Attendance` (`#14`):** порождает недопустимую зависимость `Tasks -> Attendance` и смешение HR-учёта посещаемости с общим календарным расчётом.
2. **Хранение в `core.*` (`#19`):** нарушает правило «1 схема = 1 владелец» (`CF-06`).

### 4. Тесты
- **Architecture & Migration DAG Gates:** Deptrac подтверждает отсутствие обратных рёбер `Calendar -> Tasks` и `Calendar -> Attendance`; топологический валидатор `tenant-migrations.json` проверяет, что миграции схемы `calendar` выполняются до потребителей.
- **Domain Calendar Tests:** корректный расчёт рабочих дней через государственные праздники РФ, перенесённые выходные и предпраздничные сокращённые дни; проверка изоляции кастомных корпоративных календарей между `company_id` под PG 19 `FORCE RLS`.
