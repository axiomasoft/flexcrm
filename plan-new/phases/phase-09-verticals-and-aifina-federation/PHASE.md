# Phase 09: `VerticalHost` SDK, нативные вертикали `Construction` и `Hospitality`, федерация `iFina` (`aifina`) и контур внешних приложений (`E9.1` .. `E9.5`)

> **Директория в плане:** `plan-new/phases/phase-09-verticals-and-aifina-federation/`
> **Конституционная основа:** `plan-new/DECISIONS.md` (`ADR-N01..N04`, `ADR-N07..N09`, `ADR-N11..N12`, `ADR-N16..N24`, `ADR-N30..N32`, `ADR-N34..N35`; закрытие конфликтов `CF-01..CF-12`, `CF-14`, `CF-19`, `CF-22`), `plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`, `plan-new/domains/08-vertical-host-construction-hospitality-and-aifina-federation.md`, `plan-new/examples/aifina/AiFinaFederatedManifest.php`.
> **Входные зависимости фазы:** `E7.3` (Workflows/Automation), `E7.4` (Calendar/Attendance), `E7.5` (Commerce), `E8.4` (`apps/files` Templates + 23 MCP-тула).
> **Выходной потребитель фазы:** `E10.1` (`modules/ai/McpHub` Stateless Server, Progressive Discovery и 5D Narrowing).

---

## 1. Архитектурная цель Phase 09

