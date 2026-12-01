# Кластеры архитектурных решений (`plan-new/decisions/`)

Здесь собраны 8 развёрнутых книг обоснования архитектурных решений (`ADR-N01..ADR-N37`) и закрытия межотчётных конфликтов (`CF-01..CF-22`). Сводный замороженный реестр и таблица приоритетов находятся в [`../DECISIONS.md`](../DECISIONS.md).

| № | Книга решений | Покрываемые ADR / Конфликты |
| --- | --- | --- |
| **01** | [`01-chassis-and-core-sdk.md`](./01-chassis-and-core-sdk.md) | Кольцо 0 (`FlexChassis\*`) vs Кольцо 1 (`FlexCrm\Sdk\*`), 19 багов шасси, `OperationPipeline`, `DomainProblem`, `CF-01`, `CF-09..CF-12` |
| **02** | [`02-naming-cells-and-clean-slices.md`](./02-naming-cells-and-clean-slices.md) | 6 макро-клеток, 33 роли PG 19, 2-уровневое дерево `modules/<cell>/<Module>/src`, выселение контроллеров из `Infrastructure/`, `CF-02`, `CF-03`, `CF-07`, `CF-08` |
| **03** | [`03-entity-registry-settings-and-platform.md`](./03-entity-registry-settings-and-platform.md) | `EntityTypeRegistry`, `EntityDirectory` (`crm`), 7-уровневый каскад `Settings`, `SavedViews`, `Projects`/`Boards`/`SmartProcesses`, `CF-13` |
| **04** | [`04-access-control-roles-and-fls.md`](./04-access-control-roles-and-fls.md) | Плагинный `PermissionCatalogContributor`, кастомные роли на `AzGuard` + `ltree`, ресурсные привязки, `ActiveRole`, 4-контурный FLS, `CF-14` |
| **05** | [`05-modular-tariffs-billing-and-verticals.md`](./05-modular-tariffs-billing-and-verticals.md) | Модульные per-seat тарифы, `EntitlementSnapshot v2`, `TariffPriceCalculator`, `VerticalHost`, `Construction`/`Hospitality`, бесшовная интеграция 1st-party `iFina` (`aifina`), `CF-15..CF-18` |
| **06** | [`06-files-messenger-feed-and-realtime.md`](./06-files-messenger-feed-and-realtime.md) | Физическое разделение `messenger` и `feed`, `Laravel Reverb` + курсорное дочитывание, 9 Wire-операций `files`, 152-ФЗ vs 402-ФЗ (`S12`), `CF-06`, `CF-19` |
| **07** | [`07-ai-mcp-hitl-pii-and-rag.md`](./07-ai-mcp-hitl-pii-and-rag.md) | Stateless `McpHub`, Progressive Discovery, 5D-сужение, 2-фазный HITL, Taint Lattice, 152-ФЗ PII Gateway, `KnowKit` RAG, `CF-04`, `CF-20` |
| **08** | [`08-migrations-ci-runtime-and-swarm.md`](./08-migrations-ci-runtime-and-swarm.md) | `tenant-migrations.json` (`meta.schema_migrations`), `InitPlan` RLS, 100% покрытие тестов в `gate`, 9 AST-коллекторов, `pm.max_requests` (`1 -> 1000`), протокол роя, `CF-05`, `CF-21`, `CF-22` |
