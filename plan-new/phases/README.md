# Исполняемые фазы и механические карточки задач (`plan-new/phases/`)

В этой директории развёрнуты все **12 фаз (`Phase 00..11`)** и **57 механических карточек задач (`E0.1..E11.4`, всего 69 файлов)**. Сквозной DAG зависимостей и матрица параллельных волн зафиксированы в [`../06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](../06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md), а таблица назначения исполнителей и ревьюеров (`executor != reviewer`) — в [`../EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](../EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md).

Каждая карточка `EX.Y-*.md` содержит 7 обязательных механических разделов:
- `§0` Метаданные, зависимости DAG, профиль модели исполнителя/ревьюера и критерий приёмки;
- `§1` Минимальный стартовый список чтения (`<= 6` файлов);
- `§2` Закрытый список записи (`Locked Write Set`: `CREATE` / `EDIT` / `DELETE` с точными путями);
- `§3` Пошаговые механические инструкции и полные сигнатуры символов PHP 8.6 / PostgreSQL 19;
- `§4` Анти-блокерный чеклист инвариантов `S00..S21`;
- `§5` Обязательные позитивные и негативные тесты;
- `§6` Исполняемый локальный быстрый гейт (`< 2s`) и полный интеграционный гейт.

## Каталог фаз (`Phase 00..11`)

| Фаза | Папка и `PHASE.md` | Карточки задач |
| --- | --- | --- |
| **Phase 00** | [`phase-00-vendor-hygiene-and-composer/PHASE.md`](./phase-00-vendor-hygiene-and-composer/PHASE.md) | `E0.1`..`E0.4` (4 задачи: гигиена `.private-vendor/*` `S21`, нейтральные SPI-хуки, `composer.json` path-репозитории, изоляция `tools/` и починка гейтов `HEAD`) |
| **Phase 01** | [`phase-01-chassis-hardening/PHASE.md`](./phase-01-chassis-hardening/PHASE.md) | `E1.1`..`E1.5` (5 задач: закрытие всех 19 дефектов `packages/*` и 7 утечек `S17`) |
| **Phase 02** | [`phase-02-core-sdk-and-ci-gates/PHASE.md`](./phase-02-core-sdk-and-ci-gates/PHASE.md) | `E2.1`..`E2.5` (5 задач: `packages/sdk`, `OperationPipeline`, `ManifestCompiler`, 9 AST-коллекторов, `naming-lint`, Deptrac, 100% покрытие тестов в `gate`) |
| **Phase 03** | [`phase-03-messenger-feed-decoupling/PHASE.md`](./phase-03-messenger-feed-decoupling/PHASE.md) | `E3.1`..`E3.4` (4 задачи: 2-уровневое разделение `messenger` и `feed`, перенос `Webhooks` в `Audit`, 33 роли PG 19, WORM v1) |
| **Phase 04** | [`phase-04-migrations-rls-and-clean-code/PHASE.md`](./phase-04-migrations-rls-and-clean-code/PHASE.md) | `E4.1`..`E4.5` (5 задач: `tenant-migrations.json` + `meta.schema_migrations`, 4-командный `InitPlan` RLS + дедупликация `ai_catalog_mounts`, Rector-переименования, 54 `DomainProblem`, выселение 21 контроллера из `Infrastructure/`) |
| **Phase 05** | [`phase-05-core-platform-ring/PHASE.md`](./phase-05-core-platform-ring/PHASE.md) | `E5.1`..`E5.5` (5 задач: `Settings` 7-level cascade, `EntityDirectory`, `SavedViews` + `WakeupEngine`, `Projects` + `Boards` `LexoRank`, `SmartProcesses` `ConstructorSDK`) |
| **Phase 06** | [`phase-06-access-fls-and-modular-tariffs/PHASE.md`](./phase-06-access-fls-and-modular-tariffs/PHASE.md) | `E6.1`..`E6.6` (6 задач: плагинный `PermissionCatalog`, кастомные роли `AzGuard` на `ltree`, 4-контурный FLS, `EntitlementSnapshot v2` + `acc_app_seat_assignments`, `TariffPriceCalculator` на `brick/math`, 7-контурный security-сьют) |
| **Phase 07** | [`phase-07-crm-domain-modules-polish/PHASE.md`](./phase-07-crm-domain-modules-polish/PHASE.md) | `E7.1`..`E7.5` (5 задач: полировка `Sales`, `Tasks`, `Workflows` + `Automation` Роботы, `Calendar` + `Attendance` ТК РФ, `Commerce` `Commerz` + 100% исполнимый MCP) |
| **Phase 08** | [`phase-08-files-vaulter-hardening/PHASE.md`](./phase-08-files-vaulter-hardening/PHASE.md) | `E8.1`..`E8.4` (4 задачи: единый S04-стриминг и 9 недостающих Wire-операций `Files`, гибридный ACL + `CollabDocs`/`Spreadsheets`, 152-ФЗ vs 402-ФЗ `S12`, `DocumentTemplates` `Typst` + 23 MCP-тула) |
| **Phase 09** | [`phase-09-verticals-and-aifina-federation/PHASE.md`](./phase-09-verticals-and-aifina-federation/PHASE.md) | `E9.1`..`E9.5` (5 задач: `VerticalHost` SDK + `AppPlacements`, эталоны `Construction` и `Hospitality`, бесшовная интеграция 1st-party системы на своей БД **`iFina` (`aifina`)** под единой оболочкой CRM + N−1 `AiFinaExportPort`, контур внешних OAuth 2.1 приложений) |
| **Phase 10** | [`phase-10-ai-mcp-hub-and-rag/PHASE.md`](./phase-10-ai-mcp-hub-and-rag/PHASE.md) | `E10.1`..`E10.5` (5 задач: stateless `McpHub` + Progressive Discovery + 5D-сужение, `AgentRuntime` + 2-фазный HITL + `AgentHub` `bwrap`, Taint Lattice + 152-ФЗ PII Gateway, `KnowKit` `halfvec` RAG + `OfficeCopilot` Reverb bridge, E2E AI/MCP аудит) |
| **Phase 11** | [`phase-11-prod-runtime-and-release-gate/PHASE.md`](./phase-11-prod-runtime-and-release-gate/PHASE.md) | `E11.1`..`E11.4` (4 задачи: Docker slim/heavy + 6 `*-scheduler` + PgBouncer 1.26 + Reverb, квалификация `FpmPoisonReplacementTest` `pm.max_requests` `1 -> 1000`, `provision-sim` per-seat/`iFina` + N−1 + fault-injection, финальный 12-шаговый `gate` на 354+ тестах + Triple Sign-Off) |
