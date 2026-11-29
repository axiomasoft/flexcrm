# Domain 06. Платформа вертикальных приложений (`VerticalHost`) и эталонный кейс «Строительная компания»

> **Статус:** **Finalized Domain Specification (Post-Research, Verified vs Live Packages).**  
> Финализировано по итогам Deep Research `R11`, прямого аудита исходного кода `packman` (`0.1.2`), `agenthub`, `proxyma-core`, `vaulter`, `vaulter-sheets`, `knowkit`, `tariffler`, `azguard` и закреплено решениями [`ADR-060`](../decisions/07-ai-mcp-rag-egress.md) и [`ADR-067`–`ADR-070`](../decisions/09-verticals-calendar-attendance.md) в [`../DECISIONS.md`](../DECISIONS.md).  
> **Детальные аспектные срезы:** [DDL & RLS `vert_construction` + `ai_pxm`](../specs/ddl/06-ai-commerce-verticals-ops.md) · [Конвенции RLS](../specs/ddl/00-conventions-and-rls-templates.md) · [E2E-потоки вертикали и Proxyma](../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md) · [REST/Wire/Events/MCP](../specs/contracts/06-ai-mcp-commerce-verticals-ops.md) · [Матрица прав и MCP](../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety & Upstream PRs](../specs/safety/03-upstream-packages-pr-blueprint.md).

---

## 1. Платформа `VerticalHost`, композиционный контракт и 6 CI-гейтов изоляции (`ADR-067`)

| Компонент | Расположение / Клетка | PG-схема | Подключаемые пакеты и sidecars | Роль |
|---|---|---|---|---|
| **`VerticalHost`** | `apps/crm-core` (`modules/crm-core/VerticalHost`) + каталоги в `apps/control-plane/Entitlements` и `apps/ai-gateway/McpHub` | `org` (`mod_modules`, `mod_records` [`module_name`], `mod_lifecycle_log`); `entitlements.cp_vertical_catalog` | `packman-{modules,plugins,schema}` (`0.1.2`, OPcache `bootstrap/cache/modules.php`), `tariffler`, `azguard` | Композиционный `VerticalModuleContract`, гейт `slot = 'app:<slug>'`, безопасный lifecycle без runtime DDL, `VerticalTombstoneResolver`, шов выноса в `apps/vertical-<slug>` |
| **Эталонная вертикаль `Construction`** | `modules/verticals/Construction` (`apps/crm-core`, включён в корни `S14` AST-freshness и Composer `L3-27`); AI/Smeta/Egress в `apps/ai-gateway` | **`vert_construction`** (**17 физ. `cns_*`** = `16` core-доменных + `cns_subcontractor_access`, `11` коммерческих hard-denied + `6` субподрядных, `ENABLE+FORCE RLS`; + **4 лог. проекции**) + **`ai_pxm`** (32 `pxm_*`) | `vaulter` (Drive `'vertical_object'`, `NodeDeletionGuard` HTTP `423`), `vaulter-sheets` (Univer 1.5.2 + `v_sheets_projection_*` + CF-Safe Worktree), `DocumentTemplates` (atomic render+402-ФЗ hold), `chatom` (`vertical_discussions`), `knowkit` (`CatalogMountResolver` SPI + `mcp-bridge`), **`agenthub`** (нейтральный Rust `bwrap` sidecar + региональный драйвер FlexCRM 421/пр и 22% НДС), **`proxyma-core`** (`ai_pxm.claim_send_locked_v1` + `CommitLatch`) | Объекты, L2 субподряд, заявки, наряды, учёт работ, сметы 421/пр (БИМ/РИМ), акты КС-2/КС-3 (НДС 22%), управляемая отправка с клиентской УКЭП (ЭДО/ГГЭ/ЕИС) |

