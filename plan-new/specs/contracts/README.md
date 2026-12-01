# S04 (`specs/contracts/`). Матрица операций (REST OpenAPI 3.1, Wire RPC, Outbox Events, 262 MCP Tools)

> Маршрутный индекс: [`../S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md`](../S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md) · Общий индекс: [`../README.md`](../README.md)

Спецификация **S04** (`167 KB`) разбита на 6 клеточных срезов (`17–37 KB`). Открывайте только срез своей клетки и карточки `EX.Y`.

| Срез | Файл | Размер | Содержание | Карточки `EX.Y` |
|---|---|---:|---|---|
| **S04.1** | [`01-central-and-n1-wire-conventions.md`](./01-central-and-n1-wire-conventions.md) | ~26 KB | Конвенции `OperationPipeline`, операции `apps/central` и окно N−1 (`FlexCrm-*`, `Problem v2`, `AiFinaExportPort`) | `E1.3`, `E2.4`, `E6.4..E6.6`, `E9.4` |
| **S04.2** | [`02-crm-platform-operations-and-mcp.md`](./02-crm-platform-operations-and-mcp.md) | ~30 KB | Операции и 72 MCP-тула платформенного кольца `apps/crm` (`Organization`, `Access`, `Settings`, `EntityDirectory`, `Projects`, `Boards`, `SmartProcesses`, `Workflows`, `VerticalHost`) | `E5.1..E5.5`, `E6.1..E6.6`, `E9.1` |
| **S04.3** | [`03-crm-domain-operations-and-mcp.md`](./03-crm-domain-operations-and-mcp.md) | ~31 KB | Операции и 78 MCP-тулов доменного кольца `apps/crm` (`Sales`, `Tasks`, `Calendar`, `Attendance`, `Commerce`) | `E7.1..E7.5` |
| **S04.4** | [`04-files-messenger-feed-operations-and-mcp.md`](./04-files-messenger-feed-operations-and-mcp.md) | ~37 KB | Операции и 60 MCP-тулов клеток `apps/files` (25), `apps/messenger` (19) и `apps/feed` (16) | `E3.2`, `E3.4`, `E8.1..E8.4` |
| **S04.5** | [`05-ai-verticals-and-ifina-seam-operations.md`](./05-ai-verticals-and-ifina-seam-operations.md) | ~26 KB | Операции и 39 MCP-тулов `apps/ai` (12) + `Construction` (17) + `Hospitality` (10) + отложенный шов `iFina` | `E9.2..E9.5`, `E10.1..E10.5` |
| **S04.6** | [`06-outbox-events-catalog.md`](./06-outbox-events-catalog.md) | ~17 KB | Полный каталог доменных событий Outbox и `FencedConsumer`-подписчиков | `E1.4`, `E3.2`, `E5.2`, `E7.3`, `E8.2` |
