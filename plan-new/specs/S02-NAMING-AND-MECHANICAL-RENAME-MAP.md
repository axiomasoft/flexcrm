# S02. Механическая карта переименований и переносов (`old -> new`) — Маршрутный индекс

> **Для экономии контекста агентов-исполнителей спецификация S02 (`108 KB`) разбита на 5 целевых срезов в [`specs/naming/`](./naming/README.md).** Исполнитель читает **только** таблицу своей карточки.

| Срез | Файл | Размер | Когда читать |
|---|---|---:|---|
| **S02.1** | [`naming/01-cells-and-modules-map.md`](./naming/01-cells-and-modules-map.md) | ~16 KB | Карта 6 клеток, 27 модулей (`AccessControl -> Access`, `Crm -> Sales`, `OrgStructure -> Organization` и др.), Composer и PSR-4 (`E0.3`, `E3.1`, `E4.3`) |
| **S02.2** | [`naming/02-messenger-and-feed-split-moves.md`](./naming/02-messenger-and-feed-split-moves.md) | ~21 KB | Пофайловые `git mv` / `git rm` развязки `messenger` и `feed`, `Audit\Webhooks` и `Erasure` (`E3.1`, `E3.2`) |
| **S02.3** | [`naming/03-evict-infrastructure-http-and-mcp.md`](./naming/03-evict-infrastructure-http-and-mcp.md) | ~19 KB | Пофайловое выселение 21 контроллера, 8 Request, 7 route-файлов и 10 MCP-контрибьюторов из `Infrastructure/` (`E4.5`) |
| **S02.4** | [`naming/04-54-problems-consolidation-map.md`](./naming/04-54-problems-consolidation-map.md) | ~15 KB | Консолидация всех 54 классов `*Problem` / `*Exception` в `DomainProblem` (`E1.1`, `E4.4`) |
| **S02.5** | [`naming/05-interfaces-db-guc-permissions-tariffs-mcp-renames.md`](./naming/05-interfaces-db-guc-permissions-tariffs-mcp-renames.md) | ~36 KB | Переименование `*Port`/`*Interface`, PG-схем/таблиц, GUC `flexcrm.*`, ключей прав, тарифов и MCP-тулов (`E2.5`, `E4.2..E4.5`, `E6.1`) |