Phase 09 переводит расширяемость FlexCRM из статического ядра в промышленную трёхуровневую платформу (`app-manifest.v2.schema.json`), единую для:
1. **Tier 1 (`blueprint_pack`)** — 0 строк PHP, 0 DDL (`SmartProcesses`, `Boards`, `Automation`, `Typst`).
2. **Tier 2 (`native_vertical`)** — 1st-party вертикали в `modules/verticals/<Vertical>` (`FlexCrm\Verticals\<Vertical>\`, `flexcrm/vertical-<slug>`) со схемами `vert_<slug>` в Golden Template (`0` runtime DDL, строгая композиция поверх `Packman\*` без `extends`, `4 PERMISSIVE + 4 RESTRICTIVE` `InitPlan` `FORCE RLS`, `0` cross-schema FK, `0 float`). Эталоны: **`Construction`** (`421/пр`, КС-2/КС-3, ФНС `691@`, `app:construction` + `app:construction_external`) и **`Hospitality`** (PG 19 `WITHOUT OVERLAPS` + частичный `EXCLUDE USING gist`, фолио, MCP Apps `ui://`).
3. **Tier 3A (`external_app`, `trust_tier = first_party_sibling`)** — бесшовная интеграция 1st-party системы **`iFina`** (тех. slug `aifina`, `app_code: axiomasoft.aifina`, слот `app:accounting`, `OrderGroup #1`) на собственной изолированной БД PostgreSQL под **единой оболочкой FlexCRM** (`AppPlacements`, OAuth 2.1 + RFC 8707/8693 Ed25519 SSO, внешние `EntityRef` в `integration.aifina_entity_links`, сохранённый N−1 `AiFinaExportPort` pull/ack сч. 62 поверх `integration.aifina_sync_intents`, снятие бана `aifina` в `CanonicalToolRegistry.php:21` для лицензированных мест и закреплённые `schema_sha256` MCP-инструменты `aifina_*`).
4. **Tier 3B (`external_app`, `trust_tier = verified_partner`)** — унифицированный защитный периметр внешних партнёрских приложений (OAuth 2.1 + PKCE + RFC 8707, `Proxyma` anti-SSRF & 152-ФЗ egress, Standard Webhooks 1.0 с dual-window ротацией, серверный 4-контурный FLS на SDUI/вебхуках и закреплённый MCP-шов с `always_confirm` и `Taint Lattice`).

---

## 2. Граф исполнения Phase 09 (DAG) и дисциплина интеграции

> **Дисциплина монорепозитория:** для исключения конфликтов `composer.lock`, `architecture/manifests/tenant-migrations.json` и `bootstrap/cache/verticals.php` все карточки Phase 09 интегрируются в `main` строго последовательно (`parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA`).

```mermaid
flowchart LR
    E73["E7.3 Workflows"] --> E91
    E75["E7.5 Commerce"] --> E91
    E84["E8.4 Files/Typst"] --> E91
    E74["E7.4 Calendar"] --> E93

    E91["E9.1 VerticalHost SDK\napp-manifest.v2 · mod.* RLS\nAppPlacements · ComplianceSuite"]
    E92["E9.2 Construction\nvert_construction · 421/пр\nКС-2/КС-3 · external · MCP"]
    E93["E9.3 Hospitality\nvert_hospitality · WITHOUT OVERLAPS\nEXCLUDE gist · Folio · ui:// MCP"]
    E94["E9.4 iFina (aifina)\nUnified Shell · AppPlacements\nN-1 ExportPort · Unban MCP"]
    E95["E9.5 External Apps Tier 3B\nOAuth 2.1 · Proxyma · Webhooks 1.0\nFLS SDUI · Pinned MCP Seam"]

    E91 --> E92
    E91 --> E93
    E92 --> E94
    E94 --> E95
    E93 --> E101["E10.1 McpHub (Phase 10)"]
    E95 --> E101
```

---

## 3. Реестр карточек Phase 09

| ID | Карточка | Клетка / Слой | Зависимости | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) |
|---|---|---|---|---|---|
| **`E9.1`** | `E9.1-vertical-host-sdk-app-manifest-v2-app-placements-and-compliance-suite.md` | `modules/crm/VerticalHost`, `packages/{sdk,kernel,runtime,testing}`, `contracts/_shared`, `tools/{phpstan,deptrac}` | `E7.3, E7.5, E8.4` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (high)` |
| **`E9.2`** | `E9.2-native-vertical-construction-421pr-ks2-ks3-per-seat-and-mcp.md` | `modules/verticals/Construction` | `E9.1` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| **`E9.3`** | `E9.3-native-vertical-hospitality-pms-without-overlaps-per-seat-and-mcp.md` | `modules/verticals/Hospitality` | `E9.1, E7.4` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E9.4`** | `E9.4-aifina-first-party-sibling-unified-shell-placements-n1-cursor-and-mcp.md` | `modules/central/Billing`, `modules/crm/{Commerce,VerticalHost}`, `modules/ai/McpHub` | `E9.2` | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E9.5`** | `E9.5-external-app-oauth21-proxyma-webhooks-fls-and-pinned-mcp-seam.md` | `modules/crm/VerticalHost`, `modules/ai/ExternalEgress` | `E9.4` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |

---

## 4. Незыблемые инварианты фазы (Hard Stop Rules)

1. **Zero Runtime DDL:** `InstallAppAction` и `UpgradeAppAction` исполняются под `crm_core_runtime` (0 `CREATE`/`ALTER`/`DROP`), только DML и 3-way SHA-256 сидинг в `mod.seeded_artifacts`.
2. **Единственная таблица мест (`CF-11`):** пофамильные места хранятся **исключительно** в `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps`; запрещены `mod.app_seat_assignments` и `org.mod_vertical_seat_assignments`. В каждом манифесте `licensing.owner_bypass_forbidden === true`.
3. **Строгая изоляция слоёв:** 0 `extends Packman\*` / `extends FlexCrm\Modules\*` в вертикалях; 0 `Vertical -> Vertical` и 0 `Core -> Vertical` импортов; 0 строковых литералов `'cns_object'`, `'vertical_object'`, `'vertical_record'`, `'cns.*'` в ядре (`ForbidVerticalInheritanceAndCrossImportRule` `->nonIgnorable()` + Deptrac 3.0 `--report-uncovered --fail-on-uncovered`).
4. **PG 19 RLS и точность данных:** строго GUC `flexcrm.*` (0 `app.*`), `4 PERMISSIVE + 4 RESTRICTIVE` `InitPlan` `FORCE RLS` на всех `vert_<slug>.*`, `4 PERMISSIVE` `InitPlan` `FORCE RLS` на всех `mod.*` и `integration.*`, 0 cross-schema FK, 0 `float`/`money` (`bigint` копейки + `numeric(18,6)` + `brick/math` Гамильтон НДС 22%).
5. **Wire & MCP:** Wire-заголовки строго `FlexCrm-*` (0 `X-`), убывающий бюджет `WireDeadlineBudget` (`>= 201ms` caller / `>= 151ms` receiver), MCP-имена строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (0 точек, `<= 64` симв.).
6. **`iFina` (`CF-22`):** 0 прямых подключений к БД `iFina`, весь обмен через `Proxyma` (`aifina_mtls_sibling`), N−1 `AiFinaExportPort` сохранён поверх `integration.aifina_sync_intents`, бан `aifina` снят из `CanonicalToolRegistry.php:21` строго при 5-контурном допуске с `app:accounting` и закреплённым `schema_sha256`.

---

## 5. Финальный гейт закрытия Phase 09

Фаза считается завершённой только при `exit 0` всех 12 тестов `VerticalComplianceSuite` (0 skipped/incomplete), зелёном PHPStan L8/L9 + Deptrac 3.0 и прохождении `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate-p09.json`.
