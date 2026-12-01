# Phase 05: Платформенное кольцо Ядра (`Settings`, `EntityDirectory` + `EntityAuthority` + `Messenger` 4-state, `SavedViews` + `WakeupEngine`, `Projects` Principal-Group URN + `Boards` LexoRank, `SmartProcesses` `ConstructorSDK`)

> **Верховные источники истины:** [`plan-new/DECISIONS.md`](../../DECISIONS.md), [`plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](../../06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md), [`plan-new/domains/03-core-platform-settings-entities-views-projects-boards-constructors.md`](../../domains/03-core-platform-settings-entities-views-projects-boards-constructors.md), [`plan-new/specs/S01-CORE-SDK-PHP-CONTRACTS.md`](../../specs/S01-CORE-SDK-PHP-CONTRACTS.md).
> **Предусловие фазы:** Завершена `Phase 04` (`E4.5`), в репозитории функционируют `packages/sdk` (`FlexCrm\Sdk\`, 0 I/O), `OperationPipeline` + `ManifestCompiler`, DAG `architecture/manifests/tenant-migrations.json` + `FlexTenantMigration` + `RlsPolicyBuilder`, `DomainProblem` + `ProblemProjector`, 2-уровневая раскладка `modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}` и разведённые клетки `apps/{central,crm,files,messenger,feed,ai}`.
> **Выход в следующую фазу:** Карточка `E5.5` разблокирует `Phase 06` (`E6.1` — плагинный `Access`, `AzGuard`, 4-контурный FLS и модульные per-seat тарифы).

---

## 1. Назначение фазы и архитектурные инварианты

Phase 05 строит единое платформенное кольцо клетки `apps/crm` (6 модулей: `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`) и связывает его межклеточным барьером `EntityAuthority` с `apps/messenger` (`Messenger` 4-state binding) и `apps/files` / `apps/feed` (`ProjectSpaces` Principal-Group URN).

### Замороженные законы (`DECISIONS.md` / `ADR-N11..N15` / `ADR-N28`):
1. **Изоляция схем (`CF-06`):** Схемы `sys.*`, `core.*`, `crm_platform.*` запрещены. Ровно 1 схема на модуль в `acc_<hex>`:
   - `Settings` → `settings`
   - `EntityDirectory` → `entities`
   - `SavedViews` → `views`
   - `Projects` → `projects`
   - `Boards` → `boards`
   - `SmartProcesses` → `smart_process`
   *(Смежная зависимость по `ADR-N15`/`CF-18`: производственный календарь принадлежит модулю `Calendar` в схеме `calendar.work_calendars` и читается через чистый контракт `FlexCrm\Sdk\Constructor\WorkCalendarReader`.)*
2. **PG 19 RLS и транзакции (`S07`, `S08`, `S09`, `CF-07`, `CF-08`):**
   - Таблицы принадлежат `crm_core_owner` (в `messenger` — `messenger_owner`), DDL через `crm_core_migrator` в DAG `tenant-migrations.json`, HTTP-рантайм — `crm_core_runtime`, воркеры — `crm_core_worker` (0 `BYPASSRLS`).
   - 100% таблиц имеют `ENABLE` + `FORCE ROW LEVEL SECURITY` и ровно 4 раздельные политики (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) через `RlsPolicyBuilder` с `(SELECT current_setting('flexcrm.*', true))` (`InitPlan`).
   - Запрещены: префикс `app.*`, `FOR ALL`, cross-schema FK, `pg_advisory_lock`, PG `LISTEN/NOTIFY`, runtime `ALTER TABLE` / `CREATE INDEX`.
3. **Wire RPC & `WireDeadlineBudget` (`CF-10`, `CF-14`):**
   - URL: `POST /internal/v1/<domain>/<resource>/<kebab-action>`, заголовки строго `FlexCrm-*` без `X-`, HMAC-SHA256 подпись всех 2xx/4xx/5xx ответов.
   - Убывающий бюджет без `clamp(30, 150)`: вызывающая сторона допускает вызов при остатке `>= 201ms`, принимающая сторона принимает при `>= 151ms` (`150ms` зарезервировано на накладные расходы/подпись/локальный откат).
4. **CQRS, Нейминг, MCP и Realtime (`CF-04`, `CF-05`, `CF-09`, `CF-13`, `CF-19`):**
   - Мутации: `*Action::execute(*Input $in, OperationContext $ctx): *Output` (`#[\NoDiscard]`). Чтение: `*Query::execute(...)` (`#[\NoDiscard]`).
   - Чистые ролевые имена интерфейсов в `Domain/Contracts/` без суффиксов `*Port`/`*Interface`.
   - Имена MCP строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (0 точек), AOT-генерация из `#[ExposeMcp]`, 2-фазный `ConfirmationGate` для `[HITL]`.
   - Единственный production WS-брокер — Laravel Reverb (`:8081`) + Redis Streams/pub-sub + Outbox intents (`S04`, `S06`).

