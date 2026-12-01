# Кластер 04: Права Доступа (`Access`), Динамические Роли и 4-Контурный FLS (ADR-N16 … ADR-N19)

`plan-new/decisions/04-access-control-roles-and-fls.md` · ADR-N16 … ADR-N19

- **Модуль:** `Access`
- **Расположение:** `modules/crm/Access` (`src/{Domain,Application,Infrastructure,Presentation}`)
- **PSR-4:** `FlexCrm\Modules\Access\`
- **Composer:** `flexcrm/mod-access`
- **Схема БД в `acc_<hex>`:** `access` (смежное чтение `org.org_units`, `org.memberships`, маркер `public.tenant_binding`)
- **Базовый SDK:** `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\Access\`, `AccessContracts.php`, 0 I/O)

---

## 0. Контекст: дефекты текущей архитектуры и пробелы контуров доступа

| ID | Проблема / Дефект | Категория | Источник в каноне |
|---|---|---|---|
| D-01 | Монолитный `SystemRoleCatalogDefinition`: один класс в модуле доступа знает права всех модулей и вертикалей | Дефект базы | `DECISIONS.md` §1, ADR-N17 |
| D-02 | Системные роли `'company_owner'` и `'company_admin'` захардкожены строковыми литералами | Дефект базы | `DECISIONS.md` §1, ADR-N17/N18 |
| D-03 | Владелец аккаунта/компании обходит проверку персонального места `AppSeat` | Дефект базы | `DECISIONS.md` §1, ADR-N21 |
| D-04 | RLS-политики `CREATE POLICY ... FOR ALL` вместо четырёх покоммандовых политик с `InitPlan` | Дефект базы | CF-08, `DECISIONS.md` §1 |
| D-05 | Заголовки Wire `X-FlexCrm-*` вместо `FlexCrm-*` и единый нетипизированный канал вместо пооперационного Wire RPC | Дефект базы | CF-10, `DECISIONS.md` §1 |
| D-06 | Разрозненные классы исключений в модулях вместо единого `DomainProblem` и `ProblemProjector` | Дефект базы | ADR-N04 |
| G-01 | Резолюция прав внутри открытой БД-транзакции (нарушение S04: внешний I/O в Redis/Wire под блокировками БД) | Пробел контура | ADR-N16, S04 |
| G-02 | Отсутствие забора эпох в Tx1: запрос со старым решением после отзыва роли, места или FLS способен закоммититься | Пробел контура | ADR-N16, S01 |
| G-03 | Слияние прав нескольких ролей пользователя без модели единственной активной роли в сессии | Пробел контура | ADR-N18 |
| G-04 | Отсутствие сериализованной защиты последнего владельца (`anti-lockout`) с учётом `org.memberships` при конкурентных отзывах | Пробел контура | ADR-N18, S01/S09 |
| G-05 | Поверхностный FLS только на уровне сериализатора: утечки через фильтры, сортировку, FTS, `SavedViews`, экспорт и RAG | Пробел контура | ADR-N19, S11 |

### 0.1. Общая схема кластера `Access`

```mermaid
flowchart LR
    subgraph SDK["packages/sdk · FlexCrm\\Sdk\\Access (0 I/O)"]
        PCC["PermissionCatalogContributor"]
        AR["AccessResolver"]
        FPE["FieldPolicyEnforcer"]
        DRS_I["DynamicRoleSource"]
    end
    subgraph MODS["modules/** и modules/verticals/**"]
        C1["Sales contributor"]
        C2["Tasks contributor"]
        C3["Vertical contributor"]
    end
    subgraph AC["modules/crm/Access · FlexCrm\\Modules\\Access\\ · flexcrm/mod-access"]
        CPS["CompiledPermissionCatalogSource"]
        DDRS["DatabaseDynamicRoleSource"]
        QASE["QueryableAssignmentScopeEvaluator"]
        RSR["WireResourceScopeResolver"]
        GUARD["PgTenantTransactionGuard"]
    end
    AZ["AzGuard SPI · ProvidesPermissions"]
    MC["ManifestCompiler (build-time)"]
    PG[("PG 19 acc_hex · access, org · FORCE RLS")]
    C1 --> PCC
    C2 --> PCC
    C3 --> PCC
    PCC --> MC
    MC --> CPS
    CPS --> AZ
    DDRS --> AZ
    AZ --> AR
    QASE --> GUARD
    RSR --> AR
    AR --> GUARD
    GUARD --> PG
    AR --> FPE
```

---

## ADR-N16: Семиконтурная формула доступа (`Tx0` в `AzGuard`, `Tx1` в PG 19 `FORCE RLS` + `access.verify_epoch_fence_v1`)

**Статус:** принято, заморожено

### 16.1. Контекст

- Канон `DECISIONS.md` §1 задаёт эффективный доступ как строгое пересечение 7 контуров:
  `Identity ∩ AccountTariff ∩ UserAppSeat ∩ OrgMembership ∩ SingleActiveRole ∩ ResourceACL ∩ FLS`.
- `S04` запрещает любой внешний I/O (Redis, Wire RPC, криптографические сетевые вызовы) внутри открытых транзакций БД.
- `S08` требует перед любым тенантным SQL проверить привязку тенанта (`public.tenant_binding`), установить транзакционные `SET LOCAL` GUC `flexcrm.*` и исполнять запросы под `ENABLE + FORCE ROW LEVEL SECURITY` с некоррелированным `(SELECT current_setting(...))` (`InitPlan`).
- `S07` требует PG 19, 33 фиксированные роли кластера (`ClusterRoleCatalog`) без `BYPASSRLS` у `runtime`/`worker` и закреплённый `search_path` без `public` у всех `SECURITY DEFINER`-функций.
- `S01` требует неблокирующих транзакционных блокировок (`NOWAIT`) и защиты от воспроизведения устаревших решений.

### 16.2. Решение

Контроль доступа разделён на две непересекающиеся по I/O фазы (`Tx0 -> Tx1 -> Tx0`):

1. **`Tx0`, строго вне транзакции БД.** `AzGuard` через `AccessResolver` вычисляет все 7 контуров. На этом этапе разрешены чтение из `RedisAclCache`, батчевые Wire-вызовы `entities.resolve_access_batch` (до 100 ссылок, убывающий бюджет `WireDeadlineBudget >= 201ms` у вызывающего, `>= 151ms` у получателя) и верификация Ed25519-подписи `EntitlementSnapshot v2`. Результатом является неизменяемый `AccessDecision` с вектором эпох `EpochVector` и монотонным дедлайном `Deadline` (`S03`).
2. **`Tx1`, одна короткая транзакция PG 19.** Внутри `PgTenantTransactionGuard::within()`:
   1. проверяется дедлайн `validUntil` (`S03`);
   2. сверяется `public.tenant_binding` по `account_id` (ровно 1 строка, иначе отказ с выбросом соединения);
   3. выставляются 7 транзакционных GUC `flexcrm.*` через `set_config(..., true)`;
   4. вызывается точный забор 4 эпох `access.verify_epoch_fence_v1(...)` с блокировкой строк `FOR SHARE NOWAIT`, проверкой точного равенства `actual = expected` (отказ при отсутствии строки или `NULL`) и проверкой сессии в `access.acc_active_role_sessions` по ключу `(account_id, session_id)`;
   5. выполняется бизнес-SQL под `ENABLE + FORCE RLS` с четырьмя покоммандовыми политиками (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) и `InitPlan`;
   6. `COMMIT`.
3. **Пост-транзакционная `Tx0`.** После коммита выполняются outbox-воркеры и внешние эффекты (`S05`, `S06`), а ответ проходит через `FieldPolicyEnforcer` (ADR-N19).

Владелец аккаунта/компании не обходит ни один из 7 контуров. В частности, ему обязательно требуется активное место `plan:base` в `access.acc_app_seat_assignments` (закрывает D-03).

### 16.3. Семь контуров: источники истины, проверка в `Tx0` и страховка в `Tx1`

| # | Контур | Источник истины | Проверка в `Tx0` | Страховка в `Tx1` | Код отказа (`DomainProblem`) |
|---|---|---|---|---|---|
| 1 | `Identity` | `flexcrm_control.identity`, подписанный токен | Доказательство личности, fail-closed (`S11`) | `flexcrm.actor_user_id` в RLS | `access.identity_unverified` (401) |
| 2 | `AccountTariff` | `EntitlementSnapshot v2` (Ed25519 + RFC 8785 JCS) | Подпись, слот `tariffSlot` права, фича `<domain>.<item>.enabled` | Версия `entitlementVersion` (и `pool_epoch` при изменении мест) | `access.feature_not_entitled` (403) |
| 3 | `UserAppSeat` | `access.acc_app_seat_assignments` + `custody_proof` | Персональное активное место в слоте, без обхода для владельца | `appSeatEpoch` в `verify_epoch_fence_v1` | `access.app_seat_required` (403) |
| 4 | `OrgMembership` | `org.memberships` (`status = 'active'`) | Членство в `activeCompanyId`, сбор `visible_company_ids` | `company_id = ANY(visible_company_ids)` + `userAccessEpoch` | `access.org_membership_missing` (403) |
| 5 | `SingleActiveRole` | `access.acc_active_role_sessions` `(account_id, session_id)` | Ровно одна активная роль в сессии аккаунта | Проверка `(account_id, session_id, user_id, role_id)` в `verify_epoch_fence_v1` | `access.active_role_required` (409) |
| 6 | `ResourceACL` | `access.role_assignments`, `org.org_units.path`, `EntityAuthority` | Право + один из 7 `scope_kind` | RLS по `org_scope_ltree`, `owner_id`, проектным/вороночным и ресурсным грантам | `access.resource_not_found` (404, `hidden` неотличим от `not_found`) |
| 7 | `FLS` | `access.role_field_policies` + дескрипторы модулей | Сборка `FieldPolicySet` для активной роли | `flsEpoch` в `verify_epoch_fence_v1`, исполнение в `FieldPolicyEnforcer` | `validation.unknown_field` / `access.field_read_only` |

```mermaid
flowchart TD
    REQ["Запрос REST / Wire / MCP"] --> I{"1 Identity"}
    I -- "нет" --> D401["401 access.identity_unverified"]
    I -- "да" --> T{"2 AccountTariff"}
    T -- "нет" --> D403a["403 access.feature_not_entitled"]
    T -- "да" --> S{"3 UserAppSeat · владелец тоже"}
    S -- "нет" --> D403b["403 access.app_seat_required"]
    S -- "да" --> M{"4 OrgMembership"}
    M -- "нет" --> D403c["403 access.org_membership_missing"]
    M -- "да" --> R{"5 SingleActiveRole"}
    R -- "нет" --> D409["409 access.active_role_required"]
    R -- "да" --> A{"6 ResourceACL"}
    A -- "нет" --> D404["404 access.resource_not_found"]
    A -- "да" --> F["7 FLS · FieldPolicySet"]
    F --> DEC["AccessDecision + EpochVector"]
    DEC --> TX1["Tx1 · tenant_binding · GUC · verify_epoch_fence_v1 · FORCE RLS"]
