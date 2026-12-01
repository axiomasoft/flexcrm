# S05.2 — Тарифный каталог v2, `EntitlementSnapshot v2` и алгоритмы мест (`ADR-N39`: `pool_epoch`, `transferAppSeat`, 14д `read_only_excess`)

> **Модульный срез спецификации:** [`../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](../S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 4. Тарифный каталог v2 и алгоритмы custody-выдачи, отзыва, `transferAppSeat (10/10)` и 14-дневного даунгрейда

### 4.1. Тарифный каталог v2 (`tariff-catalog.v2.json` → `entitlements.cp_catalog_*`)

По решениям **`CF-11`**, **`CF-12`**, **`ADR-N20`** упраздняются монолитные тиры `TIERS = ['solo', 'smb_pro', 'enterprise']`, подслоты вида `app:construction:external_seat` и дублирующиеся таблицы мест.

#### Каноническая структура слотов, режимов лицензирования и классов квот

| Слот (`^(plan\|app\|addon\|pack):[a-z0-9_]+$`) | `component_kind` | `licensing_mode` | `seat_dependency` | `tax_category` | `revenue_recognition` | Прайсинг (`tier_mode`) |
|---|---|---|---|---|---|---|
| **`plan:base`** | `base_plan` | `per_seat_subset` *(базовый пул)* | `requires_base_seat` *(самодостаточный корень)* | `ru_registry_software_license` (`vat_exempt_149_2_26`) | `ratable_over_period` | `graduated` (1..10 / 11..50 / 51..200 / 201+) |
| **`app:construction`** | `app_module` | `per_seat_subset` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`app:construction_external`** | `app_module` | `per_seat_standalone` | `standalone_external_allowed` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`app:accounting`** *(CRM + `iFina`)* | `app_module` | `hybrid_base_plus_seats` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_fee_minor` + `flat_unit` |
| **`app:hospitality`** | `app_module` | `per_seat_subset` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`app:clinics`** / **`app:logistics`** | `app_module` | `per_seat_subset` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`addon:collab`** / **`addon:sheets`** | `resource_addon` | `account_flat` | `none` | `ru_registry_software_license` | `ratable_over_period` | `none` (`flat_fee_minor`) |
| **`addon:storage_10gb`** / **`addon:extra_company`** | `resource_addon` | `account_flat` | `none` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` (шаг `unit_step = 1`) |
| **`addon:implementation_support`** | `resource_addon` | `account_flat` | `none` | **`taxable_standard_service`** (`vat_22`) | `ratable_over_period` | `none` (выделена отдельно от Реестра ПО!) |
| **`pack:ai_credits_1m`** | `usage_pack` | `account_flat` | `none` | `usage_metered_pack` (`vat_22` / по режиму) | **`upon_consumption`** | `flat_unit` (**без прорации и без скидки цикла**) |

**Четыре класса квот:**
- **Class A (булевы фичи):** `<domain>.<item>.enabled` в `EntitlementSnapshot v2` (`crm.core.enabled`, `collab.core.enabled`, `sheets.core.enabled`, `attendance.core.enabled`, `ai.mcp.enabled`, `mcp.write.enabled`, `construction.ks2_ks3.enabled`, `accounting.aifina_federation.enabled`, `hospitality.pms_chessboard.enabled`).
- **Class B (пользовательские места):** жёсткая сериализация в `flexcrm_control.entitlements.cp_account_seat_pools` + Ed25519 `custody_proof` в `acc_<hex>.access.acc_app_seat_assignments`.
- **Class C (лимиты записей):** `<domain>.<item>.limit` / `.days` (проверяются в `acc_<hex>` под транзакционным `pg_try_advisory_xact_lock`, отвязаны от числа сотрудников: `crm.contacts.limit`, `org.companies.limit`, `audit.retention.days`).
- **Class D (объёмные/расходуемые квоты):** `vaulter.storage_bytes.limit` (в `BigInteger` байтах), `ai_credits` в `ControLLM` (2-фазный резерв `reserve_v2 → capture_v2 / release_v2`).

**Компактный `EntitlementSnapshot v2`:** RFC 8785 JCS + `Ed25519`, размер **строго `< 16 KiB`** (только агрегаты пулов, **0** списков пользователей), TTL `5 мин`, окно автономной работы `stale_until = 15 мин`.

---

### 4.2. Алгоритм custody-выдачи места (`assignBaseSeat` / `assignAppSeat`) — без 2PC (`S04`, `S05`, `S06`)

Участвуют две плоскости:
- **Плоскость 1 (`apps/central`, БД `flexcrm_control`, коннект `control_plane`):** `entitlements.cp_account_seat_pools`, `entitlements.cp_seat_allocations`.
- **Плоскость 2 (`apps/crm`, БД `acc_<hex>`, схема `access`):** `access.acc_seat_pool_caps`, `access.acc_app_seat_assignments` (**единственная tenant-таблица мест по `CF-11`**), `access.acc_seat_mutation_outbox`.

#### Шаг 0. Pre-flight (`apps/crm`, `Tx0` — вне транзакции БД)
1. Проверить capability актора `org.seats.manage` (**не требует** наличия собственного `AppSeat` выдающей вертикали!).
2. Проверить существование и статус `userId` (`status = 'active'` в `org.org_memberships`; для `per_seat_standalone` — внешний статус `external_active`).
3. Сгенерировать детерминированный `idempotencyKey` (если не передан клиентом). Убедиться `DB::transactionLevel() === 0` (`S04`).

#### Шаг 1. Атомарный резерв и выпуск `custody_proof` в Control Plane (`POST /internal/v1/central/seats/assign`)
Внутри одной сериализованной транзакции `flexcrm_control`:
1. **Канонический порядок блокировки пулов (полное исключение deadlock `40P01`):**
   ```sql
   SELECT *
     FROM entitlements.cp_account_seat_pools
    WHERE account_id = $1
      AND slot_key = ANY($2) -- для app:* с requires_base_seat: ARRAY['plan:base', $appSlot]
    ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
      FOR UPDATE;
   ```
2. **Проверка вместимости и состояния пула:**
   - Если `pool_state <> 'active'` → отказ `409 entitlements.pool_not_active_for_assignment` (в `grace_over_quota` / `read_only_over_quota` / `suspended` выдача новых мест закрыта!).
   - Если `assigned_seats >= purchased_seats` → отказ `402 entitlements.seat_pool_exhausted` (с метаданными `slot_key`, `purchased_seats`, `assigned_seats`, `can_transfer = true`).
   - Если `seat_dependency = 'requires_base_seat'` — проверить наличие активной записи `plan:base` (`state IN ('active', 'reserved_lease')`) у `userId`; при отсутствии → `409 entitlements.base_seat_required_first`.
   - Если у `userId` уже есть активное место в этом `slot_key` → возврат существующего гранта (идемпотентность) либо `409 entitlements.seat_already_assigned`.
3. **Вычисление минимального свободного `seat_ordinal` $\in [1, \text{purchased\_seats}]$:**
   - Выбирается наименьшее натуральное $k \in \{1 \dots \text{purchased\_seats}\}$, не занятое строкой `cp_seat_allocations` со `state IN ('reserved_lease', 'active', 'blocked_over_quota')`.
4. **Инкремент пула и эпохи:**
   - `UPDATE entitlements.cp_account_seat_pools SET assigned_seats = assigned_seats + 1, app_seat_epoch = app_seat_epoch + 1, updated_at = now() WHERE id = $poolId RETURNING app_seat_epoch;`
5. **Криптографическая подпись `custody_proof` (Ed25519 приватным ключом `signing_kid` Control Plane):**
   ```text
   canonical_custody_msg = "seat_v2|" || account_id || "|" || user_id || "|" || slot_key || "|" || allocation_id || "|" || seat_ordinal
   custody_proof         = Ed25519_Sign(cp_private_key[signing_kid], UTF8(canonical_custody_msg))  -- 64 байта
   ```
6. **Идемпотентная вставка через нативный PG 19 `ON CONFLICT DO SELECT FOR UPDATE` (без сжигания XID на дублях):**
   ```sql
   INSERT INTO entitlements.cp_seat_allocations (
       id, pool_id, account_id, slot_key, user_id, seat_ordinal,
       state, is_pinned, custody_proof, signing_kid, idempotency_key,
       lease_expires_at, assigned_by
   ) VALUES (
       $allocId, $poolId, $accId, $slotKey, $userId, $ordinal,
       'reserved_lease', false, $custodyProof, $signingKid, $idempKey,
       now() + interval '30 seconds', $actorId
   )
   ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE
   RETURNING *;
   ```
7. `COMMIT` Control Plane → возврат `SeatCustodyGrant` (подписанный Wire-ответ, `leaseTtlSeconds = 30`).

#### Шаг 2. Локальная проекция в Tenant Data Plane (`apps/crm`, `Tx1` в `acc_<hex>`)
1. `SET LOCAL flexcrm.*` + `access.verify_epoch_fence_v1(...)`.
2. `INSERT INTO access.acc_app_seat_assignments (...)` с `custody_proof`, `signing_kid`, `seat_ordinal`, `status = 'active'`, `assigned_epoch = $grant->appSeatEpoch` (`ON CONFLICT (cp_allocation_id) DO NOTHING`).
3. `UPDATE access.acc_seat_pool_caps SET assigned_seats = ..., app_seat_epoch = GREATEST(app_seat_epoch, $grant->appSeatEpoch), synced_at = now()`.
4. `UPDATE access.acc_subject_epochs SET app_seat_epoch = GREATEST(app_seat_epoch, $grant->appSeatEpoch) WHERE account_id = $acc AND actor_id = $userId`.
5. `INSERT INTO access.acc_seat_mutation_outbox (event_type = 'seat.custody.confirmed', app_seat_epoch = ..., payload = ...)`.
6. `COMMIT`.

#### Шаг 3. Пост-коммитное подтверждение и реконсиляция (`Tx0-post`, `S05` / `S06`)
1. Обновить Redis: `HSET {authz:<acc>}:epochs seat:<userId> <epoch>` и `HSET {ent:<acc>}:seats:<epoch> "<userId>:<slotKey>" <payload>`.
2. Выполнить асинхронный/outbox Wire-вызов `POST /internal/v1/central/seats/confirm-lease` (`confirmSeatLease(accountId, allocationId)`), переводящий `cp_seat_allocations.state` из `'reserved_lease'` в `'active'` (`lease_expires_at = NULL`).
3. **Отказоустойчивая реконсиляция (`reconcileSeatCustody`, cron каждые 5 мин + lease sweeper каждые 30 сек):**
   - Если `apps/crm` упал между Шагом 1 и Шагом 2: по истечении `30s` sweeper в `apps/central` переводит протухший `reserved_lease` в `state = 'released'` (`release_reason = 'lease_expired'`), декрементирует `assigned_seats - 1` и инкрементирует `app_seat_epoch + 1`.
   - Если `apps/crm` закоммитил Шаг 2, но упал до подтверждения Шага 3: `acc_seat_mutation_outbox` доставляет `seat.custody.confirmed`; при коллизии с протухшим лизом `reconcileSeatCustody` сверяет `cp_allocation_id` и либо восстанавливает активный грант (если слот свободен), либо откатывает тенант-строку и публикует аудит-событие.

#### Шестишаговая проверка на горячем пути (`TariffGate::requireAppSeat()`)
1. Проверить Ed25519-подпись RFC 8785 JCS `EntitlementSnapshot v2` (отказ при дубликатах JSON по **S02**) и `now < stale_until`.
2. Проверить `billing_state` и наличие `appSlot` в `snapshot.slots` (`state !== 'suspended'`).
3. Получить строку назначения из `{ent:<acc>}:seats:<app_seat_epoch>` (fallback → `access.acc_app_seat_assignments`) и верифицировать **Ed25519 `custody_proof`** публичным ключом `signing_kid` над `"seat_v2|{$acc}|{$user}|{$slot}|{$allocId}|{$ordinal}"`.
4. При `seat_dependency === 'requires_base_seat'` — верифицировать действующий `custody_proof` слота `plan:base` у того же `actorId`.
5. Проверить режим деградации: если `seat.status === 'blocked_over_quota'` или `slot.state === 'read_only_over_quota'`:
   - `AccessIntent::Mutate` → `403 entitlements.over_quota_read_only`;
   - `AccessIntent::Read` → `AppSeatAccessDecision(allowed: true, isReadOnlyDegraded: true)`.
6. **Анти-подделка tenant-БД:** проверить `seat_ordinal <= slot.purchased_seats + slot.grace_excess_seats`. Подмена строк в скомпрометированной `acc_<hex>` не способна обойти лимит без приватного ключа Control Plane.

---

### 4.3. Алгоритм отзыва места (`releaseAppSeat`, `releaseBaseSeat`, `releaseAllUserSeats`)

1. **Защита зависимости `requires_base_seat` при одиночном отзыве `plan:base`:**
   - В `releaseBaseSeat()` под `FOR UPDATE` блокируются `plan:base` и все `app:*` пулы аккаунта (`ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"`).
   - Если у `userId` есть хотя бы одно активное/blocked место в слоте с `seat_dependency = 'requires_base_seat'` → немедленный отказ **`409 entitlements.active_subset_app_seats_attached`** (с перечнем зависимых слотов).
2. **Храповик самоисцеления при отзыве в `grace_over_quota` / `read_only_over_quota`:**
   - Перевести `cp_seat_allocations` в `state = 'released'`, `released_at = now()`, `release_reason = $reason`.
   - Обновить пул:
     ```sql
     UPDATE entitlements.cp_account_seat_pools
        SET assigned_seats     = assigned_seats - 1,
            grace_excess_seats = GREATEST(0, (assigned_seats - 1) - purchased_seats),
            pool_state         = CASE
                WHEN pool_state IN ('grace_over_quota', 'read_only_over_quota')
                     AND (assigned_seats - 1) <= purchased_seats
                THEN 'active'
                ELSE pool_state
            END,
            grace_started_at   = CASE WHEN (assigned_seats - 1) <= purchased_seats THEN NULL ELSE grace_started_at END,
            grace_ends_at      = CASE WHEN (assigned_seats - 1) <= purchased_seats THEN NULL ELSE grace_ends_at END,
            app_seat_epoch     = app_seat_epoch + 1,
            updated_at         = now()
      WHERE id = $poolId;
     ```
   - Если пул остался в `read_only_over_quota`, но освободилось активное место (`seat_ordinal <= purchased_seats`), наивысший по приоритету `blocked_over_quota` (`is_pinned DESC, seat_ordinal ASC`) промотируется обратно в `active` с новым `custody_proof` и `seat_ordinal`.
3. **Реакция на отзыв в Tenant Plane (`apps/crm`, `Tx1`):**
   - Удаление строки из `access.acc_app_seat_assignments`, обновление `access.acc_seat_pool_caps` и `access.acc_subject_epochs.app_seat_epoch`.
   - **Проверка активной роли (`SingleActiveRole`):** если `access.acc_active_role_sessions.active_role_id` требует отозванный `required_app_slot`, сессия автоматически переводится на `fallback_role_id` (если она не требует отозванного слота) либо `active_role_id = NULL` (`403 access.active_role_seat_revoked`).
   - **Реакция федерации (`iFina`) и `Messenger`:** удаление `{authz:<acc>}:app_grant_epoch:<installed_app_id>`, отправка `Standard Webhooks 1.0` отзыва в `iFina`, перевод подписок `EntityDiscussions` в `suspended_by_seat` (без потери `last_read_message_id` и без вечного `is_revoked`).
4. **Разграничение `org.user.suspended` vs `org.user.deactivated`:**
   - `org.user.suspended`: инкрементирует `rev_epoch`, блокирует вход, **сохраняет** все назначенные места (отпуск/больничный).
   - `org.user.deactivated`: вызывает `releaseAllUserSeats()` — в одной транзакции Control Plane (под `ORDER BY (slot_key <> 'plan:base'), slot_key FOR UPDATE`) снимает сначала все `app:*`, затем `plan:base`, сжимая `grace_excess_seats` по каждому пулу.

---

### 4.4. Алгоритм атомарного переноса `transferAppSeat` при заполненном пуле `10/10`

При заполнении пула `assigned_seats = purchased_seats = 10` обычная пара «снять + выдать» создаёт окно `9/10` (гонка перехвата и ложный `402`). Атомарный `transferAppSeat(accountId, fromUserId, toUserId, appSlot, actorId, idempotencyKey)` исключает окно полностью:

```mermaid
sequenceDiagram
    autonumber
    participant ADM as Admin (org.seats.manage)
    participant CRM as apps/crm (SeatService)
    participant CP as apps/central (Control Plane PG)
    participant TPG as acc_<hex> (access.*)
    participant RED as Redis Cluster

    ADM->>CRM: POST /api/v1/org/seats/transfer (from -> to, app:construction)
    Note over CRM: Tx0: проверка org.seats.manage, toUserId active, DB::transactionLevel() == 0
    CRM->>CP: Wire POST /internal/v1/central/seats/transfer (FlexCrm-* + Idempotency-Key)
    Note over CP: BEGIN SERIALIZED TX
    CP->>CP: SELECT ... FROM cp_account_seat_pools WHERE slot IN ('plan:base','app:construction')<br/>ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE
    CP->>CP: Assert toUserId has active plan:base (if requires_base_seat)<br/>Assert fromUserId has active app:construction (ordinal = K, e.g. 7)<br/>Assert toUserId has NO active app:construction
    CP->>CP: UPDATE cp_seat_allocations (fromUserId) SET state='released', release_reason='transferred_to_peer'
    CP->>CP: INSERT cp_seat_allocations (toUserId) WITH SAME seat_ordinal = K,<br/>new Ed25519 custody_proof, state='reserved_lease' (30s) [ON CONFLICT DO SELECT FOR UPDATE]
    CP->>CP: UPDATE cp_account_seat_pools SET app_seat_epoch = app_seat_epoch + 1<br/>(assigned_seats остаётся строго 10/10 — 0 мс окна 9/10!)
    Note over CP: COMMIT
    CP-->>CRM: Signed Wire 200 SeatCustodyGrant (ordinal=K, new custody_proof, epoch+1)
    Note over CRM,TPG: Tx1 (acc_<hex>)
    CRM->>TPG: BEGIN + tenant_binding + SET LOCAL flexcrm.* + verify_epoch_fence_v1
    CRM->>TPG: DELETE acc_app_seat_assignments (fromUserId, app:construction)<br/>INSERT acc_app_seat_assignments (toUserId, ordinal=K, custody_proof, epoch+1)
    CRM->>TPG: Switch/null active_role_session для fromUserId (если роль требовала app:construction)<br/>UPDATE acc_subject_epochs (оба user_id) + INSERT acc_seat_mutation_outbox ('seat.custody.transferred')
    CRM->>TPG: COMMIT
    CRM->>RED: HSET {authz:acc}:epochs seat:from, seat:to + update {ent:acc}:seats:epoch
    CRM->>CP: confirmSeatLease (reserved_lease -> active)
    CRM-->>ADM: 200 OK (app_seat_epoch, transferred_ordinal=K)
```

**Допустимость `transferAppSeat` в `grace_over_quota`:** перенос разрешён в состояниях `active` и `grace_over_quota` (т.к. `assigned_seats` не растёт); в `read_only_over_quota` разрешён перенос только `active`-места (`seat_ordinal <= purchased_seats`).

---

### 4.5. Алгоритм 14-дневного даунгрейда мест (`grace_over_quota → blocked_over_quota`) — 0 удалённых данных

**Сценарий:** клиент снижает `app:construction` с `10` до `5` купленных мест при `10` назначенных сотрудниках (`ADR-N23`).

```mermaid
stateDiagram-v2
    [*] --> Active: assigned <= purchased
    Active --> GraceOverQuota: Даунгрейд (purchased: 10 -> 5)<br/>grace_excess_seats = 5<br/>grace_ends_at = now() + 14d<br/>Все 10 работают, 11-е закрыто
    GraceOverQuota --> Active: Администратор освободил 5 мест<br/>(храповик: grace_excess_seats == 0)<br/>ИЛИ докупил места до >= assigned
    GraceOverQuota --> ReadOnlyOverQuota: День 14 (now() >= grace_ends_at)<br/>Сортировка: is_pinned DESC, seat_ordinal ASC<br/>Топ-5 -> active; лишние 5 -> blocked_over_quota<br/>(0 байт данных удалено!)
    ReadOnlyOverQuota --> Active: Администратор открепил 5 excess-мест<br/>(tariffs_resolve_over_quota_seats)<br/>ИЛИ докупил 5 мест
    Active --> Suspended: purchased == 0 или полная неоплата<br/>(dunning exhausted -> 100% read-only)
    ReadOnlyOverQuota --> Suspended: Полная неоплата
    Suspended --> Active: Оплата счёта Billium settled
```

#### Детерминированный алгоритм перехода в День 14 (`EnforceOverQuotaGraceJob`)
Запускается планировщиком `central-scheduler` (`Schedule::alwaysOnOneServer()`) каждые 15 минут для пулов `pool_state = 'grace_over_quota' AND grace_ends_at <= now()`:
1. В транзакции `flexcrm_control` блокирует пул `FOR UPDATE`. Пересчитывает `actual_assigned = COUNT(*)` активных мест.
2. Если `actual_assigned <= purchased_seats` → переводит пул в `active`, `grace_excess_seats = 0`, `grace_ends_at = NULL`, выход.
3. Если `actual_assigned > purchased_seats`:
   - Выбирает все активные назначения пула в **детерминированном порядке приоритета выживания**:
     ```sql
     SELECT id, user_id, seat_ordinal, is_pinned
       FROM entitlements.cp_seat_allocations
      WHERE pool_id = $poolId
        AND state = 'active'
      ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC
        FOR UPDATE;
     ```
   - **Первые `purchased_seats` записей** (`row_number <= purchased_seats`) сохраняют `state = 'active'` (полная работа, запись и чтение без перерыва).
   - **Ровно `actual_assigned - purchased_seats` избыточных записей** (`row_number > purchased_seats`) переводятся в **`state = 'blocked_over_quota'`**.
   - Пул переходит в `pool_state = 'read_only_over_quota'`, `app_seat_epoch = app_seat_epoch + 1`, выпускается новый Ed25519 `EntitlementSnapshot v2`.
4. **Синхронизация в Tenant Plane (`apps/crm`):**
   - В `access.acc_app_seat_assignments` у избыточных пользователей выставляется `status = 'blocked_over_quota'`, инкрементируется `app_seat_epoch`.
   - Поведение `TariffGate::requireAppSeat()` для `blocked_over_quota`:
     - `AccessIntent::Read` → **`200 OK`** (`isReadOnlyDegraded = true`, в UI баннер «Лимит лицензий превышен: режим чтения»);
     - `AccessIntent::Mutate` → **`403 entitlements.over_quota_read_only`**;
     - **0 байт данных удаляется**, базовый `plan:base` у сотрудников не страдает (если даунгрейд касался только `app:*`).
   - В **День 0, 7, 11, 13, 14** отправляются уведомления владельцу (`org.seats.manage`) с ссылкой на мастер выбора лишних мест (`tariffs_resolve_over_quota_seats`).

---


| `FourContourFlsAntiOracleTest` | `ADR-N19` | Проверка всех 4 таблиц истинности: `Hidden`/`Masked` в `filter`/`sort`/`groupBy` → `403 access.fls_oracle_blocked`, в `PATCH` → `403` без сравнения со старым значением, в FTS → 0 утечек, в экспорте → обрыв на смене эпох |
| `SeatCustodyConcurrencyAndTamperTest` | `ADR-N20`, `ADR-N21`, `ADR-N23` | Параллельный `transferAppSeat` при `10/10` (0 deadlock `40P01`, 0 ложных `402`); подделка 11-го места в `acc_<hex>` → отказ по `custody_proof`/`seat_ordinal`; 14-дневный грейс → `blocked_over_quota` строго по `is_pinned DESC, seat_ordinal ASC` (0 удалённых строк) |
| `TariffPriceCalculatorGoldenVectorsTest` | `ADR-N22` | 100% прохождение векторов `GV-01..GV-06`, 0 коп. дрейфа нетто/НДС/брутто, PHPStan запрет `float` в `modules/central/Billing`, тест истечения `quote_jcs_hash` (`409`) |


> **Нормативная синхронизация `ADR-N39` + `S04` (`B06`, `M09`, `M10`):**
> 1. **Подпись `custody_proof` v2:** Ed25519 подпись строится строго над строкой `"seat_custody:v2:" || account_id || ":" || slot_key || ":" || user_id || ":" || assignment_id || ":" || pool_epoch` (`64` байта `bytea` + `signing_kid`). Хрупкая runtime-проверка `seat_ordinal <= purchased_seats + grace_excess_seats` **упразднена** (при освобождении мест `1..5` оставшиеся места `6..10` остаются полностью валидными, а при отзыве/переносе инкремент `pool_epoch` перевыпускает актуальные proofs и делает невозможным replay старой строки).
> 2. **День 14 просрочки (`10 -> 5`):** статус `read_only_excess` выставляется **только** 5 избыточным назначениям (`is_pinned DESC, seat_ordinal ASC, id ASC`), тогда как 5 сохранённых назначений остаются `status = active`. Проверка `requireAppSeat` блокирует запись **только** при `seat.status === read_only_excess` (или `slot.state === suspended_unpaid`), гарантируя, что при `slot.state === over_quota_enforced` 5 оплаченных пользователей продолжают полноценно писать, а 5 избыточных работают в read-only!
> 3. **Строгое соблюдение `S04` (`Tx0-post`):** внутри БД-транзакции `Tx1` выполняются только мутация строк `access.acc_app_seat_assignments` и запись durable intent в outbox; прогрев Redis и вызов Wire `confirmSeatLease` выполняются строго **после `COMMIT`** (`Tx0-post` / `SeatCustodyReconcilerService` по `operation_id`).
> 4. **Единая схема `EntitlementSnapshot v2` (`examples/contracts/entitlement-snapshot.v2.schema.json`):** корневые поля `stale_until` и `slots` (с `grace_excess_seats`, `pool_epoch` и состояниями `active | grace_over_quota | over_quota_enforced | suspended_unpaid`); для зарезервированного шва `app:accounting` в `tariff-catalog.v2.json` закреплён режим `hybrid_base_plus_seats` (`availability_status: "reserved_seam"`).