---

## 2. Порядок исполнения и матрица зависимостей (Sequential Merge Discipline)

Внутри `/home/vostrikov/projects/flexcrm` задачи интегрируются строго последовательно (`parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA`) во избежание конфликтов `composer.lock`, `architecture/manifests/*.json` и DAG миграций:

```text
E4.5 (Phase 04)
 └──▶ E5.1 (Settings: 7-level cascade, PAE secrets, Redis {cfg:<accountId>})
       └──▶ E5.2 (EntityDirectory + EntityAuthority Wire batch + Messenger 4-state binding)
             └──▶ E5.3 (SavedViews + WakeupEngine extraction from Tasks)
                   └──▶ E5.4 (Projects Principal-Group URN + Boards LexoRank Base-62)
                         └──▶ E5.5 (SmartProcesses ConstructorSDK + CardLayout + Leakproof sidecar)
                               └──▶ E6.1 (Phase 06)
```

| ID | Карточка | Владеющие модули / схемы | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) |
|---|---|---|---|---|
| `E5.1` | [`E5.1-core-settings-module-7level-cascade-pae-secrets-and-redis-cache.md`](E5.1-core-settings-module-7level-cascade-pae-secrets-and-redis-cache.md) | `modules/crm/Settings` (`settings`), `Organization` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| `E5.2` | [`E5.2-entity-directory-authority-wire-batch-and-messenger-4state-binding.md`](E5.2-entity-directory-authority-wire-batch-and-messenger-4state-binding.md) | `modules/crm/EntityDirectory` (`entities`), `modules/messenger/Messenger` (`messenger`) | `agy/claude-opus-5-5-high` | `codex/gpt-6.2-astra (xhigh)` |
| `E5.3` | [`E5.3-extract-saved-views-and-wakeup-engine-from-tasks.md`](E5.3-extract-saved-views-and-wakeup-engine-from-tasks.md) | `modules/crm/SavedViews` (`views`), `modules/crm/Tasks` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| `E5.4` | [`E5.4-projects-spaces-principal-group-urn-and-boards-lexorank-engine.md`](E5.4-projects-spaces-principal-group-urn-and-boards-lexorank-engine.md) | `modules/crm/Projects` (`projects`), `modules/crm/Boards` (`boards`) | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| `E5.5` | [`E5.5-smart-processes-constructor-sdk-card-layouts-and-leakproof-indexes.md`](E5.5-smart-processes-constructor-sdk-card-layouts-and-leakproof-indexes.md) | `modules/crm/SmartProcesses` (`smart_process`) | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (high)` |

---

## 3. Сводная проверка выхода из Phase 05

- Схемы `settings`, `entities`, `views`, `projects`, `boards`, `smart_process` зарегистрированы в `architecture/manifests/tenant-migrations.json` и `architecture/manifests/data-ownership.json` без единого `FOR ALL` RLS и без `pg_advisory_lock`.
- `tools/bin/manifest-compile` детерминированно собирает `bootstrap/cache/flex_manifest.php` и контракты `contracts/{crm,messenger}/*` (все **34** MCP-инструмента платформенного кольца из `domains/03` §8.3 + 3 Wire RPC `EntityAuthority` + 3 провижининг-контракта `Projects`).
- `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate-p05.json` проходит все 12 шагов (PHPStan L8/9 0-baseline, Deptrac 3.0 0 uncovered, 9 AST-коллекторов, `naming-lint`, 100% `*Test.php`, 0 skipped).