```

### 16.4. Конвейер `Tx0 -> Tx1 -> Tx0`

```mermaid
sequenceDiagram
    autonumber
    participant C as Клиент
    participant P as OperationPipeline
    participant AZ as AzGuard и AccessResolver
    participant RC as RedisAclCache
    participant W as Wire entities.resolve_access_batch
    participant PG as PG 19 acc_hex
    C->>P: POST операция
    Note over P,AZ: Tx0 без открытой БД-транзакции (S04)
    P->>AZ: resolve(AccessRequest, Deadline)
    AZ->>RC: роль, скоуп, FLS по ключу с эпохами
    AZ->>W: батч ACL до 100 ресурсов, бюджет >= 201ms
    AZ-->>P: AccessDecision и EpochVector
    Note over P,PG: Tx1
    P->>PG: BEGIN и проверка public.tenant_binding
    P->>PG: set_config для 7 GUC flexcrm.*, is_local = true
    P->>PG: access.verify_epoch_fence_v1 с FOR SHARE NOWAIT
    alt эпохи расходятся или строка эпохи отсутствует
        PG-->>P: SQLSTATE FX409 access.epoch_stale
        P->>PG: ROLLBACK
        P->>AZ: один повтор Tx0 с инвалидацией кеша
    else все 4 эпохи совпадают и сессия валидна
        P->>PG: бизнес-SQL под FORCE RLS
        P->>PG: COMMIT
    end
    Note over P: Tx0 после коммита, outbox и внешние эффекты (S05, S06)
    P-->>C: ответ после FieldPolicyEnforcer
```

### 16.5. Контракты PHP 8.6 (`FlexCrm\Sdk\Access`)

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

use FlexChassis\Kernel\Clock\Deadline;
use FlexCrm\Sdk\Entity\EntityRef;

enum AccessContour: string
{
    case Identity = 'identity';
    case AccountTariff = 'account_tariff';
    case UserAppSeat = 'user_app_seat';
    case OrgMembership = 'org_membership';
    case SingleActiveRole = 'single_active_role';
    case ResourceAcl = 'resource_acl';
    case FieldLevel = 'fls';
}

enum CompanyMode: string
{
    case Single = 'single';
    case Consolidated = 'consolidated';
}

final readonly class AccessRequest
{
    public function __construct(
        public SubjectRef $subject,
        public SessionId $session,
        public AccountId $accountId,
        public CompanyId $activeCompanyId,
        public PermissionKey $permission,
        public ?EntityRef $resource,
        public FieldChannel $channel,
    ) {}
}

final readonly class EpochVector
{
    /**
     * Четыре транзакционные эпохи БД (accountRoleEpoch, userAccessEpoch, appSeatEpoch, flsEpoch)
     * проверяются точным забором access.verify_epoch_fence_v1 в Tx1.
     * permissionCatalogHash и entitlementVersion валидируются в Tx0 и входят в ключи RedisAclCache.
     */
    public function __construct(
        public string $permissionCatalogHash, // sha256(JCS(catalog)), RFC 8785 (S02)
        public int $accountRoleEpoch,         // scope_kind = 'account'
        public int $userAccessEpoch,          // scope_kind = 'user'
        public int $appSeatEpoch,             // scope_kind = 'seat'
        public int $entitlementVersion,       // версия EntitlementSnapshot v2
        public int $flsEpoch,                 // scope_kind = 'fls'
    ) {}

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->permissionCatalogHash === $other->permissionCatalogHash
            && $this->accountRoleEpoch === $other->accountRoleEpoch
            && $this->userAccessEpoch === $other->userAccessEpoch
            && $this->appSeatEpoch === $other->appSeatEpoch
            && $this->entitlementVersion === $other->entitlementVersion
            && $this->flsEpoch === $other->flsEpoch;
    }
}

final readonly class AccessDecision
{
    /**
     * @param list<CompanyId> $visibleCompanyIds
     * @param list<LtreePath> $orgScope
     */
    public function __construct(
        public SubjectRef $subject,
        public SessionId $session,
        public AccountId $accountId,
        public CompanyId $activeCompanyId,
        public CompanyMode $companyMode,
        public array $visibleCompanyIds,
        public RoleId $activeRoleId,
        public array $orgScope,
        public PermissionSet $permissions,
        public FieldPolicySet $fieldPolicies,
        public EpochVector $epochs,
        public Deadline $validUntil,
    ) {}
}

interface AccessResolver
{
    /**
     * Tx0: все 7 контуров. Открытая БД-транзакция при вызове запрещена (S04).
     * При отказе выбрасывает DomainProblem (fail-closed, S11).
     */
    #[\NoDiscard]
    public function resolve(AccessRequest $request, Deadline $deadline): AccessDecision;
}

interface TenantTransactionGuard
{
    /**
     * Tx1: tenant_binding -> GUC -> access.verify_epoch_fence_v1 -> $work под FORCE RLS.
     *
     * @template T
     * @param \Closure(TenantConnection): T $work
     * @return T
     */
    #[\NoDiscard]
    public function within(AccessDecision $decision, \Closure $work): mixed;
}
```

Реализация в модуле `Access` — `FlexCrm\Modules\Access\Infrastructure\Persistence\PgTenantTransactionGuard`:

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use FlexCrm\Sdk\Access\AccessDecision;
use FlexCrm\Sdk\Access\TenantTransactionGuard;

final readonly class PgTenantTransactionGuard implements TenantTransactionGuard
{
    #[\NoDiscard]
    public function within(AccessDecision $decision, \Closure $work): mixed
    {
        $decision->validUntil->assertNotExpired(); // S03

        return $this->db->transaction(function (TenantConnection $c) use ($decision, $work): mixed {
            $c->assertTenantBinding($decision->accountId);             // fail-closed, иначе соединение закрывается
            $c->select(self::SQL_SET_GUC, $this->gucBindings($decision)); // 7 × set_config(..., true)
            $c->select(self::SQL_FENCE, $this->fenceBindings($decision)); // FX409 -> access.epoch_stale
            return $work($c);
        });
    }
}
```

### 16.6. SQL-предикаты и точный забор 4 эпох

**Шаг 1 `Tx1`: проверка привязки тенанта**

```sql
SELECT 1
  FROM public.tenant_binding
 WHERE account_id = $1::uuid; -- ровно 1 строка, иначе access.tenant_binding_mismatch
```

**Шаг 2 `Tx1`: транзакционные GUC `flexcrm.*` (сессионный `SET` и сессионные advisory-блокировки запрещены, `S09`, PgBouncer `transaction` mode)**

```sql
SELECT set_config('flexcrm.account_id',          $1, true),
       set_config('flexcrm.active_company_id',   $2, true),
       set_config('flexcrm.company_mode',        $3, true),
       set_config('flexcrm.visible_company_ids', $4, true), -- '{uuid,uuid}'
       set_config('flexcrm.actor_user_id',       $5, true),
       set_config('flexcrm.active_role_id',      $6, true),
       set_config('flexcrm.org_scope_ltree',     $7, true); -- '{1.4.9,1.7}'
```

**Шаг 3 `Tx1`: таблица эпох и точный забор 4 эпох `access.verify_epoch_fence_v1`**

Забор проверяет строго 4 эпохи (`account`, `user`, `seat`, `fls`) по точному равенству `actual = expected`. Отсутствие любой из 4 строк (`NOT FOUND`), `NULL` в ожидаемом или фактическом значении либо несовпадение активной роли в `access.acc_active_role_sessions` по ключу `(account_id, session_id)` немедленно приводят к отказу `FX409` (`access.epoch_stale`). Закреплённый `search_path` исключает `public` (`S07`).

```sql
CREATE TABLE access.acc_epoch_state (
    scope_kind text   NOT NULL CHECK (scope_kind IN ('account', 'user', 'seat', 'fls')),
    scope_id   uuid   NOT NULL,
    epoch      bigint NOT NULL DEFAULT 1,
    PRIMARY KEY (scope_kind, scope_id)
);

CREATE FUNCTION access.verify_epoch_fence_v1(
    p_account_id        uuid,
    p_user_id           uuid,
    p_session_id        uuid,
    p_active_role_id    uuid,
    p_account_role_ep   bigint,
    p_user_access_ep    bigint,
    p_app_seat_ep       bigint,
    p_fls_ep            bigint
) RETURNS void
LANGUAGE plpgsql
VOLATILE
SECURITY DEFINER
SET search_path = pg_catalog, access, org, pg_temp
AS $$
DECLARE
    v_account_role_ep bigint;
    v_user_access_ep  bigint;
    v_app_seat_ep     bigint;
    v_fls_ep          bigint;
    v_session_ok      boolean;
BEGIN
    IF p_account_id IS NULL
       OR p_account_id IS DISTINCT FROM (SELECT current_setting('flexcrm.account_id', true))::uuid THEN
        RAISE EXCEPTION USING ERRCODE = 'FX403', MESSAGE = 'access.tenant_binding_mismatch';
    END IF;

    -- Детерминированный порядок захвата FOR SHARE NOWAIT исключает взаимоблокировки:
    -- параллельный отзыв (UPDATE ... epoch = epoch + 1) дождётся окончания активного Tx1,
    -- а новый Tx1 при уже идущем отзыве сразу отклоняется с retryable FX409 (S01).
    SELECT s.epoch INTO v_account_role_ep
      FROM access.acc_epoch_state s
     WHERE s.scope_kind = 'account' AND s.scope_id = p_account_id
       FOR SHARE NOWAIT;
    IF NOT FOUND OR (v_account_role_ep = p_account_role_ep) IS NOT TRUE THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.epoch_stale';
    END IF;

    SELECT s.epoch INTO v_user_access_ep
      FROM access.acc_epoch_state s
     WHERE s.scope_kind = 'user' AND s.scope_id = p_user_id
       FOR SHARE NOWAIT;
    IF NOT FOUND OR (v_user_access_ep = p_user_access_ep) IS NOT TRUE THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.epoch_stale';
    END IF;

    SELECT s.epoch INTO v_app_seat_ep
      FROM access.acc_epoch_state s
     WHERE s.scope_kind = 'seat' AND s.scope_id = p_user_id
       FOR SHARE NOWAIT;
    IF NOT FOUND OR (v_app_seat_ep = p_app_seat_ep) IS NOT TRUE THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.epoch_stale';
    END IF;

    SELECT s.epoch INTO v_fls_ep
      FROM access.acc_epoch_state s
     WHERE s.scope_kind = 'fls' AND s.scope_id = p_account_id
       FOR SHARE NOWAIT;
    IF NOT FOUND OR (v_fls_ep = p_fls_ep) IS NOT TRUE THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.epoch_stale';
    END IF;

    SELECT EXISTS (
        SELECT 1
          FROM access.acc_active_role_sessions ars
         WHERE ars.account_id = p_account_id
           AND ars.session_id = p_session_id
           AND ars.user_id    = p_user_id
           AND ars.role_id    = p_active_role_id
    ) INTO v_session_ok;

    IF v_session_ok IS NOT TRUE THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.epoch_stale';
    END IF;
END
$$;

REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1(uuid, uuid, uuid, uuid, bigint, bigint, bigint, bigint)
    TO crm_core_runtime, crm_core_worker;
