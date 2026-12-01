# S01 (`specs/sdk/`). Контракты Core SDK и рантайма операций

> Маршрутный индекс: [`../S01-CORE-SDK-PHP-CONTRACTS.md`](../S01-CORE-SDK-PHP-CONTRACTS.md) · Общий индекс: [`../README.md`](../README.md)

Для экономии контекста спецификация **S01** разбита на 2 файла (`~4–13 KB`). Открывайте только срез вашей карточки `EX.Y`.

| Срез | Файл | Размер | Содержание | Карточки `EX.Y` |
|---|---|---:|---|---|
| **S01.1** | [`01-sdk-tree-and-manifests.md`](./01-sdk-tree-and-manifests.md) | ~4 KB | Дерево `packages/sdk`, контракты `ModuleManifest`, `VerticalModuleContract`, `FederatedModuleContract`, атрибуты операций | `E2.1`, `E2.2`, `E9.1`, `E9.4` |
| **S01.2** | [`02-ring0-runtime-and-entity-authority.md`](./02-ring0-runtime-and-entity-authority.md) | ~13 KB | Контракты Кольца 0 (`DomainProblem`, `OperationPipeline`, `ManifestCompiler`, `ProblemProjector`) и Wire RPC `EntityAuthority` | `E1.1`, `E2.3`, `E2.4`, `E5.2` |
