# Phase 04 — Миграции PG 19, 4-командный InitPlan RLS, Атомарный Rector-нейминг, Консолидация `*Problem` и Выселение Контроллеров из `Infrastructure/` (`E4.1`..`E4.5`)

> **Конституционный статус:** Фаза исполняется строго последовательно поверх закрытой `Phase 03` (`E3.4`) в соответствии с [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (`ADR-N02`–`ADR-N04`, `ADR-N08`–`ADR-N10`, `ADR-N34`, `ADR-N37`; `CF-02`–`CF-12`, `CF-21`, `CF-22`; `S00`–`S21`) и мастер-графом [`plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](file:///home/vostrikov/projects/flexcrm/plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md).
> **Базовый срез кода:** `HEAD = 47ff495` (после завершения `Phase 00..03`).
> **Дисциплина интеграции:** `parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA` (`E4.1 -> E4.2 -> E4.3 -> E4.4 -> E4.5`).

---

## 1. Цель и инварианты выхода Phase 04

1. **Единый миграционный DAG (`E4.1`):**
   - Канонический манифест `architecture/manifests/tenant-migrations.json` + схема `architecture/schemas/tenant-migrations.schema.json` (`target_pg_major: 19`, журнал `meta.schema_migrations`, 4 топологические фазы `bootstrap_meta -> kernel_infra -> core_cells -> vertical_packs`).
   - 3-уровневый запрет `public.migrations` (`V3`), `SECURITY DEFINER` API журнала миграций (`meta.list_applied_migrations_v1()`, `meta.record_migration_applied_v1()`), `public.tenant_binding`, 9-шаговый `flexcrm:template:build {version}` с Ed25519-подписанным `SchemaDigestCalculator` и отработкой Fleet Waves (`Expand -> Validate -> Contract`).
2. **PG 19 4-policy InitPlan RLS и ремонт проблемных миграций (`E4.2`):**
   - Консолидация всех tenant-миграций на запечатанный `FlexTenantMigration` (`getConnection(): ?string = null`) и 4-командный `RlsPolicyBuilder` с некоррелированным `(SELECT NULLIF(pg_catalog.current_setting('flexcrm.*', true), '')::uuid)` (`InitPlan`, `CF-07`, `CF-08`).
   - Закрытие конфликта двух `CREATE TABLE ai.ai_catalog_mounts` (`CF-21`, `2026_07_06_000002` + `2026_12_01_000001`, фикс `seed = 7102` в `ai.rag_fence_source_binding()`), ремонт `AuditSchema` V1 (`feed_owner`, PG 19 `GRANT MAINTAIN`, `SECURITY DEFINER` `prevent_worm_mutation_v1()`, `ensure_partition_v1()`, `assert_partition_detachable_v1()`) и синхронизация `data-ownership.json` + `cells.json`.
3. **Атомарный Rector-нейминг, сплит `DynamicProcesses` и N−1 `security_invoker` views (`E4.3`):**
   - Переименования модулей без тавтологий (`GlobalIdentity -> Identity`, `SaasBilling -> Billing`, `OrgStructure -> Organization`, `Crm -> Sales`, `TenantCommerce -> Commerce`, `OfficeCollab -> Collab`), сплит `DynamicProcesses -> SmartProcesses + Workflows`, выравнивание Composer-имён (`flexcrm/app-*`, `flexcrm/mod-*`, `flexcrm/vertical-*`), схем и таблиц с транзакционными `VIEW WITH (security_invoker = true)`, GUC `flexcrm.*`, ключей прав, тарифов и MCP-тулов без точек (`CF-09`, `CF-12`).
4. **Консолидация 54 `*Problem`/`*Exception` и чистые ролевые интерфейсы (`E4.4`):**
   - Схлопывание 32 классов ошибок модулей/вертикалей в `FlexChassis\Kernel\Problem\DomainProblem` + фабрики `src/Domain/Problems/<Module>Problems.php` и единый `ProblemProjector` (`ADR-N04`), с сохранением 22 исключений Кольца 0 в `packages/*` (`S17`).
   - Ликвидация суффиксов `*Port` (150 в модулях + 1 фикстура; 6 в `packages/kernel` с удалением дубля `Ports\TariffGatePort`), `*Interface` (8 в модулях + 10 в `packages/*`) и `*Contract` (6), с сохранением вендорных FQCN (`.private-vendor/*`) и N−1 `class_alias` `AiFinaExportPort`.
5. **Выселение 21 контроллера, 8 HTTP Request, 7 route-файлов и 10+2 MCP-контрибьюторов из `Infrastructure/` (`E4.5`):**
   - Перенос бизнес-обработчиков в `Application/{Actions,Queries}/*` с `#[\NoDiscard] execute(...)` и атрибутами `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` (`OperationPipeline` + `ManifestCompiler`), выделение Data-Plane стриминга в `Presentation/Streaming/`, удаление ручных `FormRequest`, ручных route-файлов и всех статических `*McpToolContributor` / `*McpContributor`.

---

## 2. DAG и матрица карточек Phase 04

```mermaid
flowchart LR
    P03["Phase 03 (E3.4 Done)"] --> E41["E4.1\nDAG tenant-migrations.json\nmeta.schema_migrations & Template Digest"]
    E41 --> E42["E4.2\n4-Policy InitPlan RLS\nai_catalog_mounts & AuditSchema V1"]
    E42 --> E43["E4.3\nRector Module/Schema/GUC/MCP Renames\n& security_invoker N-1 Views"]
    E43 --> E44["E4.4\n54 *Problem -> DomainProblem\n& Clean Role Interfaces (-Port/-Interface)"]
    E44 --> E45["E4.5\nEvict 21 Infrastructure Controllers,\n8 Requests, 7 Routes & 10+2 MCP Stubs"]
    E45 --> P05["Phase 05 (E5.1)"]
```

| ID | Зависимости | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) | Ключевой гейт выхода |
|---|---|---|---|---|
| **`E4.1`** | `E3.4` | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (xhigh)` | `ManifestValidator` + `flexcrm:template:build` + `CatalogVerifier V1–V8` |
| **`E4.2`** | `E4.1` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `RlsMigrationCollector` + `RoleMatrixVerifier` (0 `LIMIT 1`) + `ai.ai_catalog_mounts` |
| **`E4.3`** | `E4.2` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | Rector `--dry-run` 0 diff + `tools/bin/naming-lint` + `oasdiff` N−1 |
| **`E4.4`** | `E4.3` | `agy/gemini-4-hydrogen-medium` | `codex/gpt-6.2-astra (high)` | `NoRawProblemExceptionRule` (PHPStan L8/L9, 0 baseline) + `NL-PHP-006` |
| **`E4.5`** | `E4.4` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `NoControllerInInfrastructureRule` + `flex:manifest:compile --check` + `McpOperationParityTest` |

---

## 3. Зафиксированный пробел источников (Read-Scope Constraint)

> **[GAP NOTICE — STRICT READ-ONLY 4 FILES]:** В данном проходе разрешено чтение только `DECISIONS.md`, `06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`, `S02-NAMING-AND-MECHANICAL-RENAME-MAP.md` и `05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md`.
> - Все **54** `*Problem.php`/`*Exception.php`, все **21** контроллер (+ 8 Request, 7 route-файлов, 10+2 MCP-контрибьюторов) и все **150+6 `*Port` / 18 `*Interface` / 6 `*Contract`** присутствуют поимённо в `S02` Таблицах 3, 4 и 5.1 и приведены в `E4.3`–`E4.5` на 100%.
> - Полный поимённый реестр всех **64 файлов миграций** и содержимое каталога `examples/` (кроме упомянутого в `S02` `plan-new/examples/modules/SalesProblems.php`) находятся в непрочитанных документах `plan-new/artifacts/03-head-47ff495-migrations-and-composers.md`, `plan-new/specs/S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`, `plan-new/specs/S06-*.md` и `plan-new/examples/migrations/`. В `E4.1` и `E4.2` приведены только дословно подтверждённые пути и количественные группы из `05-RELIABILITY` §4 и `S02` §2, а недостающие имена файлов явно помечены как `[GAP: resolve from S03 & 03-head-47ff495-migrations-and-composers.md]` без выдумывания путей.