```

Почему используется именно `IF NOT FOUND OR (v_actual = p_expected) IS NOT TRUE` вместо `IS DISTINCT FROM`:
- В SQL выражение `NULL IS DISTINCT FROM NULL` возвращает `false`, что при случайном `NULL` в аргументе пропустило бы забор.
- Проверка `(v_actual = p_expected) IS NOT TRUE` в сочетании с `NOT FOUND` требует строгой инициализации всех 4 строк эпох в `access.acc_epoch_state` и их точного ненулевого равенства; отсутствие строки всегда даёт отказ `FX409`.

**Шаг 4 `Tx1`: эталонная RLS-таблица (`sales.deals`), генерируемая `RlsPolicyBuilder`**

```sql
ALTER TABLE sales.deals ENABLE ROW LEVEL SECURITY;
ALTER TABLE sales.deals FORCE  ROW LEVEL SECURITY;

CREATE POLICY deals_select ON sales.deals AS PERMISSIVE FOR SELECT
TO crm_core_runtime, crm_core_worker
USING (
    company_id = ANY ((SELECT current_setting('flexcrm.visible_company_ids', true))::uuid[])
    AND (
        org_path <@ (SELECT current_setting('flexcrm.org_scope_ltree', true))::ltree[]
        OR owner_id = (SELECT current_setting('flexcrm.actor_user_id', true))::uuid
        OR EXISTS (
            SELECT 1
              FROM access.role_assignments ra
             WHERE ra.account_id = (SELECT current_setting('flexcrm.account_id', true))::uuid
               AND ra.user_id    = (SELECT current_setting('flexcrm.actor_user_id', true))::uuid
               AND ra.role_id    = (SELECT current_setting('flexcrm.active_role_id', true))::uuid
               AND ra.revoked_at IS NULL
               AND (ra.valid_until IS NULL OR ra.valid_until > now())
               AND (
                   ra.scope_kind = 'account'
                   OR (ra.scope_kind = 'company'  AND ra.company_id  = deals.company_id)
                   OR (ra.scope_kind = 'project'  AND ra.project_id  = deals.project_id)
                   OR (ra.scope_kind = 'pipeline' AND ra.pipeline_id = deals.pipeline_id)
                   OR (ra.scope_kind = 'resource' AND ra.resource_type = 'sales.deal' AND ra.resource_id = deals.id)
               )
        )
    )
);

CREATE POLICY deals_insert ON sales.deals AS PERMISSIVE FOR INSERT
TO crm_core_runtime, crm_core_worker
WITH CHECK (
    company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid
    AND org_path <@ (SELECT current_setting('flexcrm.org_scope_ltree', true))::ltree[]
);

CREATE POLICY deals_update ON sales.deals AS PERMISSIVE FOR UPDATE
TO crm_core_runtime, crm_core_worker
USING (
    company_id = ANY ((SELECT current_setting('flexcrm.visible_company_ids', true))::uuid[])
    AND org_path <@ (SELECT current_setting('flexcrm.org_scope_ltree', true))::ltree[]
)
WITH CHECK (
    company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid
    AND org_path <@ (SELECT current_setting('flexcrm.org_scope_ltree', true))::ltree[]
);

CREATE POLICY deals_delete ON sales.deals AS PERMISSIVE FOR DELETE
TO crm_core_runtime, crm_core_worker
USING (
    company_id = (SELECT current_setting('flexcrm.active_company_id', true))::uuid
    AND org_path <@ (SELECT current_setting('flexcrm.org_scope_ltree', true))::ltree[]
);
```

Политики полностью закрываются при сбое: если GUC не выставлены, `current_setting(..., true)` возвращает `NULL`, сравнения `= ANY(NULL)`, `<@ NULL` и `= NULL` дают `NULL` (ложно в `USING`/`WITH CHECK`), и таблица возвращает 0 строк. Примечание по `owner_id` и скоупам `account`/`company`/`project`/`pipeline`: прикладной `QueryableAssignmentScopeEvaluator` и `deals_select` должны активировать ветку `own` только тогда, когда в активной роли действительно выдано право со скоупом `'own'` (или сужать выборку в `QuerySpec`), чтобы не расширять доступ для ролей, не имеющих права на чужие или даже собственные записи без назначения.

### 16.7. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Резолвить права внутри БД-транзакции | Нарушает `S04`: Wire RPC и Redis выполнялись бы под открытыми блокировками БД, увеличивая хвостовую латентность и удержание пула соединений |
| Только прикладные проверки без RLS | Любая ошибка в одном Query ведёт к межкадровой/межтенантной утечке; нарушает `S08` |
| Только RLS без `Tx0` | PostgreSQL не проверяет Ed25519-снапшот тарифа, персональные `AppSeat`, внешнюю личность и FLS; ломается анти-оракул ошибок |
| `CREATE POLICY ... FOR ALL`, голые `RESTRICTIVE`, прямой `current_setting` | Запрещено CF-08 и `DECISIONS.md` §1: теряется `WITH CHECK`, политика вычисляется построчно вместо `InitPlan` |
| Персональная PG-роль на пользователя и `SET ROLE` | Канон: 33 фиксированные роли (`S07`); несовместимо с PgBouncer в режиме `transaction` |
| Кеш решений по TTL без забора эпох | Создаёт окно рассинхронизации после отзыва и нарушает линеаризуемость отзыва |
| Сессионный `SET` или `pg_advisory_lock` | Запрещено `S09`: утекает между клиентскими сессиями пула соединений |
| `IS DISTINCT FROM` без проверки `NOT FOUND` в заборе эпох | При пропущенной строке или случайном `NULL` забор не гарантирует строгое равенство `actual = expected` |
| Внешний PDP (OpenFGA/SpiceDB) на горячем пути | Излишний сетевой хоп и усложнение контура; точка расширения сохраняется через источники `AzGuard` |
| `BYPASSRLS` у `runtime` и `worker` | Прямо запрещено `DECISIONS.md` §1 |

### 16.8. Последствия

- **Линеаризуемый отзыв:** после коммита отзыва роли, членства, места или FLS ни один `Tx1` со старым `EpochVector` не сможет закоммититься.
- **Эшелонированная защита:** даже при ошибке в прикладном слое PG 19 `FORCE RLS` не выпустит строку за пределы `visible_company_ids` и скоупа.
- **Контролируемый повтор:** при гонке `FX409` конвейер выполняет один повтор `Tx0` со сбросом кеша.
- **Обязательность инициализации эпох:** при создании аккаунта, пользователя или роли строки 4 эпох в `access.acc_epoch_state` инициализируются атомарно в той же транзакции создания, иначе `verify_epoch_fence_v1` заблокирует доступ (fail-closed).

### 16.9. Критерии верификации

| ID | Проверка | Порог |
|---|---|---|
| V16-1 | `SevenContourMatrixTest`: 2^7 комбинаций контуров | Доступ только при истинности всех 7 контуров; каждый ложный контур возвращает канонический код отказа |
| V16-2 | Каталог PG: `SELECT ... FROM pg_class WHERE relkind IN ('r','p') AND (NOT relrowsecurity OR NOT relforcerowsecurity)` по тенантным схемам | 0 строк |
| V16-3 | `SELECT polrelid::regclass FROM pg_policy WHERE polcmd = '*'` | 0 строк; строго 4 политики (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) на таблицу |
| V16-4 | `EXPLAIN (FORMAT JSON)` для эталонных запросов | `current_setting` присутствует только в узлах `InitPlan` |
| V16-5 | `EpochFenceRaceTest`: два соединения, барьер, отзыв против `Tx1` | После коммита отзыва 0 коммитов со старым вектором; при отсутствующей строке эпохи — 100% отказ `FX409` |
| V16-6 | Коллектор `S04`: при вызовах Wire, Redis и HTTP `inTransaction() === false` | 0 нарушений |
| V16-7 | `OwnerWithoutSeatIsDeniedTest` | 403 `access.app_seat_required` |
| V16-8 | `SELECT rolname FROM pg_roles WHERE rolbypassrls AND rolname ~ '_(runtime|worker)$'` | 0 строк |
| V16-9 | Подмена `public.tenant_binding` | `access.tenant_binding_mismatch`, соединение закрыто, запись в аудите |
| V16-10 | Запрос без выставленных GUC | 0 строк из каждой RLS-таблицы (fail-closed) |

---

## ADR-N17: `PermissionCatalogContributor` поверх `AzGuard\Contracts\Sources\ProvidesPermissions` вместо монолитного `SystemRoleCatalogDefinition`

**Статус:** принято, заморожено

### 17.1. Контекст

- D-01: монолит `SystemRoleCatalogDefinition` в модуле доступа вынуждает каждый модуль и вертикаль модифицировать код `Access`, что нарушает запрет зависимости `Core Module -> Vertical` (`DECISIONS.md` §1) и владение по манифестам (`S15`).
- D-02: строковые литералы `'company_owner'` и `'company_admin'` разнесены по доменам, привязывая семантику владения к строке, а не к декларации.
- Отсутствует статическая валидация коллизий ключей прав, допустимых `allowedScopes`, циклов зависимостей и N−1 совместимости (`S13`).

### 17.2. Решение

1. **Контракт SDK (`AccessContracts.php`).** В `packages/sdk` (`FlexCrm\Sdk\Access`) закреплён без-I/O контракт `PermissionCatalogContributor` (вместе с `PermissionDefinition`, `RolePresetGrant` и `FieldAccessMode`). Каждый модуль и вертикаль регистрирует свой контрибьютор в `ModuleManifest`, не касаясь кода `modules/crm/Access`.
2. **AOT-компиляция в `ManifestCompiler` (ADR-N02).** На этапе сборки `PermissionCatalogCompilationPass` собирает всех `PermissionCatalogContributor` (и привязанных к ним `FieldPolicyContributor`), выполняет проверки C1–C10, вычисляет детерминированный `permission_catalog_hash = sha256(JCS(catalog))` (`S02`), пишет результат в `bootstrap/cache/flex_manifest.php` (OPcache) и генерирует `architecture/manifests/permissions.json`.
3. **Адаптер к `AzGuard`.** В `modules/crm/Access` класс `FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource` реализует реальный вендорный SPI `\AzGuard\Contracts\Sources\ProvidesPermissions` поверх скомпилированного каталога. Пакет `.private-vendor/*` сохраняет чистое open-core ядро без продуктовых зависимостей `FlexCrm\*`.
4. **Декларативное владение вместо строковых литералов.** Системные шаблоны ролей описываются дескриптором `RoleTemplateDescriptor` (связанным с `RolePresetGrant::$systemRoleTemplateSlug` из контрибьюторов). Семантика владельца определяется булевым флагом `holdsOwnership = true` и системной возможностью `access.ownership.hold` (`isSystemCapability: true`), а не проверкой строки `'company_owner'`.
5. **Идемпотентная синхронизация и окно N−1.** На деплое каталог синхронизируется с `access.permission_catalog`; удалённые ключи переводятся в состояние `orphaned` и остаются инертными до окончания окна N−1 (`S13`).

```mermaid
classDiagram
    class PermissionCatalogContributor {
        <<interface>>
        +contributorId() string
        +permissions() PermissionDefinition[]
        +rolePresetGrants() RolePresetGrant[]
    }
    class PermissionDefinition {
        +string key
        +string title
        +string tariffSlot
        +bool requiresAppSeat
        +bool isSystemCapability
        +string[] allowedScopes
    }
    class RolePresetGrant {
        +string systemRoleTemplateSlug
        +string[] permissions
        +string defaultScope
    }
    class FieldPolicyContributor {
        <<interface>>
        +contributorId() string
        +fieldPolicies() FieldPolicyDescriptor[]
    }
    class PermissionCatalogCompilationPass {
        +compile(contributors) CompiledPermissionCatalog
    }
    class CompiledPermissionCatalog {
        +string hash
        +has(key) bool
        +template(slug) RoleTemplateDescriptor
    }
    class CompiledPermissionCatalogSource {
        AzGuard ProvidesPermissions
    }
    class ProvidesPermissions {
        <<interface>>
        AzGuard Contracts Sources
    }
    PermissionCatalogContributor --> PermissionDefinition
    PermissionCatalogContributor --> RolePresetGrant
    PermissionCatalogCompilationPass --> PermissionCatalogContributor
    PermissionCatalogCompilationPass --> FieldPolicyContributor
    PermissionCatalogCompilationPass --> CompiledPermissionCatalog
    CompiledPermissionCatalogSource --> CompiledPermissionCatalog
    CompiledPermissionCatalogSource ..|> ProvidesPermissions
```

### 17.3. Канонические контракты PHP 8.6 (`packages/sdk/src/Access/AccessContracts.php` и расширения SDK)

Контракты в `plan-new/examples/sdk/Access/AccessContracts.php` являются канонической основой:

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

enum FieldAccessMode: string
{
    case ReadWrite = 'read_write';
    case ReadOnly = 'read_only';
    case Masked = 'masked';
    case Hidden = 'hidden';
}

final readonly class PermissionDefinition
{
    private const string PATTERN = '/^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}$/';

    /**
     * @param string $key Канонический 3-сегментный ключ `<domain>.<resource>.<action>` (напр. `sales.deal.move_stage`)
     * @param list<string> $allowedScopes Поддерживаемые скоупы (`account`, `company`, `department_subtree`, `project`, `pipeline`, `resource`, `own`)
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $tariffSlot = 'plan:base',
        public bool $requiresAppSeat = false,
        public bool $isSystemCapability = false,
        public array $allowedScopes = ['company', 'department_subtree', 'own'],
    ) {
        if (preg_match(self::PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Invalid permission key '{$key}'. Expected <domain>.<resource>.<action>.");
        }
    }
}

final readonly class RolePresetGrant
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $systemRoleTemplateSlug, // напр. `company_admin`, `sales_manager`, `chief_accountant`
        public array $permissions,
        public string $defaultScope = 'company',
    ) {}
}

/**
 * Расширяемый контрибьютор прав модуля/вертикали, заменяющий монолитный SystemRoleCatalogDefinition.
 * Адаптируется в `modules/crm/Access` к `AzGuard\Contracts\Sources\ProvidesPermissions`.
 */
