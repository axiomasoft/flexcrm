# Фактологическая база ревизии и синтеза (`plan-new/artifacts/`)

Эта директория содержит детерминированные слепки живого репозитория на коммите `HEAD = 47ff495`, инвентаризацию 18 пакетов `.private-vendor/*`, конспекты всех 18 уникальных Deep Research отчётов (включая восполненные отчёты #11 и #12, которые в `audit/ench/research/outputs/` оказались MD5-дубликатами) и протокол архитектурного совета `Codex GPT-6.2 Astra`.

> **Важно для исполнителей задач (`EX.Y`):** карточки задач читают каноническую конституцию [`../DECISIONS.md`](../DECISIONS.md), механические спецификации [`../specs/`](../specs/README.md) и эталоны [`../examples/`](../examples/README.md). Файлы в `artifacts/` служат доказательной базой аудита и трассировки [`../AUDIT-CLOSURE-LEDGER.md`](../AUDIT-CLOSURE-LEDGER.md).

| Файл | Назначение |
| --- | --- |
| [`01-live-private-vendor-spi-catalog.md`](./01-live-private-vendor-spi-catalog.md) | Полный реестр всех 18 пакетов `.private-vendor/*` (`PSR-4`, атрибуты, публичные SPI-интерфейсы, рабочие деревья git) |
| [`02-head-47ff495-mechanical-codebase-map.md`](./02-head-47ff495-mechanical-codebase-map.md) | Пофайловая карта `HEAD = 47ff495`: 21 контроллер в `Infrastructure/`, 54 `*Problem`, 424 интерфейса, MCP-стабы и контракты `AiFina` |
| [`03-head-47ff495-migrations-and-composers.md`](./03-head-47ff495-migrations-and-composers.md) | Инвентаризация всех 64 миграций (включая коллизию `ai_catalog_mounts`), 29 `composer.json` и 6 `bootstrap/providers.php` |
| [`04-synthesis-core-sdk-naming-ops.md`](./04-synthesis-core-sdk-naming-ops.md) | Синтез Deep Research по Core SDK, неймингу, чистому коду и конвейеру операций |
| [`05-synthesis-entity-messenger-access-settings.md`](./05-synthesis-entity-messenger-access-settings.md) | Синтез Deep Research по `EntityRegistry`, мессенджеру, ролям/FLS и каскаду настроек |
| [`06-synthesis-tariffs-verticals-marketplace-automation.md`](./06-synthesis-tariffs-verticals-marketplace-automation.md) | Синтез Deep Research по модульным тарифам, вертикалям, внешним приложениям и роботам автоматизации |
| [`07-synthesis-crm-workspaces-boards-files.md`](./07-synthesis-crm-workspaces-boards-files.md) | Синтез Deep Research по пространствам проектов, универсальным доскам, конструкторам и `Files`/`Vaulter` |
| [`08-synthesis-ai-mcp-axioma-packages.md`](./08-synthesis-ai-mcp-axioma-packages.md) | Синтез Deep Research по MCP Hub, агентам, 152-ФЗ PII, RAG и пакетам Axioma |
| [`09-synthesis-migrations-ci-prod-runtime.md`](./09-synthesis-migrations-ci-prod-runtime.md) | Синтез Deep Research по tenant-миграциям, PG 19 InitPlan RLS, CI-гейтам и production Docker/FPM |
| [`10-deep-research-11-cell-topology.md`](./10-deep-research-11-cell-topology.md) | Восполненный Deep Research #11: границы 6 макро-клеток, сплит `messenger`/`feed` и 33 кластерные роли PG 19 |
| [`11-deep-research-12-chassis-hardening.md`](./11-deep-research-12-chassis-hardening.md) | Восполненный Deep Research #12: построчный разбор всех 19 дефектов `packages/*` и 7 утечек нейтральности `S17` |
| [`12-codex-astra-architectural-council.md`](./12-codex-astra-architectural-council.md) | Протокол независимого архитектурного арбитража `Codex GPT-6.2 Astra`: разрешение конфликтов `CF-01..CF-22` |
