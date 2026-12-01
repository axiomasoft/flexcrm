# Phase 06 — Плагинный Access (`AzGuard`), Динамические Роли, 4-Контурный FLS и Модульные Per-Seat Тарифы (`EntitlementSnapshot v2` + `TariffPriceCalculator`)

> **Директория фазы:** `plan-new/phases/phase-06-access-fls-and-modular-tariffs/`
> **Статус:** Механический пакет исполнения роя (`ADR-N37`) · **100% соответствие [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md)** и **[`plan-new/specs/S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md`](file:///home/vostrikov/projects/flexcrm/plan-new/specs/S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md)**.
> **Входная граница фазы:** `E5.5` (завершена Phase 05 — Платформенное кольцо Ядра: `Settings`, `EntityDirectory`/`EntityAuthority`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`).
> **Выходная граница фазы:** Разблокирует `Phase 07` (`E7.1..E7.5`, полировка модулей CRM + MCP) и `Phase 08` (`E8.1..E8.4`, полировка `apps/files` `Vaulter*`).

---

## 1. Цель фазы и закрываемые архитектурные решения

Phase 06 заменяет жёстко зашитый каталог ролей, заглушку `pre_billing_stub` и монолитные тиры `solo/smb_pro/enterprise` на промышленный 7-контурный движок авторизации и модульный per-seat биллинг без единого `float`, без обхода `AppSeat` для владельца и без вендорных миграций (`S21`):

$$\text{EffectiveAccess} = \text{Identity} \cap \text{AccountTariff} \cap \text{UserAppSeat} \cap \text{OrgMembership} \cap \text{SingleActiveRole} \cap \text{ResourceACL} \cap \text{FLS}$$

| ADR / CF / Инвариант | Что реализуется в Phase 06 | Карточки |
|---|---|---|
| `ADR-N16`, `ADR-N17` | Ликвидация `SystemRoleCatalogDefinition`, хардкода `'company_owner'`/`'company_admin'`, `#[SuperAdmin]` и ссылок на вертикали/`aifina` в ядре; AOT-компиляция `PermissionCatalogContributor` (`bootstrap/cache/access_catalog.php` `~0.1 мс`) поверх `AzGuard\Contracts\Sources\ProvidesPermissions` | `E6.1`, `E6.6` |
| `ADR-N18` | Реализация всех 8+ живых SPI `AzGuard\*`, динамических пользовательских ролей на `ltree` и ресурсах (`EntityRef` + stage scoping), единственной активной роли (`\|active_roles\| = 1`), `AntiEscalationPolicyGuard` (Poset), DB-триггера Anti-Lockout и Redis-кэша 4 эпох в `{authz:<accountId>}` + `access.verify_epoch_fence_v1` | `E6.2`, `E6.6` |
| `ADR-N19` | 4-контурный FLS (`FieldPolicyEnforcer` + `LeakproofQueryCompiler`): Read (`Hidden`/`Masked`), Write (отказ в `Tx0` до чтения БД), Query Anti-Oracle (`filter`/`sort`/`groupBy`/`SavedViews`/FTS `entity_field_search_index`), Export/Print/MCP/RAG (курсор по 500 строк + постраничный `verify_epoch_fence_v1`) | `E6.3`, `E6.6` |
| `ADR-N20`, `ADR-N21`, `ADR-N23`, `CF-11`, `CF-12` | Тарифный каталог v2 (`plan:base`, `app:*`, `addon:*`, `pack:*`), компактный Ed25519 `EntitlementSnapshot v2` (`< 16 KiB`), единственная tenant-таблица `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps` с `custody_proof`, сериализованная выдача и `transferAppSeat` (`10/10` без deadlock `40P01` и 0 мс окна `9/10`), 14-дневный `grace_over_quota` → `blocked_over_quota` (`0` удалённых данных) | `E6.4`, `E6.6` |
| `ADR-N22`, `ADR-N24`, `ADR-N33`, `CF-22` | `TariffPriceCalculator` на `Brick\Math\BigRational` (0 `float`, co-terming, посекундная прорация, знаковый метод Гамильтона с `floor -> -∞`, 3-уровневый tie-break, НДС 22%/149-2-26/УСН 5%/7%, Multi-Seller расщепление, 15-мин `quote_jcs_hash`), оркестрация `Tariffler` + `Commerz` (без `commerz-subscriptions`) + `Billium` (54-ФЗ, УПД 5.03 / УКД 5.02, `SubledgerJournalReadyV1` → `iFina`) + `ControLLM` (`pack:ai_credits_1m`) | `E6.5`, `E6.6` |
| `ADR-N03`, `ADR-N04`, `ADR-N30`, `ADR-N31`, `CF-09`, `CF-10`, `S00–S18`, `S21` | Единые `*Action`/`*Query` на `OperationPipeline` (`#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`), 0 точек в именах MCP, заголовки `FlexCrm-*` (без `X-`), 2-фазный `ConfirmationGate` (`at1:`), сквозной 7-контурный security suite | `E6.6` |

---

## 2. Граф исполнения Phase 06 (`E6.1` .. `E6.6`)

> **Дисциплина интеграции (`06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md` §2):** логический DAG допускает ветвление после `E6.2` (`E6.3` и `E6.4 -> E6.5`), однако в монорепозитории `/home/vostrikov/projects/flexcrm` интеграция в `main` идёт строго последовательно (`parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA`) в порядке **`E6.1 → E6.2 → E6.3 → E6.4 → E6.5 → E6.6`** во избежание конфликтов `composer.lock`, `architecture/manifests/*.json` и `tenant-migrations.json`.

```mermaid
flowchart LR
    E55["E5.5 (Phase 05)"] --> E61["E6.1\nPluggable Permission Catalog\n& Remove Hardcoded Roles/Verticals"]
    E61 --> E62["E6.2\nAzGuard 8+ SPI, Custom Roles (ltree/res),\nSingleActiveRole, Anti-Lockout & 4-Epoch Redis"]
    E62 --> E63["E6.3\n4-Contour FLS Enforcer,\nAnti-Oracle Query & Export Recheck"]
    E62 --> E64["E6.4\nTariff Catalog v2, Snapshot v2 (<16 KiB),\nacc_app_seat_assignments, Transfer 10/10 & 14d Grace"]
    E64 --> E65["E6.5\nTariffPriceCalculator (brick/math, Hamilton),\nVAT 22%, Commerz + Billium + ControLLM"]
    E63 --> E66["E6.6\nAccess/Tariffs/Billing Operations, MCP Tools\n& 7-Contour Security Acceptance Suite"]
    E65 --> E66
```

---

## 3. Реестр карточек Phase 06

| ID | Файл карточки | Клетка / Модули | Зависимости | Primary Executor | Independent Reviewer (`executor != reviewer`) |
|---|---|---|---|---|---|
| **`E6.1`** | [`E6.1-pluggable-permission-catalog-and-remove-hardcoded-roles-verticals.md`](E6.1-pluggable-permission-catalog-and-remove-hardcoded-roles-verticals.md) | `modules/crm/Access`, `modules/central/Entitlements` | `E5.5` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E6.2`** | [`E6.2-azguard-custom-roles-ltree-resource-scopes-active-role-and-antilockout.md`](E6.2-azguard-custom-roles-ltree-resource-scopes-active-role-and-antilockout.md) | `modules/crm/Access` | `E6.1` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E6.3`** | [`E6.3-four-contour-fls-enforcer-anti-oracle-query-and-export-recheck.md`](E6.3-four-contour-fls-enforcer-anti-oracle-query-and-export-recheck.md) | `modules/crm/Access`, `packages/runtime` | `E6.2` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` |
| **`E6.4`** | [`E6.4-modular-tariff-catalog-v2-snapshot-v2-app-seats-transfer-and-14d-grace.md`](E6.4-modular-tariff-catalog-v2-snapshot-v2-app-seats-transfer-and-14d-grace.md) | `modules/central/Entitlements`, `modules/crm/Access` | `E6.2` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` |
| **`E6.5`** | [`E6.5-tariff-price-calculator-brick-math-hamilton-vat-billium-and-controllm.md`](E6.5-tariff-price-calculator-brick-math-hamilton-vat-billium-and-controllm.md) | `modules/central/{Entitlements,Billing,AiMetering}` | `E6.4` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E6.6`** | [`E6.6-access-tariffs-billing-operations-mcp-and-7contour-security-suite.md`](E6.6-access-tariffs-billing-operations-mcp-and-7contour-security-suite.md) | `apps/{central,crm}`, `modules/{central,crm}/*` | `E6.3, E6.5` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (xhigh)` |

---

## 4. Сквозные инварианты фазы (Hard Stop Criteria)

1. **Zero Hardcoded Roles & Verticals in Core:** `0` упоминаний `SystemRoleCatalogDefinition`, `'company_owner'`, `'company_admin'`, `CnsSubcontractorViewer`, `#[SuperAdmin]`, `cns.*`, `construction.*`, `hospitality.*`, `aifina.*` внутри `modules/crm/Access/src/`.
2. **Zero Vendor Migrations (`S21`):** `auto_load_migrations = false` для `azguard`, `tariffler`, `commerz`, `billium-core`, `controllm`; ни одной таблицы из `vendor/` не мигрируется автоматически; `commerz-subscriptions` запрещён.
3. **PG 19 RLS & GUC Discipline (`S07–S09`, `CF-06..CF-08`):** каждая новая таблица в `acc_<hex>` (`access.*`) и `flexcrm_control` (`entitlements.*`, `billing.*`, `ai_metering.*`) имеет `ENABLE + FORCE ROW LEVEL SECURITY`, 4 раздельные политики (`SELECT`/`INSERT`/`UPDATE`/`DELETE`) через `RlsPolicyBuilder` с `(SELECT current_setting('flexcrm.*', true))` (`InitPlan`), `0` `FOR ALL`, `0` `app.*`, `0` `BYPASSRLS` у `runtime`/`worker`, `0` сессионных `pg_advisory_lock`.
4. **Zero `float` in Money/Quantities (`ADR-N22`):** в `modules/central/Billing` все расчёты ведутся строго на `Brick\Math\BigRational` → `Brick\Math\BigInteger` (копейки), проходят все 6 золотых векторов `GV-01..GV-06` с `0` коп. дрейфа.
5. **Ring 0 Purity (`S17`):** изменения в `packages/runtime` (карта `E6.3`) не содержат ни одного продуктового литерала (`flexcrm`, `company_id`, `vaulter`, `comms`, `cns`, `aifina`).
6. **Exit Gate Phase 06:** `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate-phase06.json` зелёный, 100% тестов выполнены (`0` skipped/incomplete), PHPStan L8/L9 `0` ошибок, Deptrac 3.0 `0` нарушений, `naming-lint` `0` нарушений.