interface PermissionCatalogContributor
{
    public function contributorId(): string;

    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array;

    /**
     * Дефолтные права для шаблонов ролей при создании нового аккаунта без хардкода вертикалей внутри Access.
     *
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array;
}
```

Дополнительные дескрипторы шаблонной политики и метаданных в `FlexCrm\Sdk\Access`:

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

enum ScopeKind: string
{
    case Account = 'account';
    case Company = 'company';
    case DepartmentSubtree = 'department_subtree';
    case Project = 'project';
    case Pipeline = 'pipeline';
    case Resource = 'resource';
    case Own = 'own';
}

enum RiskLevel: string
{
    case Low = 'low';
    case Elevated = 'elevated';
    case Critical = 'critical'; // для AI требует ConfirmationGate (ADR-N31)
}

final readonly class RoleTemplateDescriptor
{
    public function __construct(
        public string $slug,
        public string $title,
        public bool $holdsOwnership = false,
        public bool $editable = false,
        public bool $cloneable = true,
    ) {}
}
```

Пример контрибьютора модуля (`modules/crm/Sales/src/Infrastructure/Access/SalesPermissionCatalog.php`):

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

final readonly class SalesPermissionCatalog implements PermissionCatalogContributor
{
    public function contributorId(): string
    {
        return 'sales';
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'sales.deal.read',
                title: 'sales.perm.deal_read',
                tariffSlot: 'plan:base',
                requiresAppSeat: false,
                allowedScopes: ['account', 'company', 'department_subtree', 'pipeline', 'resource', 'own'],
            ),
            new PermissionDefinition(
                key: 'sales.deal.move_stage',
                title: 'sales.perm.deal_move_stage',
                tariffSlot: 'plan:base',
                requiresAppSeat: false,
                allowedScopes: ['company', 'department_subtree', 'pipeline', 'resource', 'own'],
            ),
            new PermissionDefinition(
                key: 'sales.deal.export',
                title: 'sales.perm.deal_export',
                tariffSlot: 'plan:base',
                requiresAppSeat: false,
                isSystemCapability: false,
                allowedScopes: ['account', 'company', 'department_subtree'],
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant(
                systemRoleTemplateSlug: 'sales_manager',
                permissions: ['sales.deal.read', 'sales.deal.move_stage'],
                defaultScope: 'department_subtree',
            ),
        ];
    }
}
```

Хостовый адаптер (`modules/crm/Access/src/Infrastructure/AzGuard/CompiledPermissionCatalogSource.php`):

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Sources\ProvidesPermissions;

final readonly class CompiledPermissionCatalogSource implements ProvidesPermissions
{
    public function __construct(private CompiledPermissionCatalog $catalog) {}

    // Методы ProvidesPermissions реализуются строго по контрактам вендорного SPI
    // из `.private-vendor/azguard` без I/O: данные читаются только из AOT-каталога $this->catalog.
}
```

### 17.4. Проверки на этапе компиляции (`PermissionCatalogCompilationPass`)

| ID | Правило | Код сбоя сборки |
|---|---|---|
| C1 | Ключ права уникален во всём скомпилированном каталоге; `contributorId()` уникален | `catalog.duplicate_permission_key` |
| C2 | Первый сегмент ключа (`<domain>`) принадлежит доменам модуля-владельца согласно `architecture/manifests` (`S15`) | `catalog.foreign_domain_permission` |
| C3 | Каждый элемент `allowedScopes` и `RolePresetGrant::$defaultScope` входит в канонические 7 скоупов (`account`, `company`, `department_subtree`, `project`, `pipeline`, `resource`, `own`), а `defaultScope` разрешён для каждого права в гранте | `catalog.invalid_scope_kind` |
| C4 | Все права внутри `RolePresetGrant::$permissions` зарегистрированы в каталоге | `catalog.unknown_permission_in_template` |
| C5 | `tariffSlot` соответствует `^(plan\|app\|addon\|pack):[a-z][a-z0-9_]*$` (CF-12) | `catalog.invalid_slot` |
| C6 | Удалённый или переименованный ключ относительно утверждённого N−1 `permissions.json` имеет карту миграции / алиас (`S13`) | `catalog.n1_break` |
| C7 | Во всём каталоге ровно один шаблон роли с `holdsOwnership = true`, право `access.ownership.hold` имеет `isSystemCapability = true` и не выдаётся в пользовательских ролях без права владения | `catalog.ownership_template_invalid` |
| C8 | Контрибьюторы core-модулей не ссылаются на права и пресеты вертикалей | `catalog.core_to_vertical_reference` |
| C9 | Пути полей FLS ссылаются на поля, зарегистрированные в `EntityTypeRegistry` (ADR-N11) | `catalog.unknown_field_path` |
| C10 | Каждый `#[Operation(permission: ...)]` на `*Action`/`*Query` ссылается на существующий ключ каталога | `catalog.operation_permission_missing` |

Статические правила: PHPStan-правило `NoSystemRoleLiteralRule` запрещает литералы `'company_owner'` и `'company_admin'` во всей кодовой базе, кроме `modules/crm/Access/src/Infrastructure/Catalog/Legacy/N1RoleKeyMap.php` на период окна N−1. Класс `SystemRoleCatalogDefinition` запрещён в `tools/bin/naming-lint` и Deptrac.

### 17.5. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Разбить монолит на include-массивы внутри `Access` | Владение остаётся в `Access`, вертикали по-прежнему правят ядро, отсутствует контроль C2 (`S15`) |
| Каталог прав только в БД в рантайме | Невозможна AOT-проверка на этапе сборки, возникает дрейф между клетками |
| Выводить каталог только из атрибутов `#[Operation]` | Атрибуты не описывают шаблоны пресетов, допустимые 7 скоупов и `tariffSlot`; они проверяются правилом C10 |
| Править вендорный `AzGuard` под бизнес-термины FlexCRM | Нарушает open-core чистоту `.private-vendor/*` |
| Выделенный микросервис каталога прав | Лишний сетевой хоп в `Tx0` ради статической декларации; противоречит AOT-компиляции ADR-N02 |

### 17.6. Критерии верификации

| ID | Проверка | Порог |
|---|---|---|
| V17-1 | Негативные фикстуры на каждое правило C1–C10 | Каждая сборка падает с соответствующим кодом `catalog.*` |
| V17-2 | `PermissionCatalogDeterminismTest`: перестановка порядка контрибьюторов | `permission_catalog_hash` идентичен (RFC 8785) |
| V17-3 | AST-поиск `SystemRoleCatalogDefinition` и строковых литералов системных ролей | 0 совпадений вне `N1RoleKeyMap.php` |
| V17-4 | Контрактный тест `CompiledPermissionCatalogSource` против SPI `AzGuard` | 100% соответствие каталогу |
| V17-5 | Сравнение `architecture/manifests/permissions.json` с эталоном N−1 в шаге `gate` (`S13`) | 0 неописанных удалений |

---

## ADR-N18: Пользовательские динамические роли (`DatabaseDynamicRoleSource`), все 7 скоупов на орг-дереве и ресурсах, `|active_roles| = 1` и `anti-lockout` с `org.memberships`

**Статус:** принято, заморожено

### 18.1. Контекст

- Канон требует пользовательских ролей с привязкой к узлам оргструктуры (`ltree` компании/филиалы/отделы), проектам, воронкам, конкретным ресурсам и записям владельца, переключением единственной активной роли в сессии и защитой последнего владельца при конкурентных запросах.
- Устраняются: хардкод ролей (D-02), слияние прав нескольких ролей (G-03) и возможность одновременного отзыва/исключения последнего владельца (G-04).
- Соседние клетки читают оргдерево через узкую кластерную роль PG `org_tree_reader` (`DECISIONS.md` §1).

### 18.2. Решение

1. **Полная матрица 7 скоупов (`ScopeKind`).** Таблица `access.role_assignments` поддерживает все 7 канонических скоупов из `AccessContracts.php`:
   - `'account'` — действие на весь аккаунт (в пределах разрешённых `visible_company_ids`);
   - `'company'` — привязка к конкретной компании (`company_id`);
   - `'department_subtree'` — узел оргструктуры `org.org_units` и его поддерево (`path ltree`);
   - `'project'` — конкретное проектное пространство (`project_id`);
   - `'pipeline'` — конкретная воронка продаж/процессов (`pipeline_id`);
   - `'resource'` — точечный грант на конкретную сущность (`resource_type`, `resource_id`);
   - `'own'` — только записи, принадлежащие субъекту (`owner_id = actor_user_id`).
2. **Сессионный ключ `(account_id, session_id)` в `access.acc_active_role_sessions`.** Первичный ключ `(account_id, session_id)` гарантирует инвариант `|active_roles| = 1` в каждом аккаунте сессии. Объединения прав нескольких ролей не существует. Переключение роли выполняется только явным `SwitchActiveRoleAction` без `#[ExposeMcp]`: AI-агент не может переключить себе роль.
3. **`DatabaseDynamicRoleSource`, `QueryableAssignmentScopeEvaluator` и `WireResourceScopeResolver`.**
   - `DatabaseDynamicRoleSource` реализует источник ролей `AzGuard`, читая активную роль сессии, её права и назначения из кеша `RedisAclCache` (ключи включают `{acl:<accountId>}` и эпохи `accountRoleEpoch`/`userAccessEpoch`).
   - `QueryableAssignmentScopeEvaluator` компилирует все 7 скоупов активной роли в `ScopePredicate` для прикладных `*Query` (семантически эквивалентный RLS) и строку GUC `flexcrm.org_scope_ltree`.
   - `WireResourceScopeResolver` разрешает `org_path` и ресурсные/проектные/вороночные гранты для `EntityRef` (локально или через Wire `entities.resolve_access_batch`, до 100 ссылок, `hidden ≡ not_found`).
4. **Защита от эскалации привилегий.** Выдающий/редактирующий назначение обязан иметь право `access.role.assign`, все права назначаемой роли в своей активной роли и не более широкий скоуп, чем его собственный.
5. **Anti-lockout (инвариант `I-OWN`) с проверкой `org.memberships`.** Инвариант защищается неблокирующей транзакционной блокировкой guard-строки `access.company_access_guard` (`FOR UPDATE NOWAIT`, `S01`, `S09`) и страховочным `CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED` с `SET search_path = pg_catalog, access, org, pg_temp` (без `public`).

```mermaid
erDiagram
    ORG_UNITS ||--o{ ORG_UNITS : "parent"
    ORG_UNITS ||--o{ ROLE_ASSIGNMENTS : "department_subtree"
    ORG_MEMBERSHIPS ||--o{ ROLE_ASSIGNMENTS : "active member required"
    ROLES ||--o{ ROLE_PERMISSIONS : "grants"
    ROLES ||--o{ ROLE_ASSIGNMENTS : "assigned"
    ROLES ||--o{ ROLE_FIELD_POLICIES : "fls"
    ROLES ||--o{ ACC_ACTIVE_ROLE_SESSIONS : "active in"
    COMPANY_ACCESS_GUARD ||--o{ ROLE_ASSIGNMENTS : "serializes ownership"
    ORG_UNITS {
        uuid id PK
        uuid account_id
        uuid company_id
        uuid parent_id FK
        text kind "company branch department"
        ltree path UK
    }
    ORG_MEMBERSHIPS {
        uuid account_id PK
        uuid company_id PK
        uuid user_id PK
        text status "active suspended removed"
    }
    ROLES {
        uuid id PK
        uuid account_id
        uuid company_id
        text kind "system custom"
        text template_key
        bool holds_ownership
        bigint version
        timestamptz archived_at
    }
    ROLE_PERMISSIONS {
        uuid role_id PK
        text permission_key PK
    }
    ROLE_ASSIGNMENTS {
        uuid id PK
        uuid account_id
        uuid company_id
        uuid user_id
        uuid role_id FK
        text scope_kind "account company department_subtree project pipeline resource own"
        ltree org_path
        uuid project_id
        uuid pipeline_id
        text resource_type
        uuid resource_id
        timestamptz valid_until
        timestamptz revoked_at
    }
    ACC_ACTIVE_ROLE_SESSIONS {
        uuid account_id PK
        uuid session_id PK
        uuid user_id
        uuid company_id
        uuid role_id FK
        bigint session_epoch
    }
    COMPANY_ACCESS_GUARD {
        uuid account_id PK
        uuid company_id PK
        bigint guard_epoch
    }
    ROLE_FIELD_POLICIES {
        uuid role_id PK
        text entity_type PK
        text field_path PK
    }
```

### 18.3. DDL (схемы `org` и `access`, Golden Template `ltree`)

```sql
CREATE EXTENSION IF NOT EXISTS ltree; -- в Golden Template, не runtime DDL

CREATE TABLE org.org_units (
    id         uuid PRIMARY KEY,
    account_id uuid NOT NULL,
    company_id uuid NOT NULL,
    parent_id  uuid REFERENCES org.org_units(id),
    kind       text NOT NULL CHECK (kind IN ('company', 'branch', 'department')),
    path       ltree NOT NULL,
    UNIQUE (company_id, path)
);
CREATE INDEX org_units_path_gist ON org.org_units USING gist (path);

CREATE TABLE org.memberships (
    account_id uuid NOT NULL,
    company_id uuid NOT NULL,
    user_id    uuid NOT NULL,
    status     text NOT NULL CHECK (status IN ('active', 'suspended', 'removed')),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, company_id, user_id)
);

CREATE TABLE access.roles (
    id              uuid PRIMARY KEY,
    account_id      uuid NOT NULL,
    company_id      uuid NOT NULL,
    kind            text NOT NULL CHECK (kind IN ('system', 'custom')),
    template_key    text NULL,
    name            text NOT NULL,
    holds_ownership boolean NOT NULL DEFAULT false,
    version         bigint  NOT NULL DEFAULT 1,
    archived_at     timestamptz NULL,
    CHECK (kind = 'system' OR (holds_ownership = false AND template_key IS NULL)),
    CHECK (kind = 'custom' OR template_key IS NOT NULL)
);

CREATE TABLE access.role_permissions (
    role_id        uuid NOT NULL REFERENCES access.roles(id) ON DELETE CASCADE,
    permission_key text NOT NULL,
    PRIMARY KEY (role_id, permission_key)
);

CREATE TABLE access.role_assignments (
    id                  uuid PRIMARY KEY,
    account_id          uuid NOT NULL,
    company_id          uuid NOT NULL,
    user_id             uuid NOT NULL,
    role_id             uuid NOT NULL REFERENCES access.roles(id),
    scope_kind          text NOT NULL CHECK (scope_kind IN (
        'account',
        'company',
        'department_subtree',
        'project',
        'pipeline',
        'resource',
        'own'
    )),
    org_unit_id         uuid NULL REFERENCES org.org_units(id),
    org_path            ltree NULL,
    include_descendants boolean NOT NULL DEFAULT true,
    project_id          uuid NULL,
    pipeline_id         uuid NULL,
    resource_type       text NULL CHECK (resource_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
    resource_id         uuid NULL,
    valid_from          timestamptz NOT NULL DEFAULT now(),
    valid_until         timestamptz NULL,
    granted_by          uuid NOT NULL,
    revoked_at          timestamptz NULL,
    CHECK (
        (scope_kind = 'account'            AND org_unit_id IS NULL     AND org_path IS NULL     AND project_id IS NULL     AND pipeline_id IS NULL     AND resource_type IS NULL     AND resource_id IS NULL)
     OR (scope_kind = 'company'            AND org_path IS NULL        AND project_id IS NULL     AND pipeline_id IS NULL     AND resource_type IS NULL     AND resource_id IS NULL)
     OR (scope_kind = 'department_subtree' AND org_unit_id IS NOT NULL AND org_path IS NOT NULL AND project_id IS NULL     AND pipeline_id IS NULL     AND resource_type IS NULL     AND resource_id IS NULL)
     OR (scope_kind = 'project'            AND org_unit_id IS NULL     AND org_path IS NULL     AND project_id IS NOT NULL AND pipeline_id IS NULL     AND resource_type IS NULL     AND resource_id IS NULL)
     OR (scope_kind = 'pipeline'           AND org_unit_id IS NULL     AND org_path IS NULL     AND project_id IS NULL     AND pipeline_id IS NOT NULL AND resource_type IS NULL     AND resource_id IS NULL)
     OR (scope_kind = 'resource'           AND org_unit_id IS NULL     AND org_path IS NULL     AND project_id IS NULL     AND pipeline_id IS NULL     AND resource_type IS NOT NULL AND resource_id IS NOT NULL)
     OR (scope_kind = 'own'                AND org_unit_id IS NULL     AND org_path IS NULL     AND project_id IS NULL     AND pipeline_id IS NULL     AND resource_type IS NULL     AND resource_id IS NULL)
    )
);
CREATE INDEX ra_org_path_gist ON access.role_assignments USING gist (org_path)
    WHERE revoked_at IS NULL;
CREATE INDEX ra_project ON access.role_assignments (account_id, user_id, role_id, project_id)
    WHERE revoked_at IS NULL AND scope_kind = 'project';
CREATE INDEX ra_pipeline ON access.role_assignments (account_id, user_id, role_id, pipeline_id)
    WHERE revoked_at IS NULL AND scope_kind = 'pipeline';
CREATE INDEX ra_resource ON access.role_assignments (account_id, user_id, role_id, resource_type, resource_id)
    WHERE revoked_at IS NULL AND scope_kind = 'resource';

CREATE TABLE access.acc_active_role_sessions (
    account_id    uuid NOT NULL,
    session_id    uuid NOT NULL,
    user_id       uuid NOT NULL,
    company_id    uuid NOT NULL,
    role_id       uuid NOT NULL REFERENCES access.roles(id),
    switched_at   timestamptz NOT NULL DEFAULT now(),
    session_epoch bigint NOT NULL DEFAULT 1,
    PRIMARY KEY (account_id, session_id)
);

CREATE TABLE access.company_access_guard (
    account_id  uuid NOT NULL,
    company_id  uuid NOT NULL,
    guard_epoch bigint NOT NULL DEFAULT 1,
    PRIMARY KEY (account_id, company_id)
);
```

Каждая из этих таблиц получает `ENABLE + FORCE ROW LEVEL SECURITY` и 4 покоммандовые политики через `RlsPolicyBuilder` (ADR-N16).

Вычисление поддерева оргструктуры для GUC `flexcrm.org_scope_ltree` (в `Tx0`, через `RedisAclCache`):

```sql
SELECT coalesce(array_agg(ra.org_path ORDER BY ra.org_path), '{}')::ltree[]
  FROM access.role_assignments ra
 WHERE ra.account_id = $1
   AND ra.user_id    = $2
   AND ra.role_id    = $3
   AND ra.scope_kind = 'department_subtree'
   AND ra.include_descendants
   AND ra.revoked_at IS NULL
   AND (ra.valid_until IS NULL OR ra.valid_until > now());
-- Назначения с include_descendants = false компилируются в отдельный точный предикат org_path = ANY(...).
```

### 18.4. Сигнатуры PHP 8.6 и переключение активной роли

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access\Roles;

use FlexChassis\Kernel\Clock\Deadline;
use FlexCrm\Sdk\Access\AccountId;
use FlexCrm\Sdk\Access\CompanyId;
use FlexCrm\Sdk\Access\PermissionSet;
use FlexCrm\Sdk\Access\RoleId;
use FlexCrm\Sdk\Access\SessionId;
use FlexCrm\Sdk\Access\SubjectRef;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntityTypeKey;

interface DynamicRoleSource
{
    #[\NoDiscard]
    public function activeRoleFor(
        AccountId $accountId,
        SubjectRef $subject,
        SessionId $session,
        CompanyId $company,
    ): ?ResolvedRole;

    #[\NoDiscard]
    public function assignableRolesFor(AccountId $accountId, SubjectRef $subject, CompanyId $company): RoleList;
}

final readonly class ResolvedRole
{
    /**
     * @param list<LtreePath> $orgScopeWithDescendants
     * @param list<LtreePath> $orgScopeExact
     * @param list<string>    $projectIds
     * @param list<string>    $pipelineIds
     */
    public function __construct(
        public RoleId $roleId,
        public int $version,
        public PermissionSet $permissions,
        public bool $hasAccountScope,
        public bool $hasCompanyScope,
        public array $orgScopeWithDescendants,
        public array $orgScopeExact,
        public array $projectIds,
        public array $pipelineIds,
        public bool $hasResourceGrants,
        public bool $hasOwnScope,
        public bool $holdsOwnership,
    ) {}
}