### Верифицированный композиционный контракт `VerticalModuleContract` (`Packman 0.1.2`)
1. **Строго композиция — НИКОГДА `extends ExtensionPlugin` (`ADR-067`):** в реальном `Packman 0.1.2` `Packman\Plugins\Contracts\Registry\ExtensionPlugin` объявляет `manifest(): PluginManifest`, что вызывает фатальную PHP-коллизию возвращаемого типа с `Packman\Modules\Data\Lifecycle\ModuleManifest`. Вертикаль реализует **`implements VerticalModuleContract`** (`moduleManifest(): ModuleManifest`) + отдельный `ExtensionPlugin`; `SchemaSet::$name` использует дефис (`'vert-construction'`, regex `/^[a-z0-9-]+$/`); колонка владения в `mod_records` — `module_name`; тяжёлые провайдеры (421/пр, `.gge`, `AgentHub`/`Proxyma` клиенты) — `DeferrableProvider`, очереди изолированы в `vert_<slug>_{default,heavy}`.
2. **Предсозданные схемы `vert_<slug>` в Golden Template DB (0 runtime DDL, 0 `DROP TABLE`):** реальный `DatabaseModuleLifecycle::enable()` выполняет runtime DDL, а `uninstall(keepData: false)` запускает **`DROP TABLE`**. Поэтому миграции вертикалей регистрируются **только** в `SchemaSet(scope: Tenant, lifecycle: Module)` (накатываются через `cp_fleet_migrations` Expand-Contract с `lock_timeout='2s'`, `statement_timeout='30s'`, канарейкой 1%→10%→100% и PG 19 `REPACK (CONCURRENTLY)`) и **никогда** не передаются в `DatabaseModuleLifecycle::$migrationPaths`. В `mod_records` пишутся только логические сиды (`role`, `seed`, `blueprint`).
3. **8-аспектный неразрушающий жизненный цикл (`mod_modules.meta->>'lifecycle_phase'`):**
   - `onEnable`: проверка активного слота `app:<slug>` (`< 200ms` активация) → идемпотентный seed ролей, черновых шаблонов процессов (**Инвариант #23** — никогда не авто-публикуются!) и справочников с трекингом в `mod_records`.
   - `onSuspendGrace` (14д RO, мутации → `402`) / `onDisable` (`disabled_readonly`, **0 `DROP TABLE`**): заморозка `DynamicProcesses` (`frozen_by_module_disable`), отмена `WakeupDriver`, перевод Tasks/Chatom/Vaulter в read-only, скрытие MCP-инструментов (`TOOL_ENTITLEMENT_DENIED`), отображение ссылок из CRM через `VerticalTombstoneResolver` (0 HTTP 500).
   - `onUpgrade`: идемпотентный курсорный backfill + неразрушающий `RoleUpgradeNotice` + черновые шаблоны `#23`.
   - `onPurge`: сперва проверка `NodeDeletionGuard::evaluateHoldBatch()` и DB Legal Hold триггеров (при активном 402-ФЗ hold → **`HTTP 423 Locked`** и откат в `disabled_readonly`); при чистоте + Dual-Control — батчевое удаление по 500 строк без `TRUNCATE` и очистка `mod_records ORDER BY seq DESC`.
4. **6 блокирующих CI-гейтов Zero-Core-Pollution (`ADR-067`):**
   - (1) `ChassisProductLiteralTest` — 0 упоминаний `Construction`, `cns_`, `smeta`, `ks2`, `ks3`, `421pr`, `gge`, `vert_construction` в `packages/*` и базовых модулях ядра;
   - (2) Horizontal Deptrac — строго `VerticalConstruction → CoreContracts & VerticalHost` (0 `Core → Vertical`, 0 `VerticalA → VerticalB`);
   - (3) Gate `V3` — 0 кросс-схемных PG FK;
   - (4) RLS/Security Audit — 100% `ENABLE+FORCE RLS`, 0 `float`/`real`/`double precision`, `REVOKE TRUNCATE`, InitPlan верифицирован;
   - (5) Packman & Manifest Gate — 9 AST-правил PHPStan, все **18 гейтов Packman** (`16` базовых + `MigrationLoadingGate` + `ZeroLeakageGate`, `ddl_mode='schema_set_managed'`), `S21` (`auto_load_migrations = false`), Инвариант `#23`, строгая валидация `vertical-manifest.schema.json` (`rls_posture`, `version`, раздельные классы `VerticalModuleContract`/`ExtensionPlugin`) и регистрация `modules/verticals/*` в `S14` AST-freshness (`L1-38`, `L3-26`, `L3-27`);
   - (6) Boundary-Free MCP (точные 17 инструментов `construction.*`) & Zero-IO-in-TX Gate + `V6`/`W12` (0 прямых cross-schema табличных грантов).
5. **Рубрика `Smart Process` (`tasks.proc_*` Strategy C) vs Code Vertical (`vert_<slug>`) и шов выноса:** любой из 7 критериев (≥3 агрегата/`ltree`/10k+ строк; точная нормативная математика; пессимистичные триггер-инварианты; XML/XSD + УКЭП + 402-ФЗ; Proxyma egress; 4-контурный `RESTRICTIVE RLS` / L2 intercompany; песочница `AgentHub`/Univer) обязывает строить `vert_<slug>`. При 14-дневном превышении порога (`>25%` CPU/RAM `crm-core`, `p99 > 400ms` при `>300 RPS`, `>800` PHP-файлов / `>64 MB` OPcache или `>3` деплоя/нед) выполняется 5-шаговый zero-downtime вынос в `apps/vertical-<slug>` к той же БД `acc_<hex>`.

---

## 2. Каноническая физическая модель `vert_construction` (`17` физ. таблиц vs `4` логические проекции, `L2-35`, `ADR-068`, `ADR-069`)

```mermaid
erDiagram
    CNS_OBJECTS ||--o{ CNS_WBS_NODES : "ltree WBS"
    CNS_OBJECTS ||--o{ CNS_INTERCOMPANY_CONTRACTS : "L2 holding dual-projection"
    CNS_OBJECTS ||--o{ CNS_SUBCONTRACTOR_ACCESS : "RESTRICTIVE RLS grants"
    CNS_OBJECTS ||--o{ CNS_REQUESTS : "DynamicProcesses approval"
    CNS_REQUESTS ||--o{ CNS_REQUEST_ITEMS : "request lines"
    CNS_OBJECTS ||--o{ CNS_WORK_ORDERS : "own crew or subcontractor"
    CNS_WORK_ORDERS ||--o{ CNS_SUBCONTRACTOR_ACCESS : "scoped grant"
    CNS_OBJECTS ||--o{ CNS_ESTIMATES : "421/pr BIM and RIM"
    CNS_ESTIMATES ||--o{ CNS_ESTIMATE_SECTIONS : "sections"
    CNS_ESTIMATES ||--o{ CNS_ESTIMATE_ITEMS : "7-dec norms and kopeks"
    CNS_ESTIMATE_ITEMS ||--o{ CNS_ESTIMATE_RESOURCES : "KSR resources"
    CNS_ESTIMATES ||--o{ CNS_ESTIMATE_COEFFICIENTS : "421/pr factors"
    CNS_ESTIMATES ||--o{ CNS_CHANGE_ORDERS : "approved delta qty"
    CNS_WORK_ORDERS ||--o{ CNS_WORKS : "KS-6a daily progress"
    CNS_OBJECTS ||--o{ CNS_KS_ACTS : "KS-2 and KS-3 acts + 22% VAT"
    CNS_KS_ACTS ||--o{ CNS_KS_ACT_LINES : "CO-safe UNIQUE + trigger"
    CNS_OBJECTS ||--o{ CNS_EXTERNAL_SUBMISSIONS : "ai_pxm.claim_send_locked_v1"
```

Полный физический DDL, индексы, триггеры и command-specific политики RLS: [`../specs/ddl/06-ai-commerce-verticals-ops.md`](../specs/ddl/06-ai-commerce-verticals-ops.md).

- **Единый физический инвентарь `vert_construction` (`L2-35`: **17 физических `cns_*` таблиц** = `16` базовых доменных + `1` таблица грантов `cns_subcontractor_access`, разделённых на `11` коммерческих hard-denied и `6` субподрядных: `cns_subcontractor_access`, `cns_objects`, `cns_work_orders`, `cns_works`, `cns_ks_acts`, `cns_ks_act_lines`; UUIDv7 PK, `company_id uuid NOT NULL`, внутрисхемные составные FK `(company_id, id) ON DELETE RESTRICT`, 0 `float`, `bigint` копейки, `smallint` bps, `numeric(18,4)` объёмы, `numeric(18,7)` коэффициенты/нормы, роли `crm_core_{owner,migrator,maintenance,runtime,worker}`):**
  1. **16 базовых доменных физических таблиц:** `cns_objects`, `cns_wbs_nodes`, `cns_intercompany_contracts`, `cns_estimates`, `cns_estimate_sections`, `cns_estimate_items`, `cns_estimate_resources`, `cns_estimate_coefficients`, `cns_change_orders`, `cns_requests`, `cns_request_items`, `cns_work_orders`, `cns_works`, `cns_ks_acts`, `cns_ks_act_lines`, `cns_external_submissions`.
  2. **Таблица прав субподрядчика (физическая, используется `RESTRICTIVE` RLS в `000008`):** `cns_subcontractor_access`.
- **4 логические проекции (НЕ физические таблицы, `L2-35`):**
  1. `cns_ks3_certificates` — логическая проекция поверх `cns_ks_acts` (`act_kind IN ('ks3','ks2_ks3_bundle')`);
  2. `cns_daily_logs` — логическая проекция поверх `cns_works` (журнал КС-6а);
  3. `cns_smeta_audit_runs` — логическая проекция поверх `cns_estimates.validation_report_json` + `ai.ai_agent_runs_overlay`;
  4. `cns_material_balances` — логическая проекция остатков материалов (`cns_request_items` исполненные закупки минус списание `cns_works` / `cns_estimate_resources`).
- **4-контурная fail-closed `RESTRICTIVE` изоляция субподрядчика (`ADR-068`, `L2-07`, `L2-08`):** (1) PG `RESTRICTIVE` RLS с **явными command-specific политиками (`FOR SELECT`, `FOR INSERT`, `FOR UPDATE`, `FOR DELETE`)** и **fail-closed проверкой роли** (`NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '') IS NOT NULL` — пустой или неизвестный `active_role_slug` отвергает и чтения, и записи!) на всех **17** физических таблицах: **11** коммерческих таблиц (`cns_wbs_nodes`, `cns_intercompany_contracts`, 5 `cns_estimate*`, `cns_change_orders`, 2 `cns_request*`, `cns_external_submissions`) = `DENY ALL`; **6** скоупированных субподрядных таблиц — 3 read-only (`cns_subcontractor_access`, `cns_objects`, `cns_work_orders`: только `SELECT` своего гранта/объекта/наряда, `FOR INSERT/UPDATE/DELETE` запрещены) + 3 limited-write (`cns_works` [INSERT/UPDATE только `qc_status='logged'`, 0 DELETE], `cns_ks_acts` [только `subcontract_*` в `draft|in_review`, 0 DELETE], `cns_ks_act_lines` [0 DELETE]), ограниченные `cns_subcontractor_access` и `contractor_crm_company_id`; (2) Vaulter ACL — только `/04_Фотофиксация/WO-<id>`; (3) Chatom ACL — только канал назначенного наряда; (4) `McpHub` скрывает сметные и бюджетные инструменты.
- **L2 Холдинг Dual-Projection (`cns_intercompany_contracts`, `ADR-068`):** связь Генподрядчика (Компания A) и внутреннего Субподрядчика (Компания B) в одной БД `acc_<hex>` работает через асинхронную outbox-проекцию под отдельным `SET LOCAL flexcrm.company_id = B` (0 `BYPASSRLS`): клиентская смета и маржа Генподрядчика физически отсутствуют в Компании B; `subcontract_outbound` КС-2 Компании B зеркалируется как `subcontract_inbound` в A.
- **Анти-переактирование КС-2, forward-only иммутабельность и накопительная КС-3 с НДС 22% (`ADR-069`, `L2-24`, `L3-04`):**
  - Триггер `verify_ks_items_headroom()` блокирует родительские `cns_estimate_items` строго в порядке **`ORDER BY id ASC FOR NO KEY UPDATE`** (0 дедлоков `40P01`, 0 write skew под `READ COMMITTED`) и проверяет двойной инвариант по активным статусам `{pending_sign, signed_locked, sent_edo, counterparty_signed}`: (A) `SUM(accepted_qty WHERE change_order_id IS NULL) <= qty` (`23514 CNS_CHANGE_ORDER_REQUIRED`); (B) `SUM(accepted_qty) <= qty + approved_co_delta_qty` (`23514 CNS_OVERBILLING_LIMIT_EXCEEDED`). Иммутабельность (`L2-24`): `ks_act_id` на подписанных строках неизменяем, разрешённые переносы блокируют оба заголовка (`OLD` и `NEW`), а заголовок `cns_ks_acts` защищён явным forward-only конечным автоматом (запрещающим откат `signed_locked` обратно в редактируемый статус).
  - **CO-safe ограничение на `cns_ks_act_lines`:** **`UNIQUE (company_id, ks_act_id, estimate_item_id, COALESCE(change_order_id, '00000000-0000-0000-0000-000000000000'::uuid))`** позволяет в одном акте КС-2 разделить остаток базового объёма и допработы по утверждённому `cns_change_orders`.
  - **КС-3 (логическая проекция `cns_ks_acts` `act_kind IN ('ks3','ks2_ks3_bundle')`) и атомарный рендер + 402-ФЗ Legal Hold (`L3-04`):** накопительные итоги (`cum_since_start`, `cum_since_year`, `period`) в `bigint` копейках, **НДС 22% (`2200 bps`, 425-ФЗ с `2026-01-01`)**, `net_payable = period_incl_vat - retention - advance_offset - gc_fee`. **Атомарное хранение до `signed_locked` (`L3-04`):** акт/смета остаётся в `pending_sign`/`in_approval`, пока команда рендера `office-files.templates.render_from_snapshot` (несущая обязательную `legal_hold_policy`: `repair_5y | oks_permanent | gph_50y`) не закоммитит в `apps/office-files` ревизию **и** `files.doc_legal_holds` в **ОДНОЙ атомарной транзакции** и не пришлёт идемпотентную квитанцию `files.render.completed` — только после этого запись переводится в `signed_locked` / `approved_immutable` (плюс DB-триггеры `55000 CNS_LEGAL_HOLD_402FZ` и Vaulter `NodeDeletionGuard` HTTP `423`).

---

## 3. Конвейер смет 421/пр (`AgentHub` + Univer + `KnowKit`) и Egress `Proxyma` (`ADR-060`, `ADR-070`)

```mermaid
sequenceDiagram
    participant Eng as "Estimator / AI Agent"
    participant CNS as "crm-core (Construction)"
    participant VLT as "office-files (Vaulter + Sheets)"
    participant AIG as "ai-gateway (AgentHub + Proxyma ai_pxm)"
    participant EXT as "External Service (Diadoc / SBIS / GGE / EIS)"

    Eng->>VLT: "Upload .xlsx/.gge or edit workbook (Univer 1.5.2 CF-Safe Worktree)"
    Eng->>CNS: "POST /api/v1/apps/construction/estimates/{id}/validate"
    CNS->>AIG: "Wire: analyze_smeta_421pr (bwrap --unshare-all --new-session + KnowKit mounts)"
    AIG-->>CNS: "421/pr BIM/RIM report (22% VAT, 7-dec) + Univer patch proposal -> cns_smeta_audit_runs"
    Eng->>CNS: "Approve estimate / sign KS act (stays pending until held-artifact receipt)"
    CNS->>VLT: "Wire: templates.render_from_snapshot (+ required 402-FZ legal_hold_policy)"
    VLT-->>CNS: "Atomic TX: revision + doc_legal_holds -> files.render.completed -> signed_locked / approved_immutable"

    Eng->>CNS: "Client-side UKEP CAdES sign (63-FZ) + HITL ConfirmationGate"
    CNS->>CNS: "Tx1: Lock cns_external_submissions FOR UPDATE + invoke ai_pxm.claim_send_locked_v1(...)"
    Note over CNS,AIG: "Narrow SECURITY DEFINER ai_pxm.claim_send_locked_v1 (0 raw ai_pxm grants under V6/W12); CommitLatch = 0 HTTP in TX"
    CNS->>AIG: "Wire: execute-submission (post-commit single-shot PhysicalHttpTransport, SSRF IP-pin, mTLS)"
    AIG->>EXT: "Single-shot HTTP delivery (gost-egress-gateway)"
    EXT-->>AIG: "Provider receipt OR timeout"
    AIG-->>CNS: "TX2: accepted_by_provider OR unknown_reconcile (read-only reconcile, 0 blind re-POST)"
```

Полные потоки и контракты: [`../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md`](../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md), [`../specs/contracts/06-ai-mcp-commerce-verticals-ops.md`](../specs/contracts/06-ai-mcp-commerce-verticals-ops.md).

1. **Сметы 421/пр (ред. 42/пр от 30.01.2026) + 812/пр (209/пр) & 774/пр (210/пр) + НДС 22% (`ADR-070`, `L1-27`):**
   - Exact decimal math: `ПЗ = ОЗП + ЭМ + МАТ` (`CHECK zpm <= em`), `ФОТ = ОЗП + ЗПМ`, округление коэффициентов/норм до 7 знаков, НР и СП от ФОТ, проверка актуальности КА (`<= 6 мес`, `<= 12 мес` для ПП № 223), запрет устаревших МДС `0.7/0.9`.
   - **Верифицированная граница `AgentHub` vs Региональный драйвер FlexCRM (`P0.5` + `P9.5`, `Q1`, `L1-27`):** upstream `agenthub` поставляет продуктово-нейтральный движок (`BoundedDecimal{1,7}`, интерфейс загрузчика пресетов, детерминированный валидатор `.gge` v3.01 XSD + CWE-1236, `bwrap --unshare-all --new-session`, проверяемый нейтральной фикстурой), а датированные ставки **РФ НДС 22% 2026** и пресет **`421pr_2026`** (БИМ/РИМ) поставляются строго региональным драйвером FlexCRM.
   - **`vaulter-sheets` CF-Safe Worktree (`P0.4`) и `KnowKit CatalogMountResolver` (`L1-10`):** вертикаль переиспользует `v_sheets_projection_*` (`PublishCellProjection`) и защиту CSV CWE-1236; структурные вставки строк идут через CF-Safe Worktree (сдвиг `RefRange` без фрагментации CF, Univer `#1659`). Базы СНиП/ГОСТ/ГЭСН/421/пр монтируются read-only через хост-реестр `ai.ai_catalog_mounts` строго за upstream **`CatalogMountResolver` SPI** (0 дублирования векторов).
2. **`Proxyma` (`ai_pxm`, 32 `pxm_*`) узкая операция `ai_pxm.claim_send_locked_v1` + `CommitLatch` + клиентская УКЭП (`ADR-060`, `ADR-070`, `L3-11`, `P0.8`):**
   - Подписание УКЭП (63-ФЗ, отсоединённый CAdES-BES / CAdES-X Long Type 1) выполняется строго на стороне клиента (КриптоПро Browser Plugin / DSS / HSM; закрытые ключи никогда не попадают на сервер) и верифицируется до `hitl_pending`.
   - **Атомарный Joint Claim без нарушения `V6`/`W12` (`L3-11`):** `ConstructionOwnerAuthority` внутри своей локальной транзакции блокирует `cns_external_submissions FOR UPDATE` и вызывает узкую `SECURITY DEFINER` DB-операцию **`ai_pxm.claim_send_locked_v1(...)`** (`SET search_path = pg_catalog, ai_pxm, pg_temp`, владелец `ai_gateway_owner`, `EXECUTE` выдан узко `crm_core_runtime`/`crm_core_worker` при **0 прямых прав на таблицы `ai_pxm.*`**!), которая атомарно проверяет `pxm_budgets` GCRA + 4-уровневый Circuit Breaker и выдаёт `pxm_permits('authorized')` (`tenant_key = <account_id>:<company_id>`); `CommitLatch` блокирует любой HTTP/DNS/декрипт внутри TX. Прямой доступ `crm_core_runtime` к таблицам `ai_pxm.*` остаётся запрещённым под `V6`, а вертикаль сохраняет `0` raw cross-table DML под `W12`.
   - Пост-коммитный однократный `PhysicalHttpTransport` (SSRF IP-pinning `CURLOPT_RESOLVE`, `FOLLOWLOCATION=false`, запрет `SOCKS5h`, существующие `origin_bundles`/`proxy_bundles` + `P0.8` `CURLOPT_PROXY_SSLCERT/KEY` mTLS к `gost-egress-gateway`). При таймауте/сбое статус переходит в **`unknown_reconcile`** (жёсткий запрет слепого ре-POST; только read-only сверка по `pxm_reconcile_cursors`).

### Сводка REST, Wire, Events и канонических 17 MCP-инструментов (`construction.<verb>_<noun>`, `L3-25`)
Полные схемы и единый реестр Construction (`contracts/06` §5.2 & `capabilities.json`, 17 инструментов, права `cns.*`, флаг `vert.construction.smeta_ai`): [`../specs/contracts/06-ai-mcp-commerce-verticals-ops.md`](../specs/contracts/06-ai-mcp-commerce-verticals-ops.md), [`../specs/access/04-endpoint-and-mcp-authorization-matrix.md`](../specs/access/04-endpoint-and-mcp-authorization-matrix.md).
- **REST v1:** `GET /api/v1/verticals`, `POST /api/v1/verticals/{slug}/{enable,disable}`; `/api/v1/apps/construction/{objects,requests,work-orders,works,estimates,change-orders,ks-acts,external-submissions}`.
- **Internal Wire:** `crm-core → ai-gateway` (`analyze-smeta-421pr`, `propose-smeta-repair`, `execute-submission`, `reconcile-submission`); `crm-core → office-files` (`provision-vertical-drive`, `templates/render-from-snapshot` с 402-ФЗ `legal_hold_policy`); `crm-core → comms-social` (`ensure-entity-channel`).
- **Точный канонический реестр 17 boundary-free MCP-инструментов (`construction.*`, права `cns.*`, скрыты при неактивном `slot = 'app:construction'`, `L3-25`):**
  - *Read (`7`):* `construction.list_objects` (`cns.object.view`), `construction.get_object_budget` (`cns.estimate.view`), `construction.list_work_orders` (`cns.work_order.view`), `construction.get_validation_report` (`cns.estimate.view`), `construction.get_overbilling_headroom` (`cns.ks_act.view`), `construction.search_normatives` (`KnowKit` RO `flexcrm_catalogs`), `construction.reconcile_submission` (read-only проверка `unknown_reconcile`, никогда не шлёт POST).
  - *Mutate Reversible + HITL `ConfirmationGate` 5m + `at1:` JCS 24h (`4`):* `construction.create_request_draft` (`cns.request.create`), `construction.create_work_order_draft` (`cns.work_order.create`), `construction.log_work_progress` (`cns.work.record`), `construction.assemble_ks2_draft` (`cns.ks_act.create`).
  - *Compute-Metered (`2`):* `construction.validate_estimate_421pr` (`vert.construction.smeta_ai` + `vert.construction.smeta_runs.monthly`), `construction.propose_smeta_repair` (`vert.construction.smeta_ai`, черновой патч в `vaulter-sheets`).
  - *Mutate Irreversible + Mandatory Strict HITL (`3`):* `construction.apply_smeta_repair` (`cns.estimate.edit`), `construction.approve_estimate` (`cns.estimate.approve`, + атомарный 402-ФЗ Legal Hold), `construction.submit_ks_act` (`cns.ks_act.sign`, + PG анти-переактирование `FOR NO KEY UPDATE`).
  - *External Egress + Mandatory Strict HITL (`1`):* **`construction.submit_external_package`** (`cns.external.submit` + `vert.construction.external_submit` + УКЭП `.sig` + `ai_pxm.claim_send_locked_v1` + FIDES P-T/P-F).

---

## 4. Тарифы, отраслевые роли, эталонные векторы и Release-Blocker инварианты

| Ключ `Tariffler` (`slot = 'app:construction'`) | Класс | Контроль (`exemptsSuperAdmin: false`) |
|---|---|---|
| `vert.construction.enabled` | A | Главный гейт `/api/v1/apps/construction/*`, MCP `construction.*`, очередей `vert_construction_*` |
| `vert.construction.objects.max` | B | Атомарная ёмкость в Control Plane (`PoolMode::Capacity`) |
| `vert.construction.smeta_ai` / `vert.construction.smeta_runs.monthly` | A / D | Доступ и месячная квота `AgentHub` через `Tariffler` + `ControLLM` |
| `vert.construction.external_submit` | A + GCRA | Доступ к внешнему egress + `pxm_budgets` (напр., СБИС `<= 10 req/min`) |

- **6 стартовых clone-to-customize ролей (`access.acc_roles`, `ActiveRoleGrantCondition`):** `cns_project_director` (ГИП), `cns_foreman` (прораб), `cns_pto_engineer` (ПТО), `cns_estimator` (сметчик), `cns_procurement` (снабженец → `TenantCommerce`), `cns_subcontractor_viewer` (4-контурная `RESTRICTIVE` изоляция).
- **Обязательные регрессионные сценарии Phase 09 (`P9.3..P9.7`):** эталонные расчётные векторы 421/пр БИМ (`291,126,459` коп), РИМ (`264,862,323` коп) и КС-3 НДС 22% (`74,420,000` коп `net_payable`); 50 конкурентных подписаний КС-2 на 1 `estimate_item_id` (0 переактирования, 0 `40P01`); `onDisable()` в середине процесса → `frozen_by_module_disable` + tombstone UI 0 HTTP 500 + 0 `DROP TABLE`; `onPurge()` под 402-ФЗ Legal Hold → `HTTP 423 Locked`; кросс-слойный зонд `cns_subcontractor_viewer` (REST/SQL/Vaulter/Chatom/MCP) → 0 утечек сметы/маржи; ZIP-бомба/XXE/CWE-1236; Univer CF-Safe Worktree; `Proxyma` TCP drop chaos → `unknown_reconcile` без дубликата; L2 Dual-Projection Company A ↔ B под `FORCE RLS`; 5-шаговый zero-downtime Ingress cutover в `apps/vertical-construction`.
- **Release-Blocker инварианты ([`../specs/safety/02-domain-security-and-ai-invariants.md`](../specs/safety/02-domain-security-and-ai-invariants.md)):** 6 CI-гейтов Zero-Core-Pollution; 100% `ENABLE+FORCE RLS` + `RESTRICTIVE` для субподрядчика + `REVOKE TRUNCATE`; `StateMachine::fire` (`#2`); 0 `float` (`#41`/`I-10`); KS-2 trigger (`ORDER BY id ASC FOR NO KEY UPDATE`) + CO-safe `UNIQUE`; KS-3 НДС 22%; узкая `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1` + `CommitLatch` (0 I/O в TX, `I-4`) + клиентская УКЭП + 0 ре-POST из `unknown_reconcile`; атомарный render + 402-ФЗ Legal Hold перед `signed_locked` (HTTP `423`); шаблоны процессов строго `draft` (`#23`); 0 runtime DDL и 0 `DROP TABLE`.

---

## 5. Закрытие открытых вопросов Pre-Research (100% закрыто)

| Исходный открытый вопрос | Принятое решение и закрепление |
|---|---|
| 1. `VerticalModuleContract` на `packman-modules`, граница `Smart Process` vs `vert_<slug>`, модель 421/пр, `AgentHub` + `Proxyma` | Закрыто в [`ADR-060`](../decisions/07-ai-mcp-rag-egress.md) и [`ADR-067`–`ADR-070`](../decisions/09-verticals-calendar-attendance.md): композиция без `extends ExtensionPlugin`, 0 runtime DDL/`DROP TABLE`, 7-критериальная рубрика, **17 физических таблиц `vert_construction`** (`16` базовых доменных + `cns_subcontractor_access`: `11` коммерческих hard-denied + `6` субподрядных; отдельно **4 логические проекции**: `cns_ks3_certificates`, `cns_daily_logs`, `cns_smeta_audit_runs`, `cns_material_balances`), апгрейд `AgentHub` 22%/БИМ/РИМ (нейтральное ядро + региональный драйвер FlexCRM), `ai_pxm.claim_send_locked_v1` + клиентская УКЭП |
| 2. Переиспользование `DynamicProcesses` и `WakeupDriver` для заявок/нарядов | Закрыто в [`ADR-067`](../decisions/09-verticals-calendar-attendance.md) и [`../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md`](../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md): черновые шаблоны (`#23`), заморозка `frozen_by_module_disable` + отмена `tasks.sys_wakeups` при `onDisable()` |
| 3. `KnowKit` `CatalogMountResolver` SPI для СНиП/ГОСТ/ГЭСН и прогрессивный MCP | Закрыто в [`ADR-058`](../decisions/07-ai-mcp-rag-egress.md), [`ADR-070`](../decisions/09-verticals-calendar-attendance.md) и [`../specs/access/04-endpoint-and-mcp-authorization-matrix.md`](../specs/access/04-endpoint-and-mcp-authorization-matrix.md): официальные SPI `CatalogMountResolver` + `EvidenceAclChecker` (cross-DB метаданные `ai.ai_catalog_mounts`), ровно 17 2-сегментных инструментов `construction.<verb>_<noun>` строго по `slot='app:construction'` ∩ `active_role_id` |
| 4. `vaulter-sheets` projection builder, DOCX/PDF формы КС-2/КС-3 и Legal Hold | Закрыто в [`ADR-069`, `ADR-070`](../decisions/09-verticals-calendar-attendance.md) и [`../specs/safety/03-upstream-packages-pr-blueprint.md`](../specs/safety/03-upstream-packages-pr-blueprint.md) (`P0.4`): готовый `PublishCellProjection` + новый CF-Safe Worktree helper, `DocumentTemplates` по Wire вне TX с атомарным 402-ФЗ `legal_hold_policy` до `signed_locked`, host `files.doc_legal_holds` + upstream `NodeDeletionGuard` HTTP `423` |
| 5. Тарификация `app:construction` и мост КС-2/КС-3 → `Billium`/`AiFina` | Закрыто в [`ADR-063`, `ADR-065`](../decisions/08-billing-commerce-aifina.md) и [`ADR-069`](../decisions/09-verticals-calendar-attendance.md): `slot='app:construction'` (`objects.max` Class B, `smeta_runs.monthly` Class D), опциональный экспорт подписанных КС-2/КС-3 (НДС 22%) в `Billium`/`AiFina` без кросс-схемных FK |