interface AssignmentScopeEvaluator
{
    /** Компилирует все 7 скоупов в прикладной предикат Query; семантически эквивалентен RLS. */
    #[\NoDiscard]
    public function compile(ResolvedRole $role, EntityTypeKey $type): ScopePredicate;
}

final readonly class ScopePredicate
{
    /** @param array<string, scalar|null> $bindings */
    public function __construct(
        public string $sql,
        public array $bindings,
        public string $orgScopeGuc, // '{1.4.9,1.7}'
    ) {}
}

interface ResourceScopeResolver
{
    /**
     * Не больше 100 ссылок. hidden и not_found неразличимы (ADR-N12).
     *
     * @param list<EntityRef> $refs
     */
    #[\NoDiscard]
    public function resolveBatch(array $refs, ResolvedRole $role, Deadline $deadline): ResourceScopeMap;
}
```

Реализации в `modules/crm/Access`:
- `FlexCrm\Modules\Access\Infrastructure\Roles\DatabaseDynamicRoleSource` (адаптер к источнику ролей `AzGuard`);
- `FlexCrm\Modules\Access\Infrastructure\Roles\QueryableAssignmentScopeEvaluator implements AssignmentScopeEvaluator`;
- `FlexCrm\Modules\Access\Infrastructure\Roles\WireResourceScopeResolver implements ResourceScopeResolver`.

**Смена активной роли (`SwitchActiveRoleAction`):**

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Sdk\Operations\ExposeRest;
use FlexCrm\Sdk\Operations\ExposeWire;
use FlexCrm\Sdk\Operations\McpInternalOnly;
use FlexCrm\Sdk\Operations\Operation;

#[Operation(key: 'access.active_role.switch', permission: null, roleAgnostic: true)]
#[ExposeRest(method: 'POST', path: '/api/v1/access/active-role')]
#[ExposeWire(path: '/internal/v1/access/active-role/switch')]
#[McpInternalOnly(reason: 'AI agent must never escalate or switch its own active role')]
final readonly class SwitchActiveRoleAction
{
    public function __construct(
        private TenantTransactionGuard $tx,
        private EpochBumper $epochs,
    ) {}

    #[\NoDiscard]
    public function execute(SwitchActiveRoleInput $in, OperationContext $ctx): SwitchActiveRoleOutput
    {
        // Upsert по (account_id, session_id) с проверкой действующего назначения роли и активного членства в org.memberships
    }
}
```

SQL переключения роли с ключом `(account_id, session_id)`:

```sql
INSERT INTO access.acc_active_role_sessions (account_id, session_id, user_id, company_id, role_id)
SELECT $1, $2, $3, $4, $5
 WHERE EXISTS (
     SELECT 1
       FROM access.role_assignments ra
       JOIN access.roles r
         ON r.id = ra.role_id
        AND r.account_id = ra.account_id
        AND r.archived_at IS NULL
       JOIN org.memberships m
         ON m.account_id = ra.account_id
        AND m.company_id = ra.company_id
        AND m.user_id    = ra.user_id
        AND m.status     = 'active'
      WHERE ra.account_id = $1
        AND ra.user_id    = $3
        AND ra.company_id = $4
        AND ra.role_id    = $5
        AND ra.revoked_at IS NULL
        AND (ra.valid_until IS NULL OR ra.valid_until > now())
 )
ON CONFLICT (account_id, session_id) DO UPDATE
   SET company_id    = EXCLUDED.company_id,
       role_id       = EXCLUDED.role_id,
       switched_at   = now(),
       session_epoch = access.acc_active_role_sessions.session_epoch + 1
 WHERE access.acc_active_role_sessions.user_id = EXCLUDED.user_id
RETURNING session_epoch;
-- 0 строк -> access.role_not_assigned (анти-оракул: идентично отсутствующей роли)
```

```mermaid
stateDiagram-v2
    [*] --> NoActiveRole: вход в систему
    NoActiveRole --> Active: SwitchActiveRoleAction или единственная назначенная роль
    Active --> Active: SwitchActiveRoleAction, session_epoch + 1
    Active --> NoActiveRole: отзыв назначения или приостановка в org.memberships, user_access_epoch + 1
    Active --> NoActiveRole: архивирование роли, account_role_epoch + 1
    NoActiveRole --> [*]: выход
    note right of NoActiveRole
        Все операции кроме role-agnostic
        отклоняются с 409 access.active_role_required
    end note
```

### 18.5. Anti-lockout: инвариант `I-OWN` с проверкой `org.memberships`

**Инвариант `I-OWN`.** В каждой активной компании аккаунта обязан существовать хотя бы один пользователь, который одновременно:
1. имеет активное членство в `org.memberships` (`status = 'active'`);
2. имеет действующее бессрочное назначение (`revoked_at IS NULL AND valid_until IS NULL`) роли с `holds_ownership = true` и `archived_at IS NULL` со скоупом уровня компании/аккаунта (`scope_kind IN ('account', 'company')`);
3. имеет активное место `plan:base` в `access.acc_app_seat_assignments` (`state = 'active'`).

Обход `AppSeat` для владельца запрещён (согласовано с ADR-N21). Для назначений роли-владельца `valid_until` обязан быть `NULL`, так как автоматическое истечение по часам нельзя сериализовать транзакцией.

**Операции, затрагивающие `I-OWN`:** отзыв или ограничение назначения роли, архивирование роли, снятие флага `holds_ownership`, приостановка или удаление участника в `org.memberships`, отзыв или перевод места `plan:base` в `read_only_excess`/`revoked`.

**Двухрубежный механизм защиты (`search_path` без `public`):**

```sql
-- Шаг 1 (первый оператор Tx1 любой мутации владения/членства/базовых мест):
-- неблокирующая транзакционная блокировка (S01, S09)
SELECT 1
  FROM access.company_access_guard
 WHERE account_id = $1 AND company_id = $2
   FOR UPDATE NOWAIT;
-- lock_not_available -> retryable access.ownership_change_in_progress (409)

-- Шаг 2: выполнение бизнес-мутации (отзыв роли / смена org.memberships.status / отзыв plan:base)

-- Шаг 3 и страхующий DEFERRABLE INITIALLY DEFERRED триггер:
CREATE FUNCTION access.assert_owner_invariant_v1(
    p_account_id uuid,
    p_company_id uuid
) RETURNS void
LANGUAGE plpgsql
VOLATILE
SECURITY DEFINER
SET search_path = pg_catalog, access, org, pg_temp
AS $$
DECLARE
    v_owners bigint;
BEGIN
    PERFORM 1
      FROM access.company_access_guard g
     WHERE g.account_id = p_account_id
       AND g.company_id = p_company_id
       FOR UPDATE NOWAIT;

    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.company_guard_missing';
    END IF;

    SELECT count(*) INTO v_owners
      FROM access.role_assignments ra
      JOIN access.roles r
        ON r.id = ra.role_id
       AND r.account_id = ra.account_id
       AND r.holds_ownership = true
       AND r.archived_at IS NULL
      JOIN org.memberships m
        ON m.account_id = ra.account_id
       AND m.company_id = ra.company_id
       AND m.user_id    = ra.user_id
       AND m.status     = 'active'
      JOIN access.acc_app_seat_assignments s
        ON s.account_id = ra.account_id
       AND s.user_id    = ra.user_id
       AND s.slot_key   = 'plan:base'
       AND s.state      = 'active'
     WHERE ra.account_id  = p_account_id
       AND ra.company_id  = p_company_id
       AND ra.revoked_at  IS NULL
       AND ra.valid_until IS NULL
       AND ra.scope_kind IN ('account', 'company');

    IF COALESCE(v_owners, 0) < 1 THEN
        RAISE EXCEPTION USING ERRCODE = 'FX409', MESSAGE = 'access.last_owner_protected';
    END IF;
END
$$;

REVOKE ALL ON FUNCTION access.assert_owner_invariant_v1(uuid, uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION access.assert_owner_invariant_v1(uuid, uuid)
    TO crm_core_runtime, crm_core_worker;
```

На таблицы `access.role_assignments`, `access.roles`, `access.acc_app_seat_assignments` и `org.memberships` устанавливается `CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED`, вызывающий `access.assert_owner_invariant_v1(...)` в конце транзакции (через обёрточную триггерную функцию с `SET search_path = pg_catalog, access, org, pg_temp`). За счёт повторного захвата `FOR UPDATE NOWAIT` внутри функции и семантики `READ COMMITTED` две конкурентные транзакции никогда не смогут одновременно увидеть чужого ещё не отозванного владельца и обе закоммититься: первая удерживает guard-строку, вторая немедленно получает `lock_not_available`, а при повторе видит уже 0 оставшихся владельцев и откатывается с `access.last_owner_protected`.

```mermaid
sequenceDiagram
    autonumber
    participant A as Tx A отзыв владельца 1 или исключение из org.memberships
    participant G as access.company_access_guard
    participant B as Tx B отзыв владельца 2
    A->>G: FOR UPDATE NOWAIT, захвачено
    B->>G: FOR UPDATE NOWAIT
    G-->>B: lock_not_available, 409 access.ownership_change_in_progress
    A->>A: UPDATE + assert_owner_invariant_v1 (count = 1 >= 1), OK
    A->>G: COMMIT
    B->>G: повтор, FOR UPDATE NOWAIT, захвачено
    B->>B: UPDATE + assert_owner_invariant_v1 (count = 0 < 1)
    B-->>B: FX409 access.last_owner_protected, ROLLBACK
```

**Реорганизация оргструктуры.** Перенос отдела переписывает `path` потомков в `org.org_units` и денормализованные `org_path` сущностей через outbox-конвейер (`S05`, `S06`) с инкрементом `user_access_epoch` (`scope_kind = 'user'`) для затронутых пользователей. До завершения обновления устаревшие решения отсекаются забором `verify_epoch_fence_v1`.

### 18.6. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Объединение прав всех ролей пользователя | Неявная эскалация привилегий, неразрешимые конфликты FLS (`Visible ∪ Hidden`), невозможность аудита «от какой роли» |
| Рекурсивный CTE по `parent_id` на каждой строке RLS | Кратно дороже `ltree` + GiST и некоррелированной `InitPlan` GUC-константы |
| Проверка `I-OWN` без `JOIN org.memberships` | Исключение последнего владельца из компании оставляло бы «мёртвую» запись в `role_assignments`, делая компанию неуправляемой |
| `SET search_path = pg_catalog, public, pg_temp` в `SECURITY DEFINER` | Нарушает `S07`: `public` запрещён в `search_path` доверенных функций |
| Сессионный `pg_advisory_lock` для anti-lockout | Запрещено `S09`; несовместимо с пулом соединений |
| Только deferred constraint trigger без guard-строки | В `READ COMMITTED` конкурентные отзывы не видят незакоммиченных удалений друг друга и оставляют 0 владельцев |
| `SERIALIZABLE` для всех операций `Access` | Массовые serialization failures по модулю вместо детерминированной точечной сериализации по компании |
| Разрешить MCP-тул переключения роли | Позволяет AI-агенту самостоятельно менять себе профиль полномочий (нарушение ADR-N31) |

### 18.7. Критерии верификации

| ID | Проверка | Порог |
|---|---|---|
| V18-1 | `LastOwnerConcurrentRevokeTest`: 2 соединения, 2 владельца, параллельный отзыв роли и исключение из `org.memberships` | Ровно 1 успех, второй откат `access.last_owner_protected`, инвариант `I-OWN` сохранён |
| V18-2 | `ForgottenGuardBackstopTest`: прямая мутация `role_assignments` / `org.memberships` / `acc_app_seat_assignments` в обход шага 1 | Deferred constraint trigger откатывает транзакцию |
| V18-3 | `ActiveRoleCardinalityTest` | Не более 1 строки на `(account_id, session_id)` в `access.acc_active_role_sessions`; при смене аккаунта в той же сессии ключи изолированы; без роли — 409 |
| V18-4 | `AllSevenScopeKindsTest` | Каждый из 7 скоупов (`account`, `company`, `department_subtree`, `project`, `pipeline`, `resource`, `own`) работает согласованно в `QueryableAssignmentScopeEvaluator` и PG RLS |
| V18-5 | `PrivilegeEscalationTest` | Попытка выдать роль с правом или скоупом шире своего отклоняется |
| V18-6 | `RoleSwitchInvalidatesDecisionTest` | Предыдущий `AccessDecision` в `Tx1` отклоняется с `FX409` (`access.epoch_stale`) |
| V18-7 | `McpCannotSwitchRoleTest` | Инструмент переключения роли отсутствует в `contracts/*/mcp-tools.json` и `McpHub` |
| V18-8 | `SecurityDefinerSearchPathAuditTest` | В `pg_proc.proconfig` для функций `access.*` указан `search_path=pg_catalog, access, org, pg_temp` без `public` |
| V18-9 | `OwnerAssignmentHasNoExpiryTest` | Попытка задать `valid_until` у назначения роли с `holds_ownership = true` отклоняется |

---

## ADR-N19: Четырёхконтурный Field-Level Security (`Read`, `Write`, `Query Anti-Oracle`, `Export/MCP/RAG` с перепроверкой эпох между страницами)

**Статус:** принято, заморожено

### 19.1. Контекст

- `FieldPolicyEnforcer` обязан: при чтении рекурсивно вырезать `Hidden`-поля и маскировать `Masked`-поля (`S11`); контролировать запись; защищать от оракулов фильтрации, сортировки, FTS, курсоров и `SavedViews`; перепроверять `EpochVector` на каждой странице длительного экспорта, MCP-выдачи и RAG-поиска.
- Поверхностная фильтрация на уровне сериализатора позволяет восстанавливать скрытые значения через `WHERE`, `ORDER BY`, ошибки уникальности, сниппеты поиска или продолжение потокового экспорта после отзыва прав (G-05).

### 19.2. Решение

Единая точка входа FLS — контракт `FieldPolicyEnforcer`, объединяющий 4 контура поверх `FieldPolicySet` внутри `AccessDecision`:
- базовые правила поступают из AOT-дескрипторов модулей (`FieldPolicyDescriptor`);
- переопределения активной роли берутся из `access.role_field_policies`.

Любая мутация `access.role_field_policies` в той же транзакции инкрементирует `flsEpoch` (`scope_kind = 'fls'`) в `access.acc_epoch_state`. Поскольку `|active_roles| = 1`, конфликтное слияние FLS между несколькими ролями исключено. Типы-токены (`AuthorizedPatch`, `AuthorizedQuerySpec`, `ProjectedRecord`) обеспечивают статический контроль через PHPStan: методы репозиториев принимают только авторизованные объекты.

```mermaid
flowchart TD
    DEC["AccessDecision.fieldPolicies"] --> R["1 Read · projectRead"]
    DEC --> W["2 Write · assertWritable"]
    DEC --> Q["3 Query Anti-Oracle · authorizeQuery"]
    DEC --> E["4 Export, MCP, RAG · openStream"]
    R --> R1["рекурсивно: Hidden удалить из данных и схемы, Masked заменить, неизвестное удалить"]
    W --> W1["Hidden как unknown_field, ReadOnly дает 403, конфликты уникальности без имени поля"]
    Q --> Q1["фильтр, сортировка, группировка, FTS, SavedViews, курсоры только по queryable"]
    E --> E1["постранично: Tx0, сверка EpochVector, Tx1 с verify_epoch_fence_v1, иначе abort"]
    R1 --> OUT["REST, Wire, MCP, Realtime, Audit diff"]
```

### 19.3. Модель политики, связь с `FieldAccessMode` и DDL

Решётка строгости монотонна относительно `FieldAccessMode` из `AccessContracts.php`:
`read_write < read_only < masked < hidden`.
Каналы `Export`, `Mcp` и `Rag` могут только сужать политику поля (`effective(ch) = stricter(base, channel_constraint)`).

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access\Fls;

use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Entity\EntityTypeKey;

enum FieldChannel: string
{
    case Rest = 'rest';
    case Wire = 'wire';
    case Mcp = 'mcp';
    case Export = 'export';
    case Rag = 'rag';
    case Realtime = 'realtime';
}

enum MaskStrategy: string
{
    case Redact = 'redact';
    case Last4 = 'last4';
    case Email = 'email';
    case Phone = 'phone';
}

enum FieldClass: string
{
    case General = 'general';
    case Pii = 'pii';
    case Financial = 'financial';
    case Secret = 'secret';
}

final readonly class FieldRule
{
    public function __construct(
        public FieldPath $path,                 // напр. sales.deal.amount, sales.deal.uf.inn
        public FieldAccessMode $mode,           // read_write | read_only | masked | hidden (AccessContracts.php)
        public bool $queryable,
        public bool $exportable,
        public bool $aiExposable,
        public ?MaskStrategy $mask = null,
    ) {
        if ($mode === FieldAccessMode::Hidden && ($queryable || $exportable || $aiExposable || $mask !== null)) {
            throw new \LogicException('Hidden field must be completely inert.');
        }
        if ($mode === FieldAccessMode::Masked && ($queryable || $mask === null)) {
            throw new \LogicException('Masked field cannot be queryable and requires a MaskStrategy.');
        }
    }
}

final readonly class FieldPolicyDescriptor
{
    public function __construct(
        public EntityTypeKey $type,
        public FieldPath $path,
        public FieldClass $class,
        public FieldRule $default,
    ) {}
}

interface FieldPolicyContributor
{
    public function contributorId(): string;

    /** @return list<FieldPolicyDescriptor> */
    public function fieldPolicies(): array;
}
```

Таблица переопределений роли в БД:

```sql
CREATE TABLE access.role_field_policies (
    role_id       uuid NOT NULL REFERENCES access.roles(id) ON DELETE CASCADE,
    account_id    uuid NOT NULL,
    entity_type   text NOT NULL,
    field_path    text NOT NULL,
    access_mode   text NOT NULL CHECK (access_mode IN ('read_write', 'read_only', 'masked', 'hidden')),
    queryable     boolean NOT NULL,
    exportable    boolean NOT NULL,
    ai_exposable  boolean NOT NULL,
    mask_strategy text NULL CHECK (mask_strategy IN ('redact', 'last4', 'email', 'phone')),
    PRIMARY KEY (role_id, entity_type, field_path),
    CHECK (access_mode <> 'hidden'
           OR (NOT queryable AND NOT exportable AND NOT ai_exposable AND mask_strategy IS NULL)),
    CHECK (access_mode <> 'masked'
           OR (NOT queryable AND mask_strategy IS NOT NULL))
);
-- Любой INSERT, UPDATE или DELETE в той же транзакции выполняет:
-- UPDATE access.acc_epoch_state SET epoch = epoch + 1
--  WHERE scope_kind = 'fls' AND scope_id = $account_id;
```

### 19.4. Контракт `FieldPolicyEnforcer`

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access\Fls;

use FlexChassis\Kernel\Clock\Deadline;
use FlexCrm\Sdk\Access\AccessDecision;
use FlexCrm\Sdk\Entity\EntityTypeKey;

interface FieldPolicyEnforcer
{
    /** Контур 1 (Read): рекурсивная проекция записи, вложенных связей и diff-ов (S11). */
    #[\NoDiscard]
    public function projectRead(
        EntityTypeKey $type,
        array $record,
        AccessDecision $decision,
        FieldChannel $channel,
    ): ProjectedRecord;

    /** Контур 2 (Write): проверка патча до репозитория. */
    #[\NoDiscard]
    public function assertWritable(
        EntityTypeKey $type,
        FieldPatch $patch,
        AccessDecision $decision,
    ): AuthorizedPatch;

    /** Контур 3 (Query Anti-Oracle): фильтры, сортировки, группировки, FTS, SavedViews, курсоры. */
    #[\NoDiscard]
    public function authorizeQuery(
        EntityTypeKey $type,
        QuerySpec $spec,
        AccessDecision $decision,
    ): AuthorizedQuerySpec;

    /** Контур 4 (Export, MCP, RAG): потоковая сессия с перепроверкой 4 эпох на каждой странице. */
    #[\NoDiscard]
    public function openStream(
        EntityTypeKey $type,
        StreamSpec $spec,
        AccessDecision $decision,
        FieldChannel $channel,
    ): FieldStreamSession;

    /** Схема ответа (OpenAPI, MCP outputSchema) без Hidden и недоступных каналу полей. */
    #[\NoDiscard]
    public function projectSchema(
        EntityTypeKey $type,
        AccessDecision $decision,
        FieldChannel $channel,
    ): JsonSchema;
}

interface FieldStreamSession
{
    /** Возвращает null при завершении потока. При сдвиге EpochVector выбрасывает access.stream_aborted_epoch_changed. */
    #[\NoDiscard]
    public function nextPage(Deadline $deadline): ?ProjectedPage;
}

// Репозитории принимают исключительно авторизованные типы-обёртки:
interface DealRepository
{
    #[\NoDiscard]
    public function list(AuthorizedQuerySpec $spec, TenantConnection $c): DealPage;

    #[\NoDiscard]
    public function apply(DealId $id, AuthorizedPatch $patch, TenantConnection $c): DealVersion;
}
```

### 19.5. Контур 1: Read

- Рекурсивный обход (`S11`): вложенные связи (`EntityRef`-сводки из `entities.get_summary_batch` проецируются по политике целевого типа), JSONB-массивы пользовательских полей `uf_*`, записи таймлайна, diff-ы аудита (`before`/`after` скрытых полей вырезаются до сохранения/показа) и исходящие webhook-события.
- `FieldAccessMode::Hidden`: ключ физически удаляется из данных **и** из JSON-схемы (`projectSchema`). По структуре и кодам ответа невозможно отличить «поле скрыто политикой» от «поле отсутствует в схеме».
- `FieldAccessMode::Masked`: значение преобразуется согласно `MaskStrategy`, путь добавляется в `meta.masked_fields`.
- Любое поле, отсутствующее в `EntityTypeRegistry`, отбрасывается (fail-closed).
- Realtime-брокер Laravel Reverb (`DECISIONS.md` §1, ADR-N29) передаёт только компактное уведомление `{ref, version}`; клиент перечитывает данные через REST под контуром 1, не допуская утечек в shared-каналах.

### 19.6. Контур 2: Write

| Ситуация при записи | Ответ |
|---|---|
| Патч затрагивает `Hidden`-поле | `validation.unknown_field` (422), байт-в-байт идентичный ответу для несуществующего поля |
| Патч затрагивает видимое `ReadOnly` или `Masked`-поле | `access.field_read_only` (403) |
| Нарушение `UNIQUE`-ограничения на `Hidden`/`Masked`-поле (например, ИНН) | Обобщённый `validation.conflict` (409) без указания имени поля и конфликтующего значения |
| Bulk-обновление, импорт CSV, merge, роботы `Automation`, входящий Wire | Проходят единый `assertWritable`; роботы исполняются от имени инициатора либо назначенной сервисной роли |

Так как пользователи не являются ролями PostgreSQL (`S07`), колоночные `GRANT` неприменимы; границу записи закрывает тип `AuthorizedPatch`.

### 19.7. Контур 3: Query Anti-Oracle

| ID | Правило |
|---|---|
| Q1 | Фильтры, сортировка, `GROUP BY`, агрегаты и фасеты по полю с `queryable = false` отклоняются с `views.unknown_field` (422) до построения SQL — ответ идентичен несуществующему полю (включая отсутствие таймингового канала). |
| Q2 | Полнотекстовые векторы разделены по `FieldClass`: `search_tsv_general` строится только из открытых полей `general`, для чувствительных классов поддерживаются изолированные `search_tsv_<class>`. Запрос включает ветку класса только при `queryable = true` для всех полей класса в `FieldPolicySet`. Сниппеты строятся только по видимым полям. |
| Q3 | `SavedViews` хранят канонические идентификаторы полей. При исполнении представление заново авторизуется под `AccessDecision` текущего пользователя: `Hidden`-колонки убираются из проекции, а наличие предиката или сортировки по запрещённому полю даёт отказ `views.view_unavailable_for_role` без раскрытия имени поля (тихое отбрасывание предиката запрещено, так как искажает семантику выборки). |
| Q4 | Keyset-курсоры зашифрованы XChaCha20-Poly1305 PAE (ADR-N13) с привязкой к `EpochVector` и хешу `AccessDecision`. Повтор курсора при смене роли или сдвиге любой из 4 эпох возвращает `views.cursor_invalid`. |
| Q5 | Счётчики `count` и итоги агрегаций вычисляются строго после `FORCE RLS` и только по разрешённым предикатам. |
| Q6 | Существование сущности: `hidden ≡ not_found` (`404 access.resource_not_found`, ADR-N12). |

Пример компиляции раздельного FTS:

```sql
SELECT d.id
  FROM sales.deals d
 WHERE (d.search_tsv_general @@ $q)
    OR ($financial_allowed AND d.search_tsv_financial @@ $q)
 ORDER BY d.updated_at DESC, d.id DESC
 LIMIT $page_size;
-- $financial_allowed вычисляется в Tx0 из FieldPolicySet и биндится как литерал boolean;
-- при false планировщик полностью отсекает ветку search_tsv_financial на этапе планирования.
```

### 19.8. Контур 4: Export, MCP, RAG с перепроверкой эпох между страницами

```mermaid
sequenceDiagram
    autonumber
    participant U as Пользователь
    participant J as ExportJob outbox
    participant AZ as AccessResolver
    participant PG as PG 19
    participant F as files временный артефакт
    U->>J: запуск экспорта, intent сохранён до эффекта (S05)
    loop каждая страница
        J->>AZ: Tx0 resolve (кеш по эпохам)
        AZ-->>J: AccessDecision и EpochVector
        alt вектор отличается от вектора старта
            J->>F: удалить частичный артефакт
            J-->>U: access.stream_aborted_epoch_changed
        else вектор совпадает
            J->>PG: Tx1 с verify_epoch_fence_v1 и keyset-страницей
            PG-->>J: строки под FORCE RLS
            J->>J: projectRead(channel = Export), только exportable
            J->>F: дописать страницу
        end
    end
    J->>AZ: финальная перепроверка эпох при выдаче ссылки
    J-->>U: ссылка на артефакт
```

- **Export:** каждое чтение страницы выполняется в отдельном `Tx1` с `access.verify_epoch_fence_v1`; любое изменение `EpochVector` между страницами прерывает задание и удаляет недостроенный артефакт. Ссылка на скачивание проверяет права повторно.
- **MCP:** каждый ответ инструмента проходит `projectRead` в канале `FieldChannel::Mcp` (учитывается `aiExposable`), затем контур токенизации ПДн 152-ФЗ (ADR-N32). `outputSchema` генерируется через `projectSchema`. Пагинированные списки используют запечатанные курсоры Q4.
- **RAG (`KnowKit`):** каждый чанк хранит `entity_ref`, `field_classes` и `fls_epoch_at_index`. При поиске сначала срабатывает Zero-Lag Batch Wire ACL (ADR-N33), затем чанк целиком отбрасывается, если хотя бы один из его `field_classes` недоступен для `aiExposable` в текущем `AccessDecision`. Изменение `flsEpoch`, затрагивающее состав классов, инициирует переиндексацию соответствующих чанков.

### 19.9. Отвергнутые альтернативы

| Альтернатива | Почему отвергнута |
|---|---|
| Колоночные `GRANT` PostgreSQL по ролям | 33 фиксированные роли кластера (`S07`), пользователи не являются PG-ролями |
| Генерация `VIEW` на каждую роль | Комбинаторный взрыв и runtime DDL для пользовательских ролей, запрещённый каноном |
| FLS только в HTTP-сериализаторе или фронтенде | Оставляет открытыми оракулы фильтрации, сортировки, FTS, курсоров, экспорта, MCP и RAG |
| SQL-функции маскирования на колонках | Требуют `LEAKPROOF` (только суперпользователь), разрушают индексные планы |
| Молчаливое удаление запрещённых предикатов в `SavedViews` | Искажает результат выборки без уведомления пользователя |
| Проверка эпох только при старте экспорта | Отозванный пользователь успевает выгрузить все последующие страницы |
| Шифрование полей индивидуальными ключами ролей | Чрезмерная сложность перешифрования при редактировании политик и ролей |

### 19.10. Критерии верификации

| ID | Проверка | Порог |
|---|---|---|
| V19-1 | `HiddenSentinelLeakTest` (property-based): уникальный маркер в `Hidden`-поле и во вложенной сущности | 0 байт маркера в ответах REST, Wire, MCP, Export, RAG, Realtime и Audit diff |
| V19-2 | `QueryOracleIndistinguishabilityTest` | Фильтр, сортировка или агрегат по `Hidden`-полю даёт статус и тело, идентичные несуществующему полю |
| V19-3 | `FtsHiddenSentinelTest` | Маркер в скрытом классе не ищется и не попадает в сниппеты |
| V19-4 | `SealedCursorReplayTest` | Курсор после смены роли или сдвига любой эпохи даёт `views.cursor_invalid` |
| V19-5 | `ExportEpochAbortTest`: отзыв прав или изменение FLS между страницами 2 и 3 | Задание прервано (`access.stream_aborted_epoch_changed`), артефакт удалён |
| V19-6 | `WriteHiddenFieldTest` и `UniqueConflictGeneralizationTest` | Отсутствует раскрытие имени и значения скрытого поля |
| V19-7 | Правило PHPStan: методы `*Repository` принимают только `AuthorizedQuerySpec` и `AuthorizedPatch` | 0 нарушений |
| V19-8 | `McpOutputSchemaTest` | `outputSchema` не содержит `Hidden`-полей и полей с `aiExposable = false` |
| V19-9 | `RagChunkClassFilterTest` | Чанк с запрещённым классом целиком исключается из контекста агента |
| V19-10 | `SavedViewRoleDowngradeTest` | Запрещённый фильтр/сортировка в `SavedView` даёт `views.view_unavailable_for_role` без имени поля |

---

## Сквозная трассировка

| ADR | Законы `AGENTS.md` | Закрываемые CF, дефекты и пробелы | Смежные ADR |
|---|---|---|---|
| N16 | S01, S03, S04, S07, S08, S09, S11 | D-03, D-04, D-05, G-01, G-02, CF-07, CF-08 | N03, N12, N20, N21 |
| N17 | S02, S13, S15, S17 | D-01, D-02 | N02, N03, N11 |
| N18 | S01, S07, S08, S09 | D-02, G-03, G-04 | N13 (уровень ActiveRole), N21, N31 |
| N19 | S05, S06, S11 | G-05 | N12, N13, N32, N33 |

```mermaid
flowchart LR
    N17["ADR-N17 PermissionCatalogContributor"] --> N16["ADR-N16 7 контуров доступа"]
    N18["ADR-N18 7 скоупов и active_role_sessions"] --> N16
    N16 --> N19["ADR-N19 4-контурный FLS"]
    N17 --> N19
    N18 --> N19
    N16 --> FENCE["access.verify_epoch_fence_v1 (4 эпохи)"]
    N19 --> FENCE
```

## Пункты инженерной синхронизации при имплементации

1. **Точные сигнатуры вендорного SPI `AzGuard`:** при реализации `CompiledPermissionCatalogSource` и `DatabaseDynamicRoleSource` сверить методы `AzGuard\Contracts\Sources\ProvidesPermissions` и SPI источника ролей непосредственно в `.private-vendor/azguard`, сохраняя open-core нейтральность пакета.
2. **Аудит текущего кода модуля `Access`:** выполнить `tools/bin/ctx slice Access --compact` и `tools/bin/ctx locate SystemRoleCatalogDefinition` для составления точного `§2` write-set переименования и рефакторинга.
3. **Регистрация SQLSTATE-кодов:** зарегистрировать `FX403` и `FX409` в `ProblemProjector` (ADR-N04) для трансляции ошибок `verify_epoch_fence_v1` и `assert_owner_invariant_v1` в канонический `DomainProblem`.
4. **Бенчмарк реорганизации дерева (`S18`):** зафиксировать метрики пересчёта `org_path` и `user_access_epoch` при перемещении узла с 10^5 дочерних сущностей в обязательном отчёте квалификации.
5. **Финальная приёмка:** `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json`.
